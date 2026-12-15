<?php

namespace Tests\Feature;

use App\Application\Appointment\AppendAppointmentAudit;
use App\Application\WhatsApp\AcceptWhatsAppInboundMessage;
use App\Application\WhatsApp\ReconcileWhatsAppDeliveries;
use App\Application\WhatsApp\SendWhatsAppDelivery;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Application\WhatsApp\WhatsAppTransport;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\Service;
use App\Models\WhatsAppMessageDelivery;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\CustomerReminder;
use Tests\Fixtures\FakeWhatsAppTransport;
use Tests\TestCase;

class WhatsAppDeliveryRecoveryTest extends TestCase
{
    use DatabaseMigrations;

    private const Webhook = 'https://n8n.example.test/webhook/appointment-assistant/whatsapp/send';

    private const SenderPhone = '12025550104';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfMinute());
        config(['whatsapp.outbound_url' => self::Webhook, 'whatsapp.outbound_token' => 'outbound-test-token']);
        Queue::fake([SendWhatsAppMessage::class]);
        Http::preventStrayRequests();
    }

    public function test_recovers_lost_dispatch_and_only_authorizes_retries_at_the_persisted_boundaries(): void
    {
        $delivery = $this->createDelivery('initial');
        Http::fake([self::Webhook => Http::response(['status' => 'rejected', 'provider_error_code' => '130429'])]);
        Queue::fake([SendWhatsAppMessage::class]);

        $this->runScheduleTick();
        $this->runQueuedDelivery($delivery);
        $attemptIds = [$delivery->refresh()->attempt_id];
        $this->assertSame(WhatsAppDeliveryState::Failed, $delivery->state);
        $this->assertTrue($delivery->next_attempt_at->equalTo(now()->addSeconds(30)));
        $this->assertNull($delivery->terminal_at);

        foreach ([1 => 30, 2 => 120] as $attempt => $delay) {
            Queue::fake([SendWhatsAppMessage::class]);
            Cache::store('array')->flush();
            $this->travel($delay - 1)->seconds();
            $this->reconcile();
            $this->runJob($delivery);
            Queue::assertNotPushed(SendWhatsAppMessage::class);
            Http::assertSentCount($attempt);

            $this->travel(1)->second();
            $this->reconcile();
            $this->runQueuedDelivery($delivery);
            $attemptIds[] = $delivery->refresh()->attempt_id;
            $this->assertSame($attempt + 1, $delivery->attempt_count);
        }

        Queue::fake([SendWhatsAppMessage::class]);
        $this->travel(5)->minutes();
        $this->reconcile();
        $this->runJob($delivery);

        Queue::assertNotPushed(SendWhatsAppMessage::class);
        Http::assertSentCount(3);
        $this->assertCount(3, array_unique($attemptIds));
        foreach (Http::recorded() as $index => [$request]) {
            $this->assertSame((string) $delivery->id, $request['delivery_id']);
            $this->assertSame($attemptIds[$index], $request['attempt_id']);
            $this->assertSame(self::SenderPhone, $request['recipient_phone']);
        }
        $this->assertSame('retry_exhausted', $delivery->refresh()->terminal_reason);
        $this->assertNotNull($delivery->terminal_at);
        $this->assertNull($delivery->next_attempt_at);
    }

    public function test_the_attempt_budget_and_backoff_are_configurable(): void
    {
        config(['whatsapp.delivery.max_attempts' => 2, 'whatsapp.delivery.retry_delays_seconds' => [7]]);
        $delivery = $this->createDelivery('custom');
        Http::fake([self::Webhook => Http::response(['status' => 'rejected', 'provider_error_code' => '131056'])]);

        $this->runJob($delivery);
        $this->assertTrue($delivery->refresh()->next_attempt_at->equalTo(now()->addSeconds(7)));
        $this->travel(7)->seconds();
        $this->runJob($delivery);
        $this->runJob($delivery);

        Http::assertSentCount(2);
        $this->assertSame('retry_exhausted', $delivery->refresh()->terminal_reason);
    }

    #[TestWith(['131030', 200, WhatsAppDeliveryState::Failed, 'provider_rejected'])]
    #[TestWith(['131031', 200, WhatsAppDeliveryState::Failed, 'provider_rejected'])]
    #[TestWith(['131000', 200, WhatsAppDeliveryState::Uncertain, null])]
    #[TestWith(['131016', 200, WhatsAppDeliveryState::Uncertain, null])]
    #[TestWith(['130429', 502, WhatsAppDeliveryState::Uncertain, null])]
    public function test_only_proven_non_acceptance_can_use_the_retry_budget(
        string $code,
        int $httpStatus,
        WhatsAppDeliveryState $state,
        ?string $terminalReason,
    ): void {
        $delivery = $this->createDelivery('failure');
        Http::fake([self::Webhook => Http::response(['status' => 'rejected', 'provider_error_code' => $code], $httpStatus)]);

        $this->runJob($delivery);
        $delivery->refresh();
        $this->assertSame($state, $delivery->state);
        $this->assertSame($terminalReason, $delivery->terminal_reason);
        $this->assertNull($delivery->next_attempt_at);
        if ($state === WhatsAppDeliveryState::Uncertain) {
            $this->assertTrue($delivery->uncertain_until->equalTo(now()->addSeconds(180)));
        }

        $this->travel(120)->seconds();
        $this->runJob($delivery);
        Http::assertSentCount(1);
    }

    public function test_uncertainty_expires_once_at_180_seconds_even_if_transport_is_unconfigured(): void
    {
        $delivery = $this->createDelivery('uncertain');
        Http::fake([self::Webhook => Http::failedConnection()]);
        $this->runJob($delivery);
        $deadline = $delivery->refresh()->uncertain_until;
        $this->assertTrue($deadline->equalTo(now()->addSeconds(180)));
        config(['whatsapp.outbound_token' => null]);
        Queue::fake([SendWhatsAppMessage::class]);

        $this->travelTo($deadline->subSecond());
        $this->reconcile();
        $this->assertNull($delivery->refresh()->terminal_at);
        $this->assertTrue($delivery->uncertain_until->equalTo($deadline));

        $this->travelTo($deadline);
        $this->reconcile();
        $this->assertTrue($delivery->refresh()->terminal_at->equalTo($deadline));
        $this->assertSame('uncertainty_expired', $delivery->terminal_reason);
        $this->assertSame(WhatsAppDeliveryState::Uncertain, $delivery->state);

        $this->travel(1)->minute();
        $this->reconcile();
        $this->assertTrue($delivery->refresh()->terminal_at->equalTo($deadline));
        $this->assertTrue($delivery->uncertain_until->equalTo($deadline));
        $this->assertSame(1, $delivery->attempt_count);
        Queue::assertNotPushed(SendWhatsAppMessage::class);
        Http::assertSentCount(1);
    }

    public function test_reconciliation_is_bounded_and_advances_past_eligible_deliveries_that_remain_pending(): void
    {
        config(['whatsapp.delivery.reconciliation_batch_size' => 1]);
        $first = $this->createDelivery('first');
        $second = $this->createDelivery('second');
        Queue::fake([SendWhatsAppMessage::class]);

        $schedule = app(Schedule::class)->events();
        $this->assertSame(30, collect($schedule)->firstWhere('description', 'whatsapp:delivery:reconcile')->repeatSeconds);
        $this->assertNull(collect($schedule)->firstWhere('description', 'conversation:reconcile')->repeatSeconds);
        $this->runScheduleTick();
        Queue::assertPushedOnce(SendWhatsAppMessage::class);
        Queue::assertPushed(SendWhatsAppMessage::class, fn ($job) => $job->deliveryId === $first->id);

        $this->createDelivery('later');
        Queue::fake([SendWhatsAppMessage::class]);
        $this->travel(30)->seconds();
        $this->runScheduleTick();
        Queue::assertPushedOnce(SendWhatsAppMessage::class);
        Queue::assertPushed(SendWhatsAppMessage::class, fn ($job) => $job->deliveryId === $second->id);
        $this->assertSame(0, $first->refresh()->attempt_count);
        $this->assertSame(0, $second->refresh()->attempt_count);
    }

    public function test_future_reminders_do_not_use_capacity_and_due_reminders_recover_without_a_dispatch(): void
    {
        config([
            'whatsapp.customer_reminders.enabled' => true,
            'whatsapp.professional_notifications.enabled' => true,
            'whatsapp.delivery.reconciliation_batch_size' => 1,
        ]);
        $reminder = CustomerReminder::schedule(Business::factory()->create(), startsInMinutes: 11);
        $reactive = $this->createDelivery('mixed');
        $appointment = $reminder->appointmentAudit->appointment;
        $professional = WhatsAppMessageDelivery::query()->create([
            'source' => WhatsAppMessageDelivery::ProfessionalSource,
            'appointment_audit_id' => $reminder->appointment_audit_id,
            'professional_id' => $appointment->professional_id,
            'phone_number_id' => $reminder->phone_number_id,
            'recipient_phone' => '+34623456789',
            'template_name' => 'professional_appointment_created',
            'template_language' => 'es_ES',
            'template_parameters' => ['Ana', 'Consulta', '01/01/2030', '12:11–12:41'],
        ]);
        $transport = $this->fakeReminderTransport();
        $this->travelTo($reminder->scheduled_at->subSecond());
        $this->runJob($reminder);

        foreach ([$reactive, $professional] as $delivery) {
            Queue::fake([SendWhatsAppMessage::class]);
            $this->reconcile();
            $this->runQueuedDelivery($delivery);
        }
        $this->assertSame(0, $reminder->refresh()->attempt_count);

        Queue::fake([SendWhatsAppMessage::class]);
        $this->travelTo($reminder->scheduled_at);
        $this->reconcile();
        $this->runQueuedDelivery($reminder);
        $this->runJob($reminder);

        $this->assertSame([$reactive->id, $professional->id, $reminder->id], array_column($transport->sent, 'id'));
        $this->assertSame(WhatsAppDeliveryState::Accepted, $reminder->refresh()->state);
        $this->assertSame(1, $reminder->attempt_count);
    }

    #[TestWith(['disabled'])]
    #[TestWith(['unavailable'])]
    #[TestWith(['suspended'])]
    public function test_reconciliation_expires_reminders_at_appointment_start_without_transport(string $obstacle): void
    {
        config(['whatsapp.customer_reminders.enabled' => $obstacle !== 'disabled']);
        $reminder = CustomerReminder::schedule(Business::factory()->create(), startsInMinutes: 1, leadMinutes: 1, sender: '00100');
        $start = $reminder->appointmentAudit->appointment->starts_at;
        $transport = $this->fakeReminderTransport();
        $transport->configured = $obstacle !== 'unavailable';
        if ($obstacle === 'suspended') {
            $reactive = $this->createDelivery('suspending');
            DB::table('whatsapp_channel_suspensions')->insert([
                'phone_number_id' => $reminder->phone_number_id, 'delivery_id' => $reactive->id,
                'provider_error_code' => '131031', 'suspended_at' => now(),
            ]);
            Queue::fake([SendWhatsAppMessage::class]);
        }

        $this->travelTo($start->subSecond());
        $this->reconcile();
        $this->runJob($reminder);
        $this->assertNull($reminder->refresh()->terminal_at);

        $this->travelTo($start);
        $this->reconcile();
        $this->runJob($reminder);

        Queue::assertNotPushed(SendWhatsAppMessage::class);
        $this->assertSame([], $transport->sent);
        $this->assertSame(0, $reminder->refresh()->attempt_count);
        $this->assertSame('appointment_started', $reminder->terminal_reason);
        $this->assertTrue($reminder->terminal_at->equalTo($start));
    }

    #[TestWith([60])]
    #[TestWith([61])]
    public function test_a_proven_temporary_reminder_rejection_cannot_retry_at_or_after_appointment_start(int $delay): void
    {
        config(['whatsapp.customer_reminders.enabled' => true, 'whatsapp.delivery.retry_delays_seconds' => [$delay]]);
        $reminder = CustomerReminder::schedule(Business::factory()->create(), startsInMinutes: 1, leadMinutes: 1);
        $transport = $this->fakeReminderTransport(fn () => ['state' => WhatsAppDeliveryState::Failed, 'provider_error_code' => '130429']);
        $this->runJob($reminder);
        $this->assertTrue($reminder->refresh()->next_attempt_at->equalTo(now()->addSeconds($delay)));
        $attempt = $reminder->attempt_id;
        $this->travel(60)->seconds();

        $this->reconcile();
        $this->runJob($reminder);

        $this->assertCount(1, $transport->sent);
        $this->assertSame($attempt, $reminder->refresh()->attempt_id);
        $this->assertSame('appointment_started', $reminder->terminal_reason);
        $this->assertNull($reminder->next_attempt_at);
        Queue::assertNotPushed(SendWhatsAppMessage::class);
    }

    public function test_reminder_retries_only_after_backoff_and_does_not_retry_an_uncertain_attempt(): void
    {
        config(['whatsapp.customer_reminders.enabled' => true]);
        $reminder = CustomerReminder::schedule(Business::factory()->create());
        $transport = $this->fakeReminderTransport(fn (WhatsAppMessageDelivery $delivery) => $delivery->attempt_count === 1
            ? ['state' => WhatsAppDeliveryState::Failed, 'provider_error_code' => '130429']
            : ['state' => WhatsAppDeliveryState::Uncertain]);
        $this->runJob($reminder);
        $firstAttempt = $reminder->refresh()->attempt_id;
        $this->travel(29)->seconds();
        $this->reconcile();
        $this->runJob($reminder);
        Queue::assertNotPushed(SendWhatsAppMessage::class);
        $this->assertCount(1, $transport->sent);

        $this->travel(1)->second();
        $this->reconcile();
        $this->runQueuedDelivery($reminder);
        $this->assertSame(WhatsAppDeliveryState::Uncertain, $reminder->refresh()->state);
        $this->assertNotSame($firstAttempt, $reminder->attempt_id);
        $deadline = $reminder->uncertain_until;
        Queue::fake([SendWhatsAppMessage::class]);
        $this->travelTo($deadline);
        $this->reconcile();
        $this->runJob($reminder);

        Queue::assertNotPushed(SendWhatsAppMessage::class);
        $this->assertCount(2, $transport->sent);
        $this->assertSame('uncertainty_expired', $reminder->refresh()->terminal_reason);
        $this->assertTrue($reminder->terminal_at->equalTo($deadline));
    }

    #[TestWith(['revision', 'appointment_schedule_changed'])]
    #[TestWith(['service', 'appointment_schedule_changed'])]
    #[TestWith(['timing', 'appointment_schedule_changed'])]
    #[TestWith(['recipient', 'reminder_recipient_changed'])]
    #[TestWith(['sender', 'reminder_sender_changed'])]
    public function test_reminder_with_a_stale_revision_or_route_cannot_claim_an_attempt(string $change, string $reason): void
    {
        config(['whatsapp.customer_reminders.enabled' => true]);
        $business = Business::factory()->create();
        $reminder = CustomerReminder::schedule($business);
        $appointment = $reminder->appointmentAudit->appointment;
        $transport = $this->fakeReminderTransport();
        $snapshot = $reminder->appointmentAudit->after_state;
        match ($change) {
            'revision' => app(AppendAppointmentAudit::class)->handle(
                $appointment, 'rescheduled', 'system', 'scheduler', 'internal',
                array_replace($snapshot, ['starts_at' => $appointment->starts_at->addMinute()->toJSON()]), $snapshot,
            ),
            'service' => $appointment->update(['service_id' => Service::factory()->for($business)->create()->id]),
            'timing' => $appointment->update(['ends_at' => $appointment->ends_at->addMinute()]),
            'recipient' => $appointment->customer->update(['phone' => '+34687654321']),
            'sender' => config(['whatsapp.business_phone_number_map' => ['100' => $business->id, '200' => $business->id],
                'whatsapp.professional_notifications.senders' => [$business->id => '200']]),
        };

        $this->runJob($reminder);

        $this->assertSame([], $transport->sent);
        $this->assertSame(0, $reminder->refresh()->attempt_count);
        $this->assertSame($reason, $reminder->terminal_reason);
        $this->assertSame('100', $reminder->phone_number_id);
        $this->assertSame('+34612345678', $reminder->recipient_phone);
    }

    public function test_current_policy_buffer_and_presentation_changes_do_not_invalidate_the_reminder_snapshot(): void
    {
        config(['whatsapp.customer_reminders.enabled' => true]);
        $business = Business::factory()->create();
        $reminder = CustomerReminder::schedule($business);
        $parameters = $reminder->template_parameters;
        $appointment = $reminder->appointmentAudit->appointment;
        $snapshot = $reminder->appointmentAudit->after_state;
        $business->update(['customer_reminders_enabled' => false, 'customer_reminder_minutes' => 20, 'timezone' => 'UTC']);
        $appointment->professional->update(['display_name' => 'Updated']);
        $appointment->customer->update(['phone' => '+34 612 345 678']);
        $appointment->update(['buffer_before_minutes' => 1]);
        app(AppendAppointmentAudit::class)->handle(
            $appointment, 'rescheduled', 'system', 'scheduler', 'internal', $snapshot,
            array_replace($snapshot, ['buffer_before_minutes' => 1]),
        );
        $transport = $this->fakeReminderTransport();

        $this->runJob($reminder);

        $this->assertCount(1, $transport->sent);
        $this->assertSame($parameters, $transport->sent[0]->template_parameters);
        $this->assertSame(WhatsAppDeliveryState::Accepted, $reminder->refresh()->state);
    }

    #[TestWith([true, 'appointment_started'])]
    #[TestWith([false, 'reminder_recipient_changed'])]
    public function test_final_authorization_rechecks_appointment_start_and_contact_after_the_claim_commits(bool $atStart, string $reason): void
    {
        config(['whatsapp.customer_reminders.enabled' => true]);
        $reminder = CustomerReminder::schedule(Business::factory()->create(), startsInMinutes: 1, leadMinutes: 1);
        $appointment = $reminder->appointmentAudit->appointment;
        $transport = $this->fakeReminderTransport();
        WhatsAppMessageDelivery::updated(function (WhatsAppMessageDelivery $delivery) use ($reminder, $appointment, $atStart): void {
            if ($delivery->is($reminder) && $delivery->wasChanged('attempt_id')) {
                DB::afterCommit(function () use ($appointment, $atStart): void {
                    if ($atStart) {
                        $this->travelTo($appointment->starts_at);
                    } else {
                        $appointment->customer->update(['phone' => null]);
                    }
                });
            }
        });

        $this->runJob($reminder);

        $this->assertSame([], $transport->sent);
        $this->assertSame(1, $reminder->refresh()->attempt_count);
        $this->assertSame($reason, $reminder->terminal_reason);
        $this->assertNotNull($reminder->attempt_id);
    }

    private function fakeReminderTransport(?\Closure $respond = null): FakeWhatsAppTransport
    {
        $transport = new FakeWhatsAppTransport($respond);
        $this->app->instance(WhatsAppTransport::class, $transport);

        return $transport;
    }

    private function createDelivery(string $message): WhatsAppMessageDelivery
    {
        app(AcceptWhatsAppInboundMessage::class)->handle(Business::factory()->create(), [
            'phone_number_id' => '00100',
            'sender_id' => 'US.TEST-SENDER',
            'sender_phone' => self::SenderPhone,
            'message_id' => $message,
            'message_type' => 'image',
        ]);

        return WhatsAppMessageDelivery::query()->whereRelation('inboundEvent', 'message_id', $message)->sole();
    }

    private function reconcile(): void
    {
        app(ReconcileWhatsAppDeliveries::class)();
    }

    private function runQueuedDelivery(WhatsAppMessageDelivery $delivery): void
    {
        Queue::assertPushedOnce(SendWhatsAppMessage::class);
        Queue::assertPushedOn('whatsapp-delivery', SendWhatsAppMessage::class, ['deliveryId' => $delivery->id]);
        Queue::pushed(SendWhatsAppMessage::class)->sole()->handle(app(SendWhatsAppDelivery::class));
    }

    private function runJob(WhatsAppMessageDelivery $delivery): void
    {
        (new SendWhatsAppMessage($delivery->id))->handle(app(SendWhatsAppDelivery::class));
    }
}
