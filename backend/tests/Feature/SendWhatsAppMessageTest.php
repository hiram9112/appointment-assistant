<?php

namespace Tests\Feature;

use App\Application\Conversation\AiTurnCoordinator;
use App\Application\Conversation\ConversationAgent;
use App\Application\WhatsApp\AcceptWhatsAppInboundMessage;
use App\Application\WhatsApp\SendWhatsAppDelivery;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\Service;
use App\Models\WhatsAppMessageDelivery;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\CustomerReminder;
use Tests\TestCase;

class SendWhatsAppMessageTest extends TestCase
{
    use DatabaseMigrations;

    private const Webhook = 'https://n8n.example.test/webhook/appointment-assistant/whatsapp/send';

    private const PhoneNumberId = '00123456789012345';

    private const SenderId = 'US.TEST-SENDER';

    private const SenderPhone = '0012025550100';

    protected function setUp(): void
    {
        parent::setUp();

        config(['whatsapp.outbound_url' => self::Webhook, 'whatsapp.outbound_token' => 'outbound-test-token']);
        Http::preventStrayRequests();
    }

    public function test_sends_the_committed_response_with_its_exact_routing_and_attempt_identity(): void
    {
        $business = Business::factory()->create();
        $appointment = Appointment::factory()->for(Service::factory()->for($business))->create()->refresh();
        $appointmentBeforeSend = $appointment->getRawOriginal();
        $content = "  Sí, hay horarios disponibles.\r\n ";
        $this->acceptInbound($business, 'text', senderPhone: self::SenderPhone);
        $turns = app(AiTurnCoordinator::class);
        $turns->complete($business, $turns->claimNext($business, 'whatsapp', self::SenderId), $content);
        $delivery = WhatsAppMessageDelivery::sole();
        ConversationAgent::fake()->preventStrayPrompts();
        Http::fake([self::Webhook => function (Request $request) use ($delivery, $content): PromiseInterface {
            $this->assertSame(0, DB::transactionLevel());
            $claimed = $delivery->fresh();
            $this->assertSame(WhatsAppDeliveryState::Sending, $claimed->state);
            $this->assertSame(1, $claimed->attempt_count);
            $this->assertTrue(Str::isUuid($claimed->attempt_id));
            $this->assertTrue($claimed->claimed_until->isFuture());
            $this->assertSame('POST', $request->method());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer outbound-test-token'));
            $this->assertTrue($request->hasHeader('Content-Type', 'application/json'));
            $this->assertSame([
                'delivery_id' => (string) $delivery->id,
                'attempt_id' => $claimed->attempt_id,
                'phone_number_id' => self::PhoneNumberId,
                'recipient_id' => self::SenderId,
                'message_type' => 'text',
                'content' => $content,
                'recipient_phone' => self::SenderPhone,
            ], $request->data());

            return Http::response(['status' => 'accepted', 'provider_message_id' => 'wamid.ACCEPTED']);
        }]);

        $this->runJob($delivery->id);
        $this->runJob($delivery->id);

        Http::assertSentCount(1);
        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $delivery->id, 'state' => 'accepted', 'attempt_count' => 1, 'claimed_until' => null,
            'provider_message_id' => 'wamid.ACCEPTED', 'provider_error_code' => null,
        ]);
        $this->assertNotNull($delivery->refresh()->accepted_at);
        ConversationAgent::assertNeverPrompted();
        $this->assertSame($appointmentBeforeSend, $appointment->refresh()->getRawOriginal());
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('appointment_audits', 0);
    }

    public function test_unsupported_replies_use_only_the_phone_on_their_own_event(): void
    {
        $business = Business::factory()->create();
        $this->acceptInbound($business, 'image', senderPhone: self::SenderPhone);
        $this->acceptInbound($business, 'image', messageId: 'wamid.without-phone');
        $deliveries = WhatsAppMessageDelivery::query()->orderBy('id')->get();
        Http::fake([self::Webhook => Http::sequence()
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.first-reply'])
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.second-reply'])]);

        foreach ($deliveries as $delivery) {
            $this->runJob($delivery->id);
        }

        Http::assertSentCount(2);
        [$first, $second] = Http::recorded()->map(fn (array $exchange): array => $exchange[0]->data())->all();
        $this->assertSame((string) $deliveries[0]->id, $first['delivery_id']);
        $this->assertSame(self::SenderId, $first['recipient_id']);
        $this->assertSame(self::SenderPhone, $first['recipient_phone']);
        $this->assertSame((string) $deliveries[1]->id, $second['delivery_id']);
        $this->assertSame(self::SenderId, $second['recipient_id']);
        $this->assertArrayNotHasKey('recipient_phone', $second);
    }

    #[TestWith([['status' => 'accepted', 'provider_message_id' => 'wamid.reminder'], 200, WhatsAppDeliveryState::Accepted, 'wamid.reminder'])]
    #[TestWith([['status' => 'invalid_request'], 400, WhatsAppDeliveryState::Uncertain, null])]
    public function test_submits_the_due_customer_reminder_once_with_its_template_snapshot(
        array $response, int $status, WhatsAppDeliveryState $expected, ?string $providerMessageId,
    ): void {
        $this->freezeSecond();
        config(['whatsapp.customer_reminders.enabled' => true, 'whatsapp.professional_notifications.enabled' => false]);
        $reminder = CustomerReminder::schedule(Business::factory()->create(), sender: self::PhoneNumberId);
        Http::fake([self::Webhook => Http::response($response, $status)]);

        $this->runJob($reminder->id);
        $this->runJob($reminder->id);

        Http::assertSentCount(1);
        [$request] = Http::recorded()->sole();
        $reminder->refresh();
        $this->assertTrue(Str::isUuid($reminder->attempt_id));
        $this->assertSame('POST', $request->method());
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer outbound-test-token'));
        $this->assertSame([
            'delivery_id' => (string) $reminder->id,
            'attempt_id' => $reminder->attempt_id,
            'phone_number_id' => self::PhoneNumberId,
            'message_type' => 'template',
            'recipient_phone' => '34612345678',
            'template_name' => 'customer_appointment_reminder',
            'template_language' => 'es_ES',
            'template_parameters' => $reminder->template_parameters,
        ], $request->data());
        $this->assertSame($expected, $reminder->state);
        $this->assertSame($providerMessageId, $reminder->provider_message_id);
        $this->assertNull($reminder->next_attempt_at);
        $this->assertNull($reminder->delivered_at);
    }

    #[TestWith([['status' => 'rejected', 'provider_error_code' => '131031'], 200, WhatsAppDeliveryState::Failed, '131031'])]
    #[TestWith([['status' => 'accepted', 'provider_message_id' => 'wamid.example', 'provider_error_code' => '131031'], 200, WhatsAppDeliveryState::Uncertain])]
    #[TestWith([['status' => 'rejected', 'provider_message_id' => 'wamid.example', 'provider_error_code' => '131031'], 200, WhatsAppDeliveryState::Uncertain])]
    #[TestWith([['status' => 'rejected', 'provider_error_code' => 'raw diagnostic with personal information'], 200, WhatsAppDeliveryState::Uncertain])]
    #[TestWith([['status' => 'uncertain'], 200, WhatsAppDeliveryState::Uncertain])]
    #[TestWith([['status' => 'accepted'], 200, WhatsAppDeliveryState::Uncertain])]
    #[TestWith([['status' => 'accepted', 'provider_message_id' => 123], 200, WhatsAppDeliveryState::Uncertain])]
    #[TestWith([['status' => 'accepted', 'provider_message_id' => '   '], 200, WhatsAppDeliveryState::Uncertain])]
    #[TestWith([['status' => 'accepted', 'provider_message_id' => "wamid.\u{0000}"], 200, WhatsAppDeliveryState::Uncertain])]
    #[TestWith(['{malformed', 200, WhatsAppDeliveryState::Uncertain])]
    #[TestWith(['Bad Gateway', 502, WhatsAppDeliveryState::Uncertain])]
    #[TestWith([['status' => 'accepted', 'provider_message_id' => 'wamid.example'], 502, WhatsAppDeliveryState::Uncertain])]
    public function test_only_records_confirmed_acceptance_or_rejection(
        array|string $body, int $status, WhatsAppDeliveryState $expected, ?string $errorCode = null,
    ): void {
        $delivery = $this->createUnsupportedReply();
        Http::fake([self::Webhook => Http::response($body, $status)]);

        $this->runJob($delivery->id);
        $this->runJob($delivery->id);

        Http::assertSentCount(1);
        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $delivery->id, 'state' => $expected->value, 'attempt_count' => 1, 'claimed_until' => null,
            'provider_message_id' => null, 'provider_error_code' => $errorCode, 'accepted_at' => null,
        ]);
    }

    public function test_timeout_is_uncertain_without_an_http_retry_or_a_repeat_send(): void
    {
        $delivery = $this->createUnsupportedReply();
        $requestCount = 0;
        Http::fake([self::Webhook => function (Request $request) use (&$requestCount): PromiseInterface {
            $requestCount++;

            return Http::failedConnection('cURL error 28: Operation timed out')($request);
        }]);

        $this->runJob($delivery->id);
        $this->runJob($delivery->id);

        $this->assertSame(1, $requestCount);
        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $delivery->id, 'state' => 'uncertain', 'attempt_count' => 1, 'claimed_until' => null,
            'provider_message_id' => null, 'provider_error_code' => null,
        ]);
    }

    public function test_does_not_follow_redirects_from_the_send_webhook(): void
    {
        $delivery = $this->createUnsupportedReply();
        Http::fake([
            self::Webhook => Http::response('', 307, ['Location' => self::Webhook.'/redirected']),
        ]);

        $this->runJob($delivery->id);

        Http::assertSentCount(1);
        $this->assertSame(WhatsAppDeliveryState::Uncertain, $delivery->refresh()->state);
    }

    public function test_a_result_from_an_old_attempt_cannot_complete_the_current_attempt(): void
    {
        $delivery = $this->createUnsupportedReply();
        $currentAttempt = (string) Str::uuid();
        Http::fake([self::Webhook => function () use ($delivery, $currentAttempt): PromiseInterface {
            WhatsAppMessageDelivery::whereKey($delivery->id)->update(['attempt_id' => $currentAttempt, 'attempt_count' => 2]);

            return Http::response(['status' => 'accepted', 'provider_message_id' => 'wamid.STALE']);
        }]);

        $this->runJob($delivery->id);

        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $delivery->id, 'state' => 'sending', 'attempt_count' => 2,
            'attempt_id' => $currentAttempt, 'provider_message_id' => null, 'accepted_at' => null,
        ]);
    }

    public function test_a_result_cannot_overwrite_a_delivery_that_left_the_sending_state(): void
    {
        $delivery = $this->createUnsupportedReply();
        Http::fake([self::Webhook => function () use ($delivery): PromiseInterface {
            WhatsAppMessageDelivery::whereKey($delivery->id)->update([
                'state' => WhatsAppDeliveryState::Delivered, 'provider_message_id' => 'wamid.CURRENT', 'claimed_until' => null,
            ]);

            return Http::response(['status' => 'rejected', 'provider_error_code' => '131031']);
        }]);

        $this->runJob($delivery->id);

        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $delivery->id, 'state' => 'delivered', 'attempt_count' => 1,
            'provider_message_id' => 'wamid.CURRENT', 'provider_error_code' => null,
        ]);
    }

    public function test_an_expired_claim_neither_applies_its_result_nor_authorizes_another_send(): void
    {
        $this->freezeTime();
        $delivery = $this->createUnsupportedReply();
        Http::fake([self::Webhook => function () use ($delivery): PromiseInterface {
            $this->travelTo($delivery->fresh()->claimed_until);

            return Http::response(['status' => 'accepted', 'provider_message_id' => 'wamid.EXPIRED']);
        }]);

        $this->runJob($delivery->id);
        $this->runJob($delivery->id);

        Http::assertSentCount(1);
        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $delivery->id, 'state' => 'sending', 'attempt_count' => 1, 'provider_message_id' => null,
        ]);
    }

    public function test_a_claim_that_expires_before_the_http_request_does_not_send(): void
    {
        $this->freezeTime();
        $delivery = $this->createUnsupportedReply();
        WhatsAppMessageDelivery::updating(function (WhatsAppMessageDelivery $delivery): void {
            if ($delivery->state === WhatsAppDeliveryState::Sending) {
                DB::afterCommit(fn () => $this->travelTo($delivery->claimed_until));
            }
        });
        Http::fake([self::Webhook => Http::response(['status' => 'accepted', 'provider_message_id' => 'wamid.EXPIRED'])]);

        $this->runJob($delivery->id);

        Http::assertNothingSent();
        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $delivery->id, 'state' => 'sending', 'attempt_count' => 1, 'provider_message_id' => null,
        ]);
    }

    #[TestWith(['whatsapp.outbound_url', 'http://n8n.example.test/webhook/send'])]
    #[TestWith(['whatsapp.outbound_token', null])]
    public function test_incomplete_or_insecure_transport_configuration_leaves_the_delivery_pending(string $key, ?string $value): void
    {
        $delivery = $this->createUnsupportedReply();
        config([$key => $value]);
        Http::fake([self::Webhook => Http::response()]);

        $this->runJob($delivery->id);

        Http::assertNothingSent();
        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $delivery->id, 'state' => 'pending', 'attempt_count' => 0, 'attempt_id' => null,
        ]);
    }

    public function test_dispatches_only_committed_replies_on_the_delivery_queue(): void
    {
        Queue::fake([SendWhatsAppMessage::class]);
        $business = Business::factory()->create();

        DB::beginTransaction();
        try {
            $this->acceptInbound($business, 'image');
            Queue::assertNotPushed(SendWhatsAppMessage::class);
        } finally {
            DB::rollBack();
        }
        Queue::assertNotPushed(SendWhatsAppMessage::class);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);

        DB::transaction(function () use ($business): void {
            $this->acceptInbound($business, 'image');
            Queue::assertNotPushed(SendWhatsAppMessage::class);
        });
        $this->acceptInbound($business, 'image');

        $delivery = WhatsAppMessageDelivery::sole();
        Queue::assertPushedOnce(SendWhatsAppMessage::class);
        Queue::assertPushedOn('whatsapp-delivery', SendWhatsAppMessage::class, ['deliveryId' => $delivery->id]);
    }

    private function createUnsupportedReply(): WhatsAppMessageDelivery
    {
        $this->acceptInbound(Business::factory()->create(), 'image');

        return WhatsAppMessageDelivery::sole();
    }

    private function acceptInbound(Business $business, string $messageType, string $messageId = 'wamid.inbound', ?string $senderPhone = null): void
    {
        app(AcceptWhatsAppInboundMessage::class)->handle($business, [
            'phone_number_id' => self::PhoneNumberId,
            'sender_id' => self::SenderId,
            'message_id' => $messageId,
            'message_type' => $messageType,
            'content' => 'Hola',
            ...($senderPhone === null ? [] : ['sender_phone' => $senderPhone]),
        ]);
    }

    private function runJob(int $deliveryId): void
    {
        (new SendWhatsAppMessage($deliveryId))->handle(app(SendWhatsAppDelivery::class));
    }
}
