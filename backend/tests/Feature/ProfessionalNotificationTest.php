<?php

namespace Tests\Feature;

use App\Application\Appointment\AppointmentCalendarSyncReady;
use App\Application\Appointment\AppointmentCalendarSyncState;
use App\Application\Appointment\CancelAppointment;
use App\Application\Appointment\CreateAppointment;
use App\Application\Appointment\CreateAppointmentOutcome;
use App\Application\Appointment\RecordAppointmentAttendance;
use App\Application\Appointment\RescheduleAppointment;
use App\Application\Appointment\RescheduleAppointmentOutcome;
use App\Application\WhatsApp\ReconcileWhatsAppDeliveries;
use App\Application\WhatsApp\SendWhatsAppDelivery;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\BusinessOperatingHour;
use App\Models\ChannelIdentity;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\ProfessionalAvailabilityInterval;
use App\Models\Service;
use App\Models\WhatsAppMessageDelivery;
use DateTimeImmutable;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use RedisException;
use Tests\TestCase;

class ProfessionalNotificationTest extends TestCase
{
    use DatabaseMigrations;

    private const OriginalStart = '2027-03-22 10:00 UTC';

    private const MovedStart = '2027-03-28 22:30 UTC';

    private const FirstPhone = '+12025550180';

    private const SecondPhone = '+12025550181';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-03-01 09:00 UTC');
        config([
            'whatsapp.business_phone_number_map' => [],
            'whatsapp.professional_notifications.senders' => [],
        ]);
    }

    public function test_appointment_changes_snapshot_templates_with_business_local_slots_across_daylight_saving(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        Queue::fake([SendWhatsAppMessage::class]);

        $appointment = $this->create($business, $customer, $service, $professional);
        $this->assertInstanceOf(Appointment::class, $appointment);
        $moved = $this->reschedule($business, $appointment, self::MovedStart);
        $this->assertInstanceOf(Appointment::class, $moved);
        $cancelled = app(CancelAppointment::class)->handle($business, $customer->id, $appointment->id, 'system', 'scheduler', 'internal');
        $this->assertSame('cancelled', $cancelled->status);

        $audits = $appointment->audits()->orderBy('id')->get();
        $deliveries = WhatsAppMessageDelivery::query()->orderBy('appointment_audit_id')->get();
        $this->assertSame($audits->modelKeys(), $deliveries->pluck('appointment_audit_id')->all());
        $this->assertSame([
            'professional_appointment_created', 'professional_appointment_rescheduled', 'professional_appointment_cancelled',
        ], $deliveries->pluck('template_name')->all());
        $this->assertSame([
            ['Ana María García López', 'Consulta', '22/03/2027', '11:00–12:00'],
            ['Ana María García López', 'Consulta', '22/03/2027', '11:00–12:00', '29/03/2027', '00:30–01:30'],
            ['Ana María García López', 'Consulta', '29/03/2027', '00:30–01:30'],
        ], $deliveries->pluck('template_parameters')->all());
        $this->assertSame(['es_ES', 'es_ES', 'es_ES'], $deliveries->pluck('template_language')->all());

        $delivery = $deliveries->first();
        $this->assertSame('professional', $delivery->source);
        $this->assertSame('100', $delivery->phone_number_id);
        $this->assertSame(self::FirstPhone, $delivery->recipient_phone);
        $this->assertTrue($delivery->professional->is($professional));
        $this->assertTrue($delivery->appointmentAudit->is($audits->first()));
        $this->assertSame([null, null, null, null], [
            $delivery->inbound_event_id, $delivery->ai_turn_id, $delivery->assistant_message_id, $delivery->content,
        ]);
        $this->assertSame(WhatsAppDeliveryState::Pending, $delivery->state);
        Queue::assertPushed(SendWhatsAppMessage::class, 3);

        $service->update(['name' => 'Servicio renombrado']);
        $customer->update(['first_name' => 'Ana', 'last_name' => 'Martín']);
        $professional->update(['notification_phone' => self::SecondPhone]);
        config(['whatsapp.business_phone_number_map' => ['300' => $business->id]]);

        $this->assertSame($delivery->getAttributes(), $delivery->fresh()->getAttributes());
    }

    public function test_worker_sends_creation_rescheduling_and_cancellation_in_audit_order_using_original_snapshots(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        Queue::fake([SendWhatsAppMessage::class]);
        $appointment = $this->create($business, $customer, $service, $professional);
        $this->reschedule($business, $appointment, self::MovedStart);
        app(CancelAppointment::class)->handle($business, $customer->id, $appointment->id, 'system', 'scheduler', 'internal');
        [$created, $moved, $cancelled] = WhatsAppMessageDelivery::query()->orderBy('appointment_audit_id')->get()->all();
        $professional->update(['notification_phone' => self::SecondPhone]);
        $service->update(['name' => 'Servicio renombrado']);
        $customer->update(['first_name' => 'Ana', 'last_name' => 'Martín']);
        $webhook = 'https://n8n.example.test/send';
        config([
            'whatsapp.business_phone_number_map' => ['300' => $business->id],
            'whatsapp.outbound_url' => $webhook,
            'whatsapp.outbound_token' => 'test-only',
            'whatsapp.professional_notifications.enabled' => true,
        ]);
        Http::preventStrayRequests();
        Http::fake([$webhook => Http::sequence()
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.created'])
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.rescheduled'])
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.cancelled'])]);

        $worker = app(SendWhatsAppDelivery::class);
        $worker->handle($cancelled->id);
        $worker->handle($moved->id);
        $this->assertSame(0, $moved->refresh()->attempt_count);
        $this->assertSame(0, $cancelled->refresh()->attempt_count);
        $worker->handle($created->id);
        $worker->handle($cancelled->id);
        $worker->handle($moved->id);
        $worker->handle($cancelled->id);
        $worker->handle($created->id);

        Http::assertSentCount(3);
        $expected = [
            [$created, 'professional_appointment_created', ['Ana María García López', 'Consulta', '22/03/2027', '11:00–12:00']],
            [$moved, 'professional_appointment_rescheduled', ['Ana María García López', 'Consulta', '22/03/2027', '11:00–12:00', '29/03/2027', '00:30–01:30']],
            [$cancelled, 'professional_appointment_cancelled', ['Ana María García López', 'Consulta', '29/03/2027', '00:30–01:30']],
        ];
        foreach (Http::recorded() as $index => [$request]) {
            /** @var Request $request */
            [$delivery, $template, $parameters] = $expected[$index];
            $delivery->refresh();
            $this->assertSame([
                'delivery_id' => (string) $delivery->id,
                'attempt_id' => $delivery->attempt_id,
                'phone_number_id' => '100',
                'message_type' => 'template',
                'recipient_phone' => '12025550180',
                'template_name' => $template,
                'template_language' => 'es_ES',
                'template_parameters' => $parameters,
            ], $request->data());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-only'));
            $this->assertSame(WhatsAppDeliveryState::Accepted, $delivery->state);
            $this->assertNotNull($delivery->accepted_at);
            $this->assertNull($delivery->delivered_at);
        }
    }

    public function test_reassignment_and_return_preserve_order_per_professional_independently_of_other_appointments(): void
    {
        [$business, $customer, $service, $previous] = $this->schedule();
        $replacement = $this->professional($business, $service, self::SecondPhone);
        Queue::fake([SendWhatsAppMessage::class]);
        $appointment = $this->create($business, $customer, $service, $previous);
        $this->reschedule($business, $appointment, self::OriginalStart, $replacement);
        $this->reschedule($business, $appointment, self::OriginalStart, $previous);
        [$first, $unassigned, $reassignedBack] = WhatsAppMessageDelivery::query()
            ->where('professional_id', $previous->id)->orderBy('appointment_audit_id')->get()->all();
        [$assignedReplacement, $unassignedReplacement] = WhatsAppMessageDelivery::query()
            ->where('professional_id', $replacement->id)->orderBy('appointment_audit_id')->get()->all();
        $otherAppointment = Appointment::factory()->for($customer)->for($service)->for($previous)->create([
            'starts_at' => '2027-03-22 14:00 UTC', 'ends_at' => '2027-03-22 15:00 UTC',
        ]);
        $this->assertInstanceOf(Appointment::class, $this->reschedule($business, $otherAppointment, self::MovedStart));
        $independent = WhatsAppMessageDelivery::query()
            ->whereRelation('appointmentAudit', 'appointment_id', $otherAppointment->id)->sole();
        $webhook = 'https://n8n.example.test/send';
        config([
            'whatsapp.outbound_url' => $webhook,
            'whatsapp.outbound_token' => 'test-only',
            'whatsapp.professional_notifications.enabled' => true,
        ]);
        Http::preventStrayRequests();
        Http::fake([$webhook => fn (Request $request) => Http::response([
            'status' => 'accepted', 'provider_message_id' => 'wamid.'.$request['delivery_id'],
        ])]);

        $worker = app(SendWhatsAppDelivery::class);
        foreach ([$reassignedBack, $unassigned, $assignedReplacement, $unassignedReplacement, $independent, $first, $reassignedBack, $unassigned, $reassignedBack] as $delivery) {
            $worker->handle($delivery->id);
        }

        $sent = Http::recorded();
        $this->assertSame(
            [$assignedReplacement->id, $unassignedReplacement->id, $independent->id, $first->id, $unassigned->id, $reassignedBack->id],
            $sent->map(fn (array $exchange): int => (int) $exchange[0]['delivery_id'])->all(),
        );
        $unassignment = $sent[4][0];
        $this->assertSame(
            ['professional_appointment_unassigned', 'es_ES', ['Ana María García López', 'Consulta', '22/03/2027', '11:00–12:00']],
            [$unassignment['template_name'], $unassignment['template_language'], $unassignment['template_parameters']],
        );
    }

    #[TestWith([self::OriginalStart, '22/03/2027', '11:00–12:00'])]
    #[TestWith([self::MovedStart, '29/03/2027', '00:30–01:30'])]
    public function test_reassignment_notifies_both_professionals_using_their_own_slots(string $newStart, string $newDate, string $newRange): void
    {
        [$business, $customer, $service, $previous] = $this->schedule();
        $replacement = $this->professional($business, $service, self::SecondPhone);
        $appointment = $this->existingAppointment($customer, $service, $previous);
        Queue::fake([SendWhatsAppMessage::class]);

        $result = $this->reschedule($business, $appointment, $newStart, $replacement);

        $this->assertSame($replacement->id, $result->professional_id);
        $audit = $appointment->audits()->sole();
        $deliveries = WhatsAppMessageDelivery::query()->where('appointment_audit_id', $audit->id)->get()->keyBy('professional_id');
        $this->assertSame([$previous->id, $replacement->id], $deliveries->keys()->sort()->values()->all());
        $this->assertSame(self::FirstPhone, $deliveries[$previous->id]->recipient_phone);
        $this->assertSame('professional_appointment_unassigned', $deliveries[$previous->id]->template_name);
        $this->assertSame('es_ES', $deliveries[$previous->id]->template_language);
        $this->assertSame(['Ana María García López', 'Consulta', '22/03/2027', '11:00–12:00'], $deliveries[$previous->id]->template_parameters);
        $this->assertSame(self::SecondPhone, $deliveries[$replacement->id]->recipient_phone);
        $this->assertSame('professional_appointment_created', $deliveries[$replacement->id]->template_name);
        $this->assertSame(['Ana María García López', 'Consulta', $newDate, $newRange], $deliveries[$replacement->id]->template_parameters);
        Queue::assertPushed(SendWhatsAppMessage::class, 2);
    }

    public function test_rejected_unchanged_buffer_only_and_attendance_operations_do_not_create_notifications(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        $appointment = $this->existingAppointment($customer, $service, $professional);
        Queue::fake([SendWhatsAppMessage::class]);

        $this->assertSame(CreateAppointmentOutcome::SlotUnavailable, $this->create($business, $customer, $service, $professional));
        $this->assertSame(RescheduleAppointmentOutcome::InvalidStart, $this->reschedule($business, $appointment, '2027-02-22 10:00 UTC'));
        $this->assertInstanceOf(Appointment::class, $this->reschedule($business, $appointment, self::OriginalStart));
        $this->assertDatabaseCount('appointment_audits', 0);
        $this->assertDatabaseCount('appointment_calendar_syncs', 0);

        $service->update(['buffer_before_minutes' => 3, 'buffer_after_minutes' => 7]);
        $result = $this->reschedule($business, $appointment, self::OriginalStart);
        $this->assertSame(3, $result->buffer_before_minutes);
        $this->assertSame(7, $result->buffer_after_minutes);
        $this->assertSame('rescheduled', $appointment->audits()->sole()->action);

        $this->travelTo('2027-03-22 12:00 UTC');
        $result = app(RecordAppointmentAttendance::class)->handle($business, $appointment->id, 'completed', 'system', 'scheduler', 'internal');
        $this->assertSame('completed', $result->status);
        $this->assertDatabaseCount('appointment_audits', 2);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
        Queue::assertNotPushed(SendWhatsAppMessage::class);
    }

    #[TestWith([true, 'missing_recipient'])]
    #[TestWith([false, 'invalid_recipient'])]
    public function test_unusable_recipient_on_either_side_of_reassignment_is_terminal_and_the_other_side_is_dispatched(bool $previousMissing, string $reason): void
    {
        [$business, $customer, $service, $previous] = $this->schedule();
        $replacement = $this->professional($business, $service, self::SecondPhone);
        $unusable = $previousMissing ? $previous : $replacement;
        $reachable = $previousMissing ? $replacement : $previous;
        DB::table('professionals')->where('id', $unusable->id)->update([
            'notification_phone' => $previousMissing ? null : 'not-e164',
        ]);
        $appointment = $this->existingAppointment($customer, $service, $previous);
        Queue::fake([SendWhatsAppMessage::class]);

        $this->assertInstanceOf(Appointment::class, $this->reschedule($business, $appointment, self::OriginalStart, $replacement));

        $terminal = WhatsAppMessageDelivery::query()->where('professional_id', $unusable->id)->sole();
        $pending = WhatsAppMessageDelivery::query()->where('professional_id', $reachable->id)->sole();
        $this->assertSame($reason, $terminal->terminal_reason);
        $this->assertSame(WhatsAppDeliveryState::Failed, $terminal->state);
        $this->assertNotNull($terminal->terminal_at);
        $this->assertNull($terminal->recipient_phone);
        $this->assertSame(0, $terminal->attempt_count);
        $this->assertSame(WhatsAppDeliveryState::Pending, $pending->state);
        Queue::assertPushedOnce(SendWhatsAppMessage::class);
        Queue::assertPushed(SendWhatsAppMessage::class, fn (SendWhatsAppMessage $job): bool => $job->deliveryId === $pending->id);

        $unusable->update(['notification_phone' => '+12025550182']);
        $this->assertSame($reason, $terminal->fresh()->terminal_reason);
        Queue::assertPushedOnce(SendWhatsAppMessage::class);
    }

    #[TestWith([[], null, 'missing_sender'])]
    #[TestWith([['100', '200'], null, 'ambiguous_sender'])]
    #[TestWith([['100', '200'], '999', 'invalid_sender'])]
    #[TestWith([['malformed'], null, 'invalid_sender'])]
    public function test_missing_ambiguous_or_invalid_sender_is_terminal_without_blocking_booking(array $senders, ?string $selected, string $reason): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        $otherBusiness = Business::factory()->create();
        config([
            'whatsapp.business_phone_number_map' => ['999' => $otherBusiness->id]
                + array_fill_keys($senders, $business->id),
            'whatsapp.professional_notifications.senders' => $selected === null ? [] : [$business->id => $selected],
        ]);
        Queue::fake([SendWhatsAppMessage::class]);

        $appointment = $this->create($business, $customer, $service, $professional);

        $this->assertInstanceOf(Appointment::class, $appointment);
        $delivery = WhatsAppMessageDelivery::sole();
        $this->assertSame($appointment->audits()->sole()->id, $delivery->appointment_audit_id);
        $this->assertSame($reason, $delivery->terminal_reason);
        $this->assertSame(WhatsAppDeliveryState::Failed, $delivery->state);
        $this->assertNotNull($delivery->terminal_at);
        $this->assertSame(0, $delivery->attempt_count);
        $this->assertNull($delivery->phone_number_id);
        $this->assertSame(self::FirstPhone, $delivery->recipient_phone);
        Queue::assertNotPushed(SendWhatsAppMessage::class);
    }

    public function test_explicit_sender_is_used_and_committed_obligation_survives_queue_dispatch_failure(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        config([
            'whatsapp.business_phone_number_map' => ['100' => $business->id, '00200' => $business->id],
            'whatsapp.professional_notifications.senders' => [$business->id => '00200'],
        ]);
        Log::spy();
        $queue = $this->mock(QueueContract::class);
        Queue::shouldReceive('connection')->with(null)->once()->andReturn($queue);
        $queue->shouldReceive('push')->once()->andReturnUsing(function (SendWhatsAppMessage $job): never {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame(WhatsAppMessageDelivery::sole()->id, $job->deliveryId);

            throw new RedisException('Simulated Redis dispatch failure');
        });

        $appointment = $this->create($business, $customer, $service, $professional);

        $this->assertInstanceOf(Appointment::class, $appointment);
        $delivery = WhatsAppMessageDelivery::sole();
        $this->assertSame('00200', $delivery->phone_number_id);
        $this->assertSame(WhatsAppDeliveryState::Pending, $delivery->state);
        $this->assertSame(0, $delivery->attempt_count);
        $this->assertSame($appointment->audits()->sole()->id, $delivery->appointment_audit_id);
        Log::shouldHaveReceived('warning')->once()->with('WhatsApp delivery readiness could not be dispatched.', [
            'delivery_id' => $delivery->id, 'exception_class' => RedisException::class,
        ]);
    }

    public function test_notification_persistence_failure_rolls_back_creation_and_audit(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        Queue::fake([SendWhatsAppMessage::class]);
        DB::statement("ALTER TABLE whatsapp_message_deliveries ADD CONSTRAINT test_reject_delivery CHECK (source <> 'professional')");

        $this->assertNotificationInsertFails(fn () => $this->create($business, $customer, $service, $professional));

        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('appointment_audits', 0);
        $this->assertDatabaseCount('appointment_calendar_syncs', 0);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
        Queue::assertNotPushed(SendWhatsAppMessage::class);
    }

    public function test_calendar_readiness_failure_preserves_the_booking_and_professional_notification(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        Queue::fake([SendWhatsAppMessage::class]);
        Log::spy();
        $signals = [];
        Event::listen(AppointmentCalendarSyncReady::class, function (AppointmentCalendarSyncReady $event) use (&$signals): never {
            $signals[] = [$event->syncId, DB::transactionLevel()];

            throw new RedisException('Simulated Calendar readiness failure');
        });

        $appointment = $this->create($business, $customer, $service, $professional);

        $this->assertInstanceOf(Appointment::class, $appointment);
        $this->assertModelExists($appointment);
        $sync = $appointment->calendarSync()->sole();
        $this->assertSame($appointment->audits()->sole()->id, $sync->desired_audit_id);
        $this->assertSame(AppointmentCalendarSyncState::Pending, $sync->state);
        $this->assertSame([[$sync->id, 0]], $signals);
        Queue::assertPushedOnce(SendWhatsAppMessage::class);
        Log::shouldHaveReceived('warning')->once()->with('Appointment Calendar synchronization readiness could not be dispatched.', [
            'sync_id' => $sync->id,
            'exception_class' => RedisException::class,
        ]);
    }

    public function test_failure_of_second_reassignment_notification_rolls_back_first_notification_and_appointment_change(): void
    {
        [$business, $customer, $service, $previous] = $this->schedule();
        $replacement = $this->professional($business, $service, self::SecondPhone);
        $appointment = $this->existingAppointment($customer, $service, $previous)->refresh();
        Queue::fake([SendWhatsAppMessage::class]);
        DB::statement("ALTER TABLE whatsapp_message_deliveries ADD CONSTRAINT test_reject_delivery CHECK (template_name <> 'professional_appointment_created')");

        $this->assertNotificationInsertFails(fn () => $this->reschedule($business, $appointment, self::MovedStart, $replacement));

        $this->assertSame($appointment->getAttributes(), $appointment->fresh()->getAttributes());
        $this->assertDatabaseCount('appointment_audits', 0);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
        Queue::assertNotPushed(SendWhatsAppMessage::class);
    }

    public function test_worker_and_reconciler_leave_professional_deliveries_untouched_by_default(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        Queue::fake([SendWhatsAppMessage::class]);
        Log::spy();
        config([
            'whatsapp.outbound_url' => 'https://n8n.example.test/send',
            'whatsapp.outbound_token' => 'test-only',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://n8n.example.test/send' => Http::response(['status' => 'accepted', 'provider_message_id' => 'test'])]);
        $appointment = $this->create($business, $customer, $service, $professional);
        $pending = WhatsAppMessageDelivery::sole();
        $professional->update(['notification_phone' => null]);
        app(CancelAppointment::class)->handle($business, $customer->id, $appointment->id, 'system', 'scheduler', 'internal');
        $terminal = WhatsAppMessageDelivery::query()->whereNotNull('terminal_at')->sole();

        app(SendWhatsAppDelivery::class)->handle($pending->id);
        app(ReconcileWhatsAppDeliveries::class)();

        $this->assertSame($pending->getAttributes(), $pending->fresh()->getAttributes());
        $this->assertSame($terminal->getAttributes(), $terminal->fresh()->getAttributes());
        Queue::assertPushedOnce(SendWhatsAppMessage::class);
        Log::shouldNotHaveReceived('warning');
        Http::assertNothingSent();
    }

    public function test_exact_lead_time_reminder_is_persisted_but_the_default_send_gate_excludes_it_from_send_paths(): void
    {
        [$business, $customer, $service, $professional] = $this->schedule();
        $business->update(['customer_reminders_enabled' => true, 'customer_reminder_minutes' => 1440]);
        $professional->update(['notification_phone' => null]);
        $this->travelTo('2027-03-21 10:00:00 UTC');
        $webhook = 'https://n8n.example.test/send';
        config([
            'whatsapp.outbound_url' => $webhook,
            'whatsapp.outbound_token' => 'test-only',
            'whatsapp.professional_notifications.enabled' => true,
        ]);
        Http::preventStrayRequests();
        Http::fake([$webhook => Http::response()]);
        Queue::fake([SendWhatsAppMessage::class]);

        $this->assertInstanceOf(Appointment::class, $this->create($business, $customer, $service, $professional));
        $reminder = WhatsAppMessageDelivery::query()->where('source', 'customer_reminder')->sole();
        $this->assertTrue($reminder->scheduled_at->equalTo(now()));
        $this->assertSame(WhatsAppDeliveryState::Pending, $reminder->state);

        app(SendWhatsAppDelivery::class)->handle($reminder->id);
        app(ReconcileWhatsAppDeliveries::class)();

        $this->assertSame($reminder->getAttributes(), $reminder->fresh()->getAttributes());
        Queue::assertNotPushed(SendWhatsAppMessage::class);
        Http::assertNothingSent();
    }

    private function assertNotificationInsertFails(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Notification persistence failure did not propagate.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->errorInfo[0]);
            $this->assertStringContainsString('test_reject_delivery', $exception->getMessage());
        }
    }

    /** @return array{Business, Customer, Service, Professional} */
    private function schedule(): array
    {
        $business = Business::factory()->create(['timezone' => 'Europe/Madrid']);
        $customer = Customer::factory()->has(ChannelIdentity::factory(), 'channelIdentities')->create([
            'first_name' => 'Ana María', 'last_name' => 'García López', 'phone' => '+12025550183',
        ]);
        $service = Service::factory()->for($business)->create([
            'name' => 'Consulta', 'active' => true, 'duration_minutes' => 60,
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
        ]);
        BusinessOperatingHour::factory()->for($business)->create([
            'weekday' => 'monday', 'opens_at' => '00:00', 'closes_at' => '23:59',
        ]);
        config(['whatsapp.business_phone_number_map' => ['100' => $business->id]]);

        return [$business, $customer, $service, $this->professional($business, $service, self::FirstPhone)];
    }

    private function professional(Business $business, Service $service, string $phone): Professional
    {
        $professional = Professional::factory()->for($business)->create(['notification_phone' => $phone]);
        $professional->services()->attach($service);
        ProfessionalAvailabilityInterval::factory()->for($professional)->create([
            'weekday' => 'monday', 'starts_at' => '00:00', 'ends_at' => '23:59',
        ]);

        return $professional;
    }

    private function create(Business $business, Customer $customer, Service $service, Professional $professional): Appointment|CreateAppointmentOutcome
    {
        return app(CreateAppointment::class)->handle(
            $business, $customer->id, $service->id, $professional->id, new DateTimeImmutable(self::OriginalStart),
            'system', 'scheduler', 'internal',
        );
    }

    private function existingAppointment(Customer $customer, Service $service, Professional $professional): Appointment
    {
        return Appointment::factory()->for($customer)->for($service)->for($professional)->create([
            'starts_at' => self::OriginalStart, 'ends_at' => '2027-03-22 11:00 UTC',
        ]);
    }

    private function reschedule(Business $business, Appointment $appointment, string $start, ?Professional $professional = null): Appointment|RescheduleAppointmentOutcome
    {
        return app(RescheduleAppointment::class)->handle(
            $business, $appointment->customer_id, $appointment->id, new DateTimeImmutable($start), $professional?->id,
            'system', 'scheduler', 'internal',
        );
    }
}
