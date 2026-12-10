<?php

namespace Tests\Feature;

use App\Application\Appointment\AppendAppointmentAudit;
use App\Application\Appointment\CancelAppointment;
use App\Application\Appointment\RecordProfessionalNotifications;
use App\Application\Conversation\AiTurnState;
use App\Application\WhatsApp\AcceptWhatsAppInboundMessage;
use App\Application\WhatsApp\ReconcileWhatsAppDeliveries;
use App\Application\WhatsApp\SendWhatsAppDelivery;
use App\Application\WhatsApp\WhatsAppChannelSuspension;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Appointment;
use App\Models\AppointmentAudit;
use App\Models\Business;
use App\Models\ChannelIdentity;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\Service;
use App\Models\WhatsAppMessageDelivery;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\WhatsAppText;
use Tests\TestCase;

class ProfessionalNotificationDeliveryTest extends TestCase
{
    use DatabaseMigrations;

    private const Webhook = 'https://n8n.example.test/send';

    private const PhoneNumberId = '100';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2030-01-01 12:00 UTC');
        config([
            'whatsapp.outbound_url' => self::Webhook,
            'whatsapp.outbound_token' => 'outbound-test-token',
            'whatsapp.inbound_token' => 'callback-test-token',
            'whatsapp.professional_notifications.enabled' => true,
            'whatsapp.professional_notifications.senders' => [],
        ]);
        Http::preventStrayRequests();
    }

    public function test_reconciliation_recovers_lost_dispatch_and_blocks_successors_until_retries_are_exhausted(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);
        config(['whatsapp.delivery.max_attempts' => 2, 'whatsapp.delivery.retry_delays_seconds' => [30]]);
        $business = Business::factory()->create();
        $appointment = $this->appointment($business);
        $created = $this->recordCreation($business, $appointment);
        $cancelled = $this->cancel($business, $appointment);
        Http::fake([self::Webhook => Http::sequence()
            ->push(['status' => 'rejected', 'provider_error_code' => '130429'])
            ->push(['status' => 'rejected', 'provider_error_code' => '130429'])
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.cancellation'])]);

        $this->reconcileAndRun($created);
        $this->assertSame(WhatsAppDeliveryState::Failed, $created->refresh()->state);
        $this->assertNull($created->terminal_at);
        $this->assertTrue($created->next_attempt_at->equalTo(now()->addSeconds(30)));
        $firstAttempt = $created->attempt_id;
        $this->travel(29)->seconds();
        Queue::fake([SendWhatsAppMessage::class]);
        app(ReconcileWhatsAppDeliveries::class)();
        Queue::assertNotPushed(SendWhatsAppMessage::class);
        $this->runJob($cancelled);
        $this->assertSame(0, $cancelled->refresh()->attempt_count);

        $this->travel(1)->second();
        $this->reconcileAndRun($created);
        $this->assertSame('retry_exhausted', $created->refresh()->terminal_reason);
        $this->assertSame(2, $created->attempt_count);
        $this->assertNotSame($firstAttempt, $created->attempt_id);
        $this->postStatus($created, ['attempt_id' => $firstAttempt])->assertNotFound();
        $this->reconcileAndRun($cancelled);

        Http::assertSentCount(3);
        $this->assertSame(WhatsAppDeliveryState::Accepted, $cancelled->refresh()->state);
        $this->assertSame('cancelled', $appointment->refresh()->status);
        $this->assertSame(2, $appointment->audits()->count());
    }

    public function test_uncertainty_blocks_successors_until_expiration_and_late_evidence_does_not_authorize_another_send(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);
        $business = Business::factory()->create();
        $appointment = $this->appointment($business);
        $created = $this->recordCreation($business, $appointment);
        $cancelled = $this->cancel($business, $appointment);
        Http::fake([self::Webhook => Http::sequence()
            ->push(['status' => 'uncertain'])
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.cancellation'])]);

        $this->runJob($created);
        $this->assertSame(WhatsAppDeliveryState::Uncertain, $created->refresh()->state);
        $this->travelTo($created->uncertain_until->subSecond());
        Queue::fake([SendWhatsAppMessage::class]);
        app(ReconcileWhatsAppDeliveries::class)();
        Queue::assertNotPushed(SendWhatsAppMessage::class);
        $this->runJob($created);
        $this->runJob($cancelled);
        Http::assertSentCount(1);
        $this->assertSame(0, $cancelled->refresh()->attempt_count);

        $this->travel(1)->second();
        $this->reconcileAndRun($cancelled);
        $this->assertSame('uncertainty_expired', $created->refresh()->terminal_reason);
        $terminalAt = $created->terminal_at;
        $this->postStatus($created, ['status' => 'read'])->assertNoContent();
        $this->runJob($created);

        Http::assertSentCount(2);
        $this->assertSame(WhatsAppDeliveryState::Delivered, $created->refresh()->state);
        $this->assertSame('uncertainty_expired', $created->terminal_reason);
        $this->assertTrue($created->terminal_at->equalTo($terminalAt));
        $this->assertSame(1, $created->attempt_count);
        $this->assertNull($created->terminal_handled_at);
    }

    public function test_callback_before_response_preserves_delivery_evidence_and_duplicate_or_delayed_callbacks_are_harmless(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);
        $business = Business::factory()->create();
        $delivery = $this->recordCreation($business, $this->appointment($business));
        Http::fake([self::Webhook => function () use ($delivery): PromiseInterface {
            $this->assertSame(0, DB::transactionLevel());
            $this->postStatus($delivery->fresh(), ['phone_number_id' => '00200'])->assertConflict();
            $this->postStatus($delivery->fresh())->assertNoContent();

            return Http::response(['status' => 'rejected', 'provider_error_code' => '130429']);
        }]);

        $this->runJob($delivery);
        $this->assertSame(WhatsAppDeliveryState::Delivered, $delivery->refresh()->state);
        $deliveredAt = $delivery->delivered_at;
        $this->travel(5)->minutes();
        $this->postStatus($delivery, ['attempt_id' => null])->assertNoContent();
        $this->postStatus($delivery, ['status' => 'sent'])->assertNoContent();
        $this->postStatus($delivery, ['status' => 'failed', 'provider_error_code' => '131031'])->assertNoContent();
        $this->postStatus($delivery, ['provider_message_id' => 'wamid.conflicting'])->assertConflict();
        $this->runJob($delivery);

        Http::assertSentCount(1);
        $this->assertSame(1, $delivery->refresh()->attempt_count);
        $this->assertTrue($delivery->delivered_at->equalTo($deliveredAt));
        $this->assertNull($delivery->next_attempt_at);
        $this->assertNull($delivery->terminal_at);
        $this->assertNull($delivery->delivery_evidence_order);
        $this->assertDatabaseCount('whatsapp_channel_suspensions', 0);
    }

    public function test_provider_references_are_shared_between_sources_and_scoped_by_sender_snapshot(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);
        $business = Business::factory()->create();
        $reactive = $this->reactiveDelivery($business);
        $collision = $this->recordCreation($business, $this->appointment($business));
        $otherSender = $this->recordCreation($business, $this->appointment($business), '00200');
        Http::fake([self::Webhook => Http::response(['status' => 'accepted', 'provider_message_id' => 'wamid.example'])]);

        $this->runJob($reactive);
        $this->runJob($collision);
        $this->runJob($otherSender);
        $this->postStatus($collision->refresh())->assertConflict();
        $this->postStatus($otherSender->refresh(), ['attempt_id' => null, 'phone_number_id' => '00200'])->assertNoContent();

        $this->assertSame(WhatsAppDeliveryState::Uncertain, $collision->refresh()->state);
        $this->assertNull($collision->provider_message_id);
        $this->assertSame(WhatsAppDeliveryState::Accepted, $reactive->refresh()->state);
        $this->assertNull($reactive->delivered_at);
        $this->assertSame(WhatsAppDeliveryState::Delivered, $otherSender->refresh()->state);
    }

    #[TestWith([false, 'provider_rejected'])]
    #[TestWith([true, 'provider_delivery_failed'])]
    public function test_professional_failure_does_not_interrupt_customer_work_or_suspend_the_shared_sender(bool $callback, string $reason): void
    {
        Queue::fake([SendWhatsAppMessage::class]);
        $business = Business::factory()->create();
        $turn = WhatsAppText::accept($business, 'customer', 'wamid.customer', 'Hola');
        $appointment = $this->appointment($business);
        $delivery = $this->recordCreation($business, $appointment);
        Http::fake([self::Webhook => Http::response($callback
            ? ['status' => 'accepted', 'provider_message_id' => 'wamid.example']
            : ['status' => 'rejected', 'provider_error_code' => '131031'])]);

        $this->runJob($delivery);
        if ($callback) {
            $this->postStatus($delivery->refresh(), ['status' => 'failed', 'provider_error_code' => '131031'])->assertNoContent();
        }
        app(ReconcileWhatsAppDeliveries::class)();
        $this->runJob($delivery);

        Http::assertSentCount(1);
        $this->assertSame($reason, $delivery->refresh()->terminal_reason);
        $this->assertSame('131031', $delivery->provider_error_code);
        $this->assertNull($delivery->terminal_handled_at);
        $this->assertFalse($delivery->terminal_blocks_successors);
        $this->assertDatabaseCount('whatsapp_channel_suspensions', 0);
        $this->assertSame(AiTurnState::Pending, $turn->refresh()->state);
        $this->assertNull($turn->inboundMessage->conversation->interrupted_at);
        $this->assertModelExists($appointment);
        $this->assertSame($appointment->audits()->sole()->id, $delivery->appointment_audit_id);
    }

    public function test_existing_sender_suspension_leaves_professional_work_pending_until_resumed(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);
        $business = Business::factory()->create();
        $reactive = $this->reactiveDelivery($business);
        $professional = $this->recordCreation($business, $this->appointment($business));
        Http::fake([self::Webhook => Http::sequence()
            ->push(['status' => 'rejected', 'provider_error_code' => '131031'])
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.professional'])]);

        $this->runJob($reactive);
        Queue::fake([SendWhatsAppMessage::class]);
        app(ReconcileWhatsAppDeliveries::class)();
        Queue::assertNotPushed(SendWhatsAppMessage::class);
        $this->runJob($professional);

        Http::assertSentCount(1);
        $this->assertSame(0, $professional->refresh()->attempt_count);
        $this->assertSame(WhatsAppDeliveryState::Pending, $professional->state);
        $this->assertTrue(app(WhatsAppChannelSuspension::class)->resume(self::PhoneNumberId));
        $this->reconcileAndRun($professional);

        Http::assertSentCount(2);
        $this->assertSame(WhatsAppDeliveryState::Accepted, $professional->refresh()->state);
    }

    private function appointment(Business $business): Appointment
    {
        return Appointment::factory()
            ->for(Customer::factory()->has(ChannelIdentity::factory(), 'channelIdentities'))
            ->for(Service::factory()->for($business))
            ->for(Professional::factory()->for($business)->state(['notification_phone' => '+12025550180']))
            ->create(['starts_at' => '2030-02-01 10:00 UTC', 'ends_at' => '2030-02-01 11:00 UTC']);
    }

    private function recordCreation(Business $business, Appointment $appointment, string $sender = self::PhoneNumberId): WhatsAppMessageDelivery
    {
        config(['whatsapp.business_phone_number_map' => [$sender => $business->id]]);
        $audit = DB::transaction(function () use ($business, $appointment): AppointmentAudit {
            $audit = app(AppendAppointmentAudit::class)->created($appointment, 'system', 'scheduler', 'internal');
            app(RecordProfessionalNotifications::class)->handle($business, $audit);

            return $audit;
        });

        return WhatsAppMessageDelivery::query()->where('appointment_audit_id', $audit->id)->sole();
    }

    private function cancel(Business $business, Appointment $appointment): WhatsAppMessageDelivery
    {
        $cancelled = app(CancelAppointment::class)->handle($business, $appointment->customer_id, $appointment->id, 'system', 'scheduler', 'internal');
        $this->assertInstanceOf(Appointment::class, $cancelled);

        return WhatsAppMessageDelivery::query()->where('template_name', 'professional_appointment_cancelled')->sole();
    }

    private function reactiveDelivery(Business $business): WhatsAppMessageDelivery
    {
        app(AcceptWhatsAppInboundMessage::class)->handle($business, [
            'phone_number_id' => self::PhoneNumberId, 'sender_id' => 'US.CUSTOMER',
            'message_id' => 'wamid.inbound', 'message_type' => 'image',
        ]);

        return WhatsAppMessageDelivery::query()->reactive()->sole();
    }

    private function reconcileAndRun(WhatsAppMessageDelivery $delivery): void
    {
        Queue::fake([SendWhatsAppMessage::class]);
        app(ReconcileWhatsAppDeliveries::class)();
        Queue::assertPushedOn('whatsapp-delivery', SendWhatsAppMessage::class, ['deliveryId' => $delivery->id]);
        Queue::pushed(SendWhatsAppMessage::class)->sole()->handle(app(SendWhatsAppDelivery::class));
    }

    private function runJob(WhatsAppMessageDelivery $delivery): void
    {
        (new SendWhatsAppMessage($delivery->id))->handle(app(SendWhatsAppDelivery::class));
    }

    /** @param array<string, mixed> $overrides */
    private function postStatus(WhatsAppMessageDelivery $delivery, array $overrides = []): TestResponse
    {
        return $this->withToken('callback-test-token')->postJson('/api/integrations/whatsapp/status', array_replace([
            'phone_number_id' => self::PhoneNumberId,
            'attempt_id' => $delivery->attempt_id,
            'provider_message_id' => 'wamid.example',
            'status' => 'delivered',
        ], $overrides));
    }
}
