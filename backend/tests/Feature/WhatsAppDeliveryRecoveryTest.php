<?php

namespace Tests\Feature;

use App\Application\WhatsApp\AcceptWhatsAppInboundMessage;
use App\Application\WhatsApp\ReconcileWhatsAppDeliveries;
use App\Application\WhatsApp\SendWhatsAppDelivery;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\WhatsAppMessageDelivery;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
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
