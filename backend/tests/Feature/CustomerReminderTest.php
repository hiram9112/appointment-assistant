<?php

namespace Tests\Feature;

use App\Application\Appointment\AppointmentCalendarSyncReady;
use App\Application\Appointment\AppointmentCalendarSyncState;
use App\Application\Appointment\CancelAppointment;
use App\Application\Appointment\CreateAppointment;
use App\Application\Appointment\RecordAppointmentAttendance;
use App\Application\Appointment\RescheduleAppointment;
use App\Application\WhatsApp\RecordWhatsAppDeliveryStatus;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Models\Appointment;
use App\Models\AppointmentAudit;
use App\Models\Business;
use App\Models\BusinessOperatingHour;
use App\Models\ChannelIdentity;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\ProfessionalAvailabilityInterval;
use App\Models\Service;
use App\Models\WhatsAppMessageDelivery;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CustomerReminderTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const Start = '2027-03-28 10:00:00 UTC';

    private const LaterStart = '2027-03-28 13:00:00 UTC';

    public function test_snapshot_uses_elapsed_utc_minutes_across_daylight_saving_and_the_business_local_slot(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule(phone: '612 345 678');
        $professional->update(['display_name' => 'Dra. Laura']);
        $this->travelTo('2027-03-27 09:59:59 UTC');

        $appointment = $this->book($business, $customer, $service, $professional);
        $reminder = $this->reminders()->sole();

        $this->assertSame($appointment->audits()->sole()->id, $reminder->appointment_audit_id);
        $this->assertSame('2027-03-27T10:00:00+00:00', $reminder->scheduled_at->utc()->toIso8601String());
        $this->assertSame(['Ana María', 'Consulta', 'Dra. Laura', '28/03/2027', '12:00–13:00'], $reminder->template_parameters);
        $this->assertSame('customer_appointment_reminder', $reminder->template_name);
        $this->assertSame('es_ES', $reminder->template_language);
        $this->assertSame('100', $reminder->phone_number_id);
        $this->assertSame('+34612345678', $reminder->recipient_phone);
        $this->assertSame('612 345 678', $customer->fresh()->phone);
        $this->assertSame(WhatsAppDeliveryState::Pending, $reminder->state);
        $this->assertNull($reminder->next_attempt_at);

        $snapshot = $reminder->getAttributes();
        $customer->update(['first_name' => 'Elena', 'phone' => '+12025550180']);
        $professional->update(['display_name' => null]);
        $business->update(['timezone' => 'UTC']);
        $service->update(['name' => 'Revisión']);
        $this->assertSame($snapshot, $reminder->fresh()->getAttributes());
    }

    #[TestWith([false, '+34612345678', '2027-03-27 09:00:00 UTC'])]
    #[TestWith([true, null, '2027-03-27 09:00:00 UTC'])]
    #[TestWith([true, 'not a phone', '2027-03-27 09:00:00 UTC'])]
    #[TestWith([true, '+34612345678', '2027-03-27 10:00:00.000001 UTC'])]
    #[TestWith([true, '+34612345678', '2027-03-27 10:00:01 UTC'])]
    public function test_disabled_policy_unusable_contact_or_late_booking_leaves_no_reminder(bool $enabled, ?string $phone, string $now): void
    {
        [$business, $customer, $service, $professional] = $this->schedule($phone, $enabled);
        $this->travelTo($now);

        $this->book($business, $customer, $service, $professional);

        $this->assertDatabaseMissing('whatsapp_message_deliveries', ['source' => 'customer_reminder']);
    }

    #[TestWith([false], 'creation')]
    #[TestWith([true], 'rescheduling')]
    public function test_exact_lead_time_is_eligible_even_when_persistence_crosses_the_boundary(bool $rescheduling): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        $appointment = $rescheduling ? $this->book($business, $customer, $service, $professional, self::LaterStart) : null;
        $this->travelTo('2027-03-27 10:00:00 UTC');
        AppointmentAudit::created(fn () => $this->travel(1)->seconds());

        if ($appointment === null) {
            $appointment = $this->book($business, $customer, $service, $professional);
        } else {
            $this->move($business, $appointment, self::Start);
        }

        $reminder = $this->reminders()->whereNull('terminal_at')->sole();
        $this->assertSame($appointment->id, $reminder->appointmentAudit->appointment_id);
        $this->assertSame($rescheduling ? 'rescheduled' : 'created', $reminder->appointmentAudit->action);
        $this->assertSame('2027-03-27T10:00:00+00:00', $reminder->scheduled_at->utc()->toIso8601String());
    }

    #[TestWith([[], null, 'missing_sender'])]
    #[TestWith([['100', '200'], null, 'ambiguous_sender'])]
    #[TestWith([['100', '200'], '999', 'invalid_sender'])]
    public function test_sender_configuration_failure_is_terminal_without_blocking_booking(array $senders, ?string $selection, string $reason): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        config([
            'whatsapp.business_phone_number_map' => array_fill_keys($senders, $business->id),
            'whatsapp.professional_notifications.senders' => $selection === null ? [] : [$business->id => $selection],
        ]);

        $appointment = $this->book($business, $customer, $service, $professional);
        $reminder = $this->reminders()->sole();

        $this->assertSame($appointment->audits()->sole()->id, $reminder->appointment_audit_id);
        $this->assertSame(WhatsAppDeliveryState::Failed, $reminder->state);
        $this->assertSame($reason, $reminder->terminal_reason);
        $this->assertNotNull($reminder->terminal_at);
        $this->assertNotNull($reminder->scheduled_at);
        $this->assertNull($reminder->phone_number_id);
        $this->assertSame('+34612345678', $reminder->recipient_phone);
        $this->assertSame(0, $reminder->attempt_count);

        config(['whatsapp.business_phone_number_map' => ['300' => $business->id]]);
        $this->assertSame($reminder->getAttributes(), $reminder->fresh()->getAttributes());
    }

    public function test_same_time_reassignment_and_return_create_distinct_audit_revisions(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        $replacement = $this->professional($business, $service, ['display_name' => 'Carmen']);
        config([
            'whatsapp.business_phone_number_map' => ['100' => $business->id, '00200' => $business->id],
            'whatsapp.professional_notifications.senders' => [$business->id => '00200'],
        ]);
        $appointment = $this->book($business, $customer, $service, $professional);
        $syncId = $appointment->calendarSync()->sole()->id;

        $this->move($business, $appointment, self::Start, $replacement);
        $this->assertSame($replacement->id, $appointment->fresh()->professional_id);
        $this->assertSame($appointment->audits()->get()->last()->id, $appointment->calendarSync()->sole()->desired_audit_id);
        $this->move($business, $appointment, self::Start, $professional);

        [$first, $second, $third] = $this->reminders()->orderBy('id')->get()->all();
        $this->assertSame($appointment->audits()->pluck('id')->all(), [$first->appointment_audit_id, $second->appointment_audit_id, $third->appointment_audit_id]);
        $this->assertSame(['Laura Torres', 'Carmen', 'Laura Torres'], [$first->template_parameters[2], $second->template_parameters[2], $third->template_parameters[2]]);
        $this->assertSame($first->template_parameters, $third->template_parameters);
        $this->assertSame(['00200', '00200', '00200'], [$first->phone_number_id, $second->phone_number_id, $third->phone_number_id]);
        $this->assertSame('appointment_rescheduled', $first->terminal_reason);
        $this->assertSame('appointment_rescheduled', $second->terminal_reason);
        $this->assertNull($third->terminal_at);
        $sync = $appointment->calendarSync()->sole();
        $this->assertSame($syncId, $sync->id);
        $this->assertSame($third->appointment_audit_id, $sync->desired_audit_id);
    }

    public function test_delivered_reminder_is_preserved_and_rescheduling_creates_an_independent_reminder(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        $appointment = $this->book($business, $customer, $service, $professional);
        $first = $this->reminders()->sole();
        $attempt = '8a85bda4-2ac5-4dbf-9202-66c690aa450b';
        $first->state = WhatsAppDeliveryState::Sending;
        $first->attempt_id = $attempt;
        $first->attempt_count = 1;
        $first->claimed_until = now()->addMinutes(5);
        $first->save();
        $this->travelTo('2027-03-27 10:00:00 UTC');
        $this->assertNull(app(RecordWhatsAppDeliveryStatus::class)->handle([
            'phone_number_id' => '100', 'attempt_id' => $attempt, 'provider_message_id' => 'wamid.reminder', 'status' => 'delivered',
        ]));
        $first->refresh();
        $this->assertSame(WhatsAppDeliveryState::Delivered, $first->state);

        $this->move($business, $appointment, self::LaterStart);

        $this->assertSame($first->getAttributes(), $first->fresh()->getAttributes());
        $replacement = $this->reminders()->whereKeyNot($first->id)->sole();
        $this->assertSame('2027-03-27T13:00:00+00:00', $replacement->scheduled_at->utc()->toIso8601String());
        $this->assertSame(['Ana María', 'Consulta', 'Laura Torres', '28/03/2027', '15:00–16:00'], $replacement->template_parameters);
        $this->assertSame(WhatsAppDeliveryState::Pending, $replacement->state);
    }

    public function test_no_op_and_buffer_only_changes_preserve_the_revision_but_end_time_changes_replace_it(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        config(['calendar_sync.enabled' => false]);
        $professional->update(['google_calendar_id' => 'fake-calendar@example.test']);
        $appointment = $this->book($business, $customer, $service, $professional);
        $original = $this->reminders()->sole();
        $sync = $appointment->calendarSync()->sole();
        $this->assertSame($original->appointment_audit_id, $sync->desired_audit_id);
        $this->assertSame(AppointmentCalendarSyncState::Pending, $sync->state);
        $this->assertNull($sync->calendar_id);
        Event::fake([AppointmentCalendarSyncReady::class]);

        $this->move($business, $appointment, self::Start);
        $this->assertSame(['created'], $appointment->audits()->pluck('action')->all());
        $this->assertSame($sync->getAttributes(), $sync->fresh()->getAttributes());
        Event::assertNotDispatched(AppointmentCalendarSyncReady::class);
        $service->update(['buffer_before_minutes' => 5]);
        $this->move($business, $appointment, self::Start);

        $this->assertSame(['created', 'rescheduled'], $appointment->audits()->pluck('action')->all());
        $this->assertSame($original->getAttributes(), $this->reminders()->sole()->getAttributes());
        $this->assertSame($appointment->audits()->where('action', 'rescheduled')->sole()->id, $sync->fresh()->desired_audit_id);

        $service->update(['duration_minutes' => 45]);
        $this->move($business, $appointment, self::Start);

        $this->assertSame('appointment_rescheduled', $original->fresh()->terminal_reason);
        $replacement = $this->reminders()->whereKeyNot($original->id)->sole();
        $this->assertSame('12:00–12:45', $replacement->template_parameters[4]);
        $this->assertNull($replacement->terminal_at);
        $this->assertSame($replacement->appointment_audit_id, $sync->fresh()->desired_audit_id);
    }

    public function test_late_rescheduling_invalidates_the_previous_reminder_without_a_replacement(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        $appointment = $this->book($business, $customer, $service, $professional);
        $this->travelTo('2027-03-27 13:00:01 UTC');

        $this->move($business, $appointment, self::LaterStart);

        $reminder = $this->reminders()->sole();
        $this->assertSame('appointment_rescheduled', $reminder->terminal_reason);
        $this->assertNotNull($reminder->terminal_at);
        $this->assertSame('created', $reminder->appointmentAudit->action);
    }

    #[TestWith(['cancelled'])]
    #[TestWith(['completed'])]
    #[TestWith(['no_show'])]
    public function test_cancellation_and_attendance_stop_remaining_retry_eligibility_and_preserve_attempt_history(string $status): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        $appointment = $this->book($business, $customer, $service, $professional);
        $reminder = $this->reminders()->sole();
        $sync = $appointment->calendarSync()->sole();
        $attempt = '8a85bda4-2ac5-4dbf-9202-66c690aa450b';
        $reminder->state = WhatsAppDeliveryState::Failed;
        $reminder->attempt_count = 1;
        $reminder->attempt_id = $attempt;
        $reminder->provider_error_code = '130429';
        $reminder->next_attempt_at = (new DateTimeImmutable(self::Start))->modify('+1 minute');
        $reminder->save();

        if ($status === 'cancelled') {
            $result = app(CancelAppointment::class)->handle($business, $customer->id, $appointment->id, 'system', 'scheduler', 'internal');
        } else {
            $this->travelTo(self::Start);
            $result = app(RecordAppointmentAttendance::class)->handle($business, $appointment->id, $status, 'system', 'scheduler', 'internal');
        }

        $this->assertInstanceOf(Appointment::class, $result);
        $this->assertSame($status, $result->status);
        $reminder = $this->reminders()->sole();
        $this->assertSame('appointment_'.$status, $reminder->terminal_reason);
        $this->assertNotNull($reminder->terminal_at);
        $this->assertNull($reminder->next_attempt_at);
        $this->assertSame([$attempt, 1, '130429'], [$reminder->attempt_id, $reminder->attempt_count, $reminder->provider_error_code]);
        $this->assertSame($appointment->audits()->where('action', $status)->sole()->id, $sync->fresh()->desired_audit_id);
    }

    public function test_business_policy_changes_have_no_retroactive_effect_but_apply_to_new_revisions(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        $first = $this->book($business, $customer, $service, $professional);
        $original = $this->reminders()->sole();

        $business->update(['customer_reminders_enabled' => false]);
        $other = $this->book($business, $customer, $service, $professional, self::LaterStart);
        $this->assertSame($original->getAttributes(), $this->reminders()->sole()->getAttributes());

        $business->update(['customer_reminders_enabled' => true, 'customer_reminder_minutes' => 60]);
        $this->assertSame($original->getAttributes(), $this->reminders()->sole()->getAttributes());
        $this->move($business, $other, '2027-03-28 16:00:00 UTC');

        $new = $this->reminders()->whereKeyNot($original->id)->sole();
        $this->assertSame($first->id, $original->appointmentAudit->appointment_id);
        $this->assertSame($other->id, $new->appointmentAudit->appointment_id);
        $this->assertSame('2027-03-28T15:00:00+00:00', $new->scheduled_at->utc()->toIso8601String());
    }

    public function test_reminder_uses_policy_persisted_after_the_appointment_operation_loaded_the_business(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule(enabled: false);
        AppointmentAudit::created(fn () => $business->fresh()->update([
            'customer_reminders_enabled' => true, 'customer_reminder_minutes' => 60,
        ]));

        $appointment = $this->book($business, $customer, $service, $professional);

        $reminder = $this->reminders()->sole();
        $this->assertSame($appointment->audits()->sole()->id, $reminder->appointment_audit_id);
        $this->assertSame('2027-03-28T09:00:00+00:00', $reminder->scheduled_at->utc()->toIso8601String());
    }

    public function test_reminder_insert_failure_rolls_back_creation_and_audit(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        DB::statement("ALTER TABLE whatsapp_message_deliveries ADD CONSTRAINT test_reject_reminder CHECK (source <> 'customer_reminder')");

        $this->assertReminderPersistenceFails(fn () => $this->book($business, $customer, $service, $professional));

        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('appointment_audits', 0);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
    }

    public function test_replacement_insert_failure_rolls_back_rescheduling_audit_and_previous_invalidation(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        $appointment = $this->book($business, $customer, $service, $professional)->refresh();
        $reminder = $this->reminders()->sole();
        DB::statement("ALTER TABLE whatsapp_message_deliveries ADD CONSTRAINT test_reject_reminder CHECK (source <> 'customer_reminder' OR terminal_at IS NOT NULL) NOT VALID");

        $this->assertReminderPersistenceFails(fn () => $this->move($business, $appointment, self::LaterStart));

        $this->assertSame($appointment->getAttributes(), $appointment->fresh()->getAttributes());
        $this->assertSame(['created'], $appointment->audits()->pluck('action')->all());
        $this->assertSame($reminder->getAttributes(), $this->reminders()->sole()->getAttributes());
    }

    public function test_calendar_persistence_failure_rolls_back_rescheduling_and_both_whatsapp_obligations(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        $professional->update(['notification_phone' => '+12025550180']);
        $appointment = $this->book($business, $customer, $service, $professional)->refresh();
        $sync = $appointment->calendarSync()->sole();
        $deliveries = WhatsAppMessageDelivery::query()->orderBy('id')->get()->map->getAttributes()->all();
        $this->assertCount(2, $deliveries);
        DB::statement('ALTER TABLE appointment_calendar_syncs ADD CONSTRAINT test_reject_calendar_revision CHECK (desired_audit_id = '.(int) $sync->desired_audit_id.')');
        Event::fake([AppointmentCalendarSyncReady::class]);

        try {
            $this->move($business, $appointment, self::LaterStart);
            $this->fail('Calendar synchronization persistence failure did not propagate.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->errorInfo[0]);
            $this->assertStringContainsString('test_reject_calendar_revision', $exception->getMessage());
        }

        $this->assertSame($appointment->getAttributes(), $appointment->fresh()->getAttributes());
        $this->assertSame(['created'], $appointment->audits()->pluck('action')->all());
        $this->assertSame($sync->getAttributes(), $sync->fresh()->getAttributes());
        $this->assertSame($deliveries, WhatsAppMessageDelivery::query()->orderBy('id')->get()->map->getAttributes()->all());
        Event::assertNotDispatched(AppointmentCalendarSyncReady::class);
    }

    private function assertReminderPersistenceFails(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Reminder persistence failure did not propagate.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->errorInfo[0]);
            $this->assertStringContainsString('test_reject_reminder', $exception->getMessage());
        }
    }

    private function reminders(): Builder
    {
        return WhatsAppMessageDelivery::query()->where('source', WhatsAppMessageDelivery::CustomerReminderSource);
    }

    /** @return array{Business, Customer, Service, Professional} */
    private function schedule(?string $phone = '+34612345678', bool $enabled = true): array
    {
        $this->travelTo('2027-03-26 09:00:00 UTC');
        $business = Business::factory()->create([
            'timezone' => 'Europe/Madrid', 'country_code' => 'ES',
            'customer_reminders_enabled' => $enabled, 'customer_reminder_minutes' => 1440,
        ]);
        $customer = Customer::factory()->has(ChannelIdentity::factory(), 'channelIdentities')->create([
            'first_name' => 'Ana María', 'last_name' => 'García López', 'phone' => $phone,
        ]);
        $service = Service::factory()->for($business)->create([
            'name' => 'Consulta', 'active' => true, 'duration_minutes' => 60,
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
        ]);
        BusinessOperatingHour::factory()->for($business)->create([
            'weekday' => 'sunday', 'opens_at' => '08:00', 'closes_at' => '20:00',
        ]);
        config([
            'whatsapp.business_phone_number_map' => ['100' => $business->id],
            'whatsapp.professional_notifications.senders' => [],
            'whatsapp.professional_notifications.enabled' => false,
        ]);

        return [$business, $customer, $service, $this->professional($business, $service)];
    }

    /** @param array{display_name?: string} $attributes */
    private function professional(Business $business, Service $service, array $attributes = []): Professional
    {
        $professional = Professional::factory()->for($business)->create($attributes + [
            'display_name' => null, 'first_name' => 'Laura', 'last_name' => 'Torres',
        ]);
        $professional->services()->attach($service);
        ProfessionalAvailabilityInterval::factory()->for($professional)->create([
            'weekday' => 'sunday', 'starts_at' => '08:00', 'ends_at' => '20:00',
        ]);

        return $professional;
    }

    private function book(Business $business, Customer $customer, Service $service, Professional $professional, string $start = self::Start): Appointment
    {
        $result = app(CreateAppointment::class)->handle(
            $business, $customer->id, $service->id, $professional->id, new DateTimeImmutable($start), 'system', 'scheduler', 'internal',
        );
        $this->assertInstanceOf(Appointment::class, $result);

        return $result;
    }

    private function move(Business $business, Appointment $appointment, string $start, ?Professional $professional = null): void
    {
        $result = app(RescheduleAppointment::class)->handle(
            $business, $appointment->customer_id, $appointment->id, new DateTimeImmutable($start), $professional?->id, 'system', 'scheduler', 'internal',
        );
        $this->assertInstanceOf(Appointment::class, $result);
    }
}
