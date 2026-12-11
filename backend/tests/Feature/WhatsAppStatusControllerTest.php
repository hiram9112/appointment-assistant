<?php

namespace Tests\Feature;

use App\Application\Appointment\CancelAppointment;
use App\Application\WhatsApp\AcceptWhatsAppInboundMessage;
use App\Application\WhatsApp\ReconcileWhatsAppDeliveries;
use App\Application\WhatsApp\SendWhatsAppDelivery;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Application\WhatsApp\WhatsAppTransport;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\WhatsAppMessageDelivery;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\CustomerReminder;
use Tests\Fixtures\FakeWhatsAppTransport;
use Tests\TestCase;

class WhatsAppStatusControllerTest extends TestCase
{
    use DatabaseMigrations;

    private const StatusPath = '/api/integrations/whatsapp/status';

    private const Webhook = 'https://n8n.example.test/webhook/appointment-assistant/whatsapp/send';

    private const PhoneNumberId = '00100';

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->business = Business::factory()->create();
        config([
            'whatsapp.inbound_token' => 'callback-test-token',
            'whatsapp.outbound_url' => self::Webhook,
            'whatsapp.outbound_token' => 'outbound-test-token',
        ]);
        Queue::fake([SendWhatsAppMessage::class]);
        Http::preventStrayRequests();
    }

    #[TestWith([null, 'callback-test-token'])]
    #[TestWith(['wrong-token', 'callback-test-token'])]
    #[TestWith(['callback-test-token', null])]
    public function test_callback_credentials_fail_closed(?string $token, ?string $configuredToken): void
    {
        $delivery = $this->acceptedDelivery();
        config(['whatsapp.inbound_token' => $configuredToken]);

        $headers = $token === null ? [] : ['Authorization' => 'Bearer '.$token];
        $this->postJson(self::StatusPath, $this->event($delivery), $headers)->assertUnauthorized();

        $this->assertSame(WhatsAppDeliveryState::Accepted, $delivery->refresh()->state);
        $this->assertNull($delivery->delivered_at);
    }

    #[TestWith(['attempt_id', 'not-an-attempt-id'])]
    #[TestWith(['attempt_id', '   '])]
    #[TestWith(['status', 'queued'])]
    #[TestWith(['provider_message_id', ''])]
    #[TestWith(['phone_number_id', 100])]
    #[TestWith(['provider_error_code', '131031'])]
    #[TestWith(['provider_error_code', '   ', 'failed'])]
    public function test_validates_normalized_status_before_looking_up_the_delivery(string $field, mixed $value, string $status = 'delivered'): void
    {
        $delivery = $this->acceptedDelivery();
        $this->postStatus($delivery, array_replace(['status' => $status], [$field => $value]))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame(WhatsAppDeliveryState::Accepted, $delivery->refresh()->state);
    }

    #[TestWith(['delivered', ['status' => 'rejected', 'provider_error_code' => '130429'], WhatsAppDeliveryState::Delivered])]
    #[TestWith(['failed', ['status' => 'accepted', 'provider_message_id' => 'wamid.example'], WhatsAppDeliveryState::Failed])]
    public function test_callback_before_http_response_fences_the_worker_result(
        string $callbackStatus,
        array $httpResult,
        WhatsAppDeliveryState $expected,
    ): void {
        $delivery = $this->createDelivery('early');
        Http::fake([self::Webhook => function () use ($delivery, $callbackStatus, $httpResult): PromiseInterface {
            $event = ['status' => $callbackStatus];
            if ($callbackStatus === 'failed') {
                $event['provider_error_code'] = '130429';
            }
            $this->postStatus($delivery->fresh(), $event)->assertNoContent();

            return Http::response($httpResult);
        }]);

        $this->runJob($delivery);
        $this->travel(5)->minutes();
        $this->runJob($delivery);
        Http::assertSentCount(1);
        $this->assertSame($expected, $delivery->refresh()->state);
        $this->assertSame('wamid.example', $delivery->provider_message_id);
        $this->assertNull($delivery->claimed_until);
        $this->assertNull($delivery->next_attempt_at);
        $this->assertSame($callbackStatus === 'failed' ? 'provider_delivery_failed' : null, $delivery->terminal_reason);
    }

    public function test_failed_after_acceptance_never_retries_and_late_delivery_does_not_remove_the_terminal_disposition(): void
    {
        $delivery = $this->acceptedDelivery();
        $accepted = $delivery->accepted_at;
        $this->travel(1)->second();
        $failed = ['status' => 'failed', 'provider_error_code' => '130429'];
        $this->postStatus($delivery, $failed)->assertNoContent();
        $terminal = $delivery->refresh()->terminal_at;
        $this->assertSame(WhatsAppDeliveryState::Failed, $delivery->state);
        $this->assertTrue($terminal->equalTo(now()));

        $this->travel(120)->seconds();
        $this->postStatus($delivery, $failed)->assertNoContent();
        $this->postStatus($delivery, ['status' => 'sent'])->assertNoContent();
        $this->assertSame(WhatsAppDeliveryState::Failed, $delivery->refresh()->state);
        $this->assertNull($delivery->next_attempt_at);
        $this->runJob($delivery);
        Http::assertSentCount(1);

        $this->postStatus($delivery, ['status' => 'read'])->assertNoContent();
        $delivered = $delivery->refresh()->delivered_at;
        $this->assertTrue($delivered->equalTo(now()));
        $this->travel(1)->second();
        $this->postStatus($delivery, ['status' => 'delivered'])->assertNoContent();
        $this->postStatus($delivery, $failed)->assertNoContent();
        $this->assertSame(WhatsAppDeliveryState::Delivered, $delivery->refresh()->state);
        $this->assertTrue($delivery->delivered_at->equalTo($delivered));
        $this->assertTrue($delivery->accepted_at->equalTo($accepted));
        $this->assertTrue($delivery->terminal_at->equalTo($terminal));
        $this->assertSame('provider_delivery_failed', $delivery->terminal_reason);
        $this->assertSame('130429', $delivery->provider_error_code);
    }

    public function test_correlation_requires_the_exact_attempt_and_provider_reference_in_the_phone_number_scope(): void
    {
        $first = $this->createDelivery('first');
        $second = $this->createDelivery('second');
        $otherPhone = $this->createDelivery('other-phone', '00200');
        Http::fake([self::Webhook => Http::sequence()
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.example'])
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.second'])
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.example'])]);
        foreach ([$first, $second, $otherPhone] as $delivery) {
            $this->runJob($delivery);
            $delivery->refresh();
            $this->assertSame(WhatsAppDeliveryState::Accepted, $delivery->state);
        }

        $this->postStatus($first, ['attempt_id' => (string) Str::uuid()])->assertNotFound();
        $this->postStatus($first, ['attempt_id' => $second->attempt_id])->assertConflict();
        $this->postStatus($first, ['phone_number_id' => '00200'])->assertConflict();
        $this->postStatus($first, ['provider_message_id' => ' wamid.example'])->assertConflict();
        $this->postStatus($first, ['attempt_id' => null, 'phone_number_id' => '00300'])->assertNotFound();
        foreach ([$first, $second, $otherPhone] as $delivery) {
            $this->assertNull($delivery->refresh()->delivered_at);
        }

        $this->postStatus($first, ['attempt_id' => null])->assertNoContent();
        $this->assertSame(WhatsAppDeliveryState::Delivered, $first->refresh()->state);
        $this->assertSame(WhatsAppDeliveryState::Accepted, $otherPhone->refresh()->state);
        $this->assertSame(WhatsAppDeliveryState::Accepted, $second->refresh()->state);
    }

    public function test_unbound_attempt_cannot_adopt_another_delivery_provider_reference(): void
    {
        $accepted = $this->createDelivery('accepted');
        $uncertain = $this->createDelivery('uncorrelated');
        Http::fake([self::Webhook => Http::sequence()
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.example'])
            ->push(['status' => 'uncertain'])]);
        $this->runJob($accepted);
        $this->runJob($uncertain);

        $this->postStatus($uncertain->refresh())->assertConflict();

        $this->assertSame(WhatsAppDeliveryState::Accepted, $accepted->refresh()->state);
        $this->assertSame(WhatsAppDeliveryState::Uncertain, $uncertain->refresh()->state);
        $this->assertNull($uncertain->provider_message_id);
    }

    public function test_callback_failure_replaces_an_ambiguous_send_error_with_definitive_evidence(): void
    {
        $delivery = $this->createDelivery('provider-failure');
        Http::fake([self::Webhook => Http::response(['status' => 'rejected', 'provider_error_code' => '131016'])]);
        $this->runJob($delivery);
        $this->assertSame(WhatsAppDeliveryState::Uncertain, $delivery->refresh()->state);

        $this->postStatus($delivery, ['status' => 'failed', 'provider_error_code' => '131031'])->assertNoContent();

        $this->assertSame(WhatsAppDeliveryState::Failed, $delivery->refresh()->state);
        $this->assertSame('provider_delivery_failed', $delivery->terminal_reason);
        $this->assertSame('131031', $delivery->provider_error_code);
        $this->assertNull($delivery->uncertain_until);
    }

    public function test_callback_from_an_old_attempt_does_not_affect_a_new_attempt(): void
    {
        $delivery = $this->createDelivery('stale-attempt');
        Http::fake([self::Webhook => Http::sequence()
            ->push(['status' => 'rejected', 'provider_error_code' => '130429'])
            ->push(['status' => 'uncertain'])]);
        $this->runJob($delivery);
        $oldAttempt = $delivery->refresh()->attempt_id;
        $this->travelTo($delivery->next_attempt_at);
        $this->runJob($delivery);

        $this->postStatus($delivery, ['attempt_id' => $oldAttempt])->assertNotFound();

        $this->assertSame(WhatsAppDeliveryState::Uncertain, $delivery->refresh()->state);
        $this->assertNotSame($oldAttempt, $delivery->attempt_id);
        $this->assertNull($delivery->provider_message_id);
    }

    #[TestWith([179, false, 'sent', WhatsAppDeliveryState::Accepted, false])]
    #[TestWith([180, false, 'delivered', WhatsAppDeliveryState::Delivered, true])]
    #[TestWith([181, true, 'read', WhatsAppDeliveryState::Delivered, true])]
    public function test_uncertainty_can_be_resolved_without_erasing_an_expired_disposition(
        int $elapsed,
        bool $reconcileFirst,
        string $status,
        WhatsAppDeliveryState $expected,
        bool $terminal,
    ): void {
        $delivery = $this->createDelivery('ambiguous');
        Http::fake([self::Webhook => Http::response(['status' => 'uncertain'])]);
        $this->runJob($delivery);
        $this->travel($elapsed)->seconds();
        if ($reconcileFirst) {
            app(ReconcileWhatsAppDeliveries::class)();
        }

        $this->postStatus($delivery->refresh(), ['status' => $status])->assertNoContent();
        $this->runJob($delivery);
        Http::assertSentCount(1);

        $this->assertSame($expected, $delivery->refresh()->state);
        $this->assertNull($delivery->uncertain_until);
        $this->assertSame($terminal ? 'uncertainty_expired' : null, $delivery->terminal_reason);
        $this->assertSame($terminal, $delivery->terminal_at !== null);
    }

    public function test_correlates_reminder_statuses_to_the_outbound_attempt_and_provider_reference(): void
    {
        config(['whatsapp.customer_reminders.enabled' => true]);
        $reminder = CustomerReminder::schedule($this->business, sender: self::PhoneNumberId);
        Http::fake([self::Webhook => Http::response(['status' => 'uncertain'])]);
        $this->runJob($reminder);
        Http::assertSentCount(1);
        [$request] = Http::recorded()->sole();
        $this->assertSame(WhatsAppDeliveryState::Uncertain, $reminder->refresh()->state);

        $status = [
            'phone_number_id' => $request['phone_number_id'],
            'attempt_id' => $request['attempt_id'],
            'provider_message_id' => 'wamid.reminder',
            'status' => 'sent',
        ];
        $this->postStatus($reminder, array_replace($status, ['phone_number_id' => '00200']))->assertConflict();
        $this->assertNull($reminder->refresh()->provider_message_id);
        $this->postStatus($reminder, $status)->assertNoContent();
        $this->assertSame(WhatsAppDeliveryState::Accepted, $reminder->refresh()->state);
        $this->assertSame('wamid.reminder', $reminder->provider_message_id);

        $this->postStatus($reminder, array_replace($status, ['attempt_id' => null, 'status' => 'delivered']))->assertNoContent();
        $this->assertSame(WhatsAppDeliveryState::Delivered, $reminder->refresh()->state);
        $this->assertSame($request['attempt_id'], $reminder->attempt_id);
        $this->assertNotNull($reminder->delivered_at);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_late_reminder_evidence_survives_in_flight_cancellation_without_reopening_sends(bool $accepted): void
    {
        config(['whatsapp.customer_reminders.enabled' => true]);
        $reminder = CustomerReminder::schedule($this->business, sender: self::PhoneNumberId);
        $appointment = $reminder->appointmentAudit->appointment;
        $transport = new FakeWhatsAppTransport(function () use ($appointment, $accepted): array {
            app(CancelAppointment::class)->handle($this->business, $appointment->customer_id, $appointment->id, 'system', 'scheduler', 'internal');

            return $accepted
                ? ['state' => WhatsAppDeliveryState::Accepted, 'provider_message_id' => 'wamid.example']
                : ['state' => WhatsAppDeliveryState::Failed, 'provider_error_code' => '130429'];
        });
        $this->app->instance(WhatsAppTransport::class, $transport);
        $this->runJob($reminder);
        $this->assertSame('cancelled', $appointment->refresh()->status);
        $this->assertSame('appointment_cancelled', $reminder->refresh()->terminal_reason);
        $this->assertSame($accepted ? WhatsAppDeliveryState::Accepted : WhatsAppDeliveryState::Sending, $reminder->state);
        $this->assertNull($reminder->next_attempt_at);

        $attempt = $reminder->attempt_id;
        $terminal = $reminder->terminal_at;
        $this->postStatus($reminder, ['phone_number_id' => '00200'])->assertConflict();
        $this->postStatus($reminder)->assertNoContent();
        $this->postStatus($reminder, ['attempt_id' => null, 'status' => 'read'])->assertNoContent();
        $this->runJob($reminder);

        $this->assertCount(1, $transport->sent);
        $this->assertSame(WhatsAppDeliveryState::Delivered, $reminder->refresh()->state);
        $this->assertSame($attempt, $reminder->attempt_id);
        $this->assertSame('wamid.example', $reminder->provider_message_id);
        $this->assertTrue($reminder->terminal_at->equalTo($terminal));
        $this->assertNull($reminder->delivery_evidence_order);
        $this->assertNull($reminder->terminal_handled_at);
    }

    private function acceptedDelivery(): WhatsAppMessageDelivery
    {
        $delivery = $this->createDelivery('inbound');
        Http::fake([self::Webhook => Http::response(['status' => 'accepted', 'provider_message_id' => 'wamid.example'])]);
        $this->runJob($delivery);

        return $delivery->refresh();
    }

    private function createDelivery(string $message, string $phoneNumberId = self::PhoneNumberId): WhatsAppMessageDelivery
    {
        app(AcceptWhatsAppInboundMessage::class)->handle($this->business, [
            'phone_number_id' => $phoneNumberId,
            'sender_id' => 'US.'.$message,
            'message_id' => $message,
            'message_type' => 'image',
        ]);

        return WhatsAppMessageDelivery::query()->whereRelation('inboundEvent', 'message_id', $message)->sole();
    }

    /** @param array<string, mixed> $overrides */
    private function postStatus(WhatsAppMessageDelivery $delivery, array $overrides = []): TestResponse
    {
        return $this->withToken('callback-test-token')->postJson(self::StatusPath, array_replace($this->event($delivery), $overrides));
    }

    /** @return array{phone_number_id: string, attempt_id: ?string, provider_message_id: string, status: string} */
    private function event(WhatsAppMessageDelivery $delivery): array
    {
        return [
            'phone_number_id' => $delivery->senderPhoneNumberId(),
            'attempt_id' => $delivery->attempt_id,
            'provider_message_id' => 'wamid.example',
            'status' => 'delivered',
        ];
    }

    private function runJob(WhatsAppMessageDelivery $delivery): void
    {
        (new SendWhatsAppMessage($delivery->id))->handle(app(SendWhatsAppDelivery::class));
    }
}
