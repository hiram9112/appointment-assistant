<?php

namespace Tests\Feature;

use App\Application\Appointment\RecordProfessionalNotifications;
use App\Application\Conversation\AiTurnClaim;
use App\Application\Conversation\AiTurnCoordinator;
use App\Application\Conversation\AiTurnOutcome;
use App\Application\Conversation\AiTurnState;
use App\Application\Conversation\AppointmentProposalOperation;
use App\Application\Conversation\AppointmentProposalState;
use App\Application\Conversation\ConfirmAppointmentProposal;
use App\Application\Conversation\PrepareAppointmentProposal;
use App\Application\Conversation\ReconcileConversationTurns;
use App\Application\WhatsApp\ReconcileWhatsAppDeliveries;
use App\Application\WhatsApp\SendWhatsAppDelivery;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Application\WhatsApp\WhatsAppTransport;
use App\Jobs\ProcessConversationTurn;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiTurn;
use App\Models\Appointment;
use App\Models\AppointmentProposal;
use App\Models\Business;
use App\Models\ChannelIdentity;
use App\Models\ConversationMessage;
use App\Models\Professional;
use App\Models\Service;
use App\Models\WhatsAppMessageDelivery;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Fixtures\CustomerReminder;
use Tests\Fixtures\FakeWhatsAppTransport;
use Tests\TestCase;

class WhatsAppConversationSafetyTest extends TestCase
{
    use DatabaseMigrations;

    private const Webhook = 'https://n8n.example.test/whatsapp/send';

    private Business $business;

    private AiTurnCoordinator $turns;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2030-01-01 12:00:00 UTC');
        $this->business = Business::factory()->create();
        $this->turns = app(AiTurnCoordinator::class);
        config([
            'whatsapp.inbound_token' => 'test-inbound-token',
            'whatsapp.outbound_url' => self::Webhook,
            'whatsapp.outbound_token' => 'test-outbound-token',
            'whatsapp.business_phone_number_map' => ['100' => $this->business->id, '200' => $this->business->id],
        ]);
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_acceptance_releases_interleaved_replies_and_turns_in_inbound_order(): void
    {
        $this->acceptOutboundSends();
        $this->inbound('first');
        $this->inbound('image', type: 'image');
        $image = $this->delivery('image');
        $last = $this->inbound('last');

        $this->send($image);
        Http::assertNothingSent();
        $this->reply();
        $first = $this->delivery('first');
        $this->assertGreaterThan($image->id, $first->id);
        $this->assertSame(AiTurnOutcome::NotDue, $this->claim());
        $this->assertSame(0, $last->refresh()->attempt_count);

        Queue::fake();
        $this->send($first);
        $this->assertNull($first->refresh()->delivered_at);
        Queue::assertPushed(SendWhatsAppMessage::class, fn ($job) => $job->deliveryId === $image->id);
        Queue::assertNotPushed(ProcessConversationTurn::class);

        Queue::fake();
        app(ReconcileWhatsAppDeliveries::class)();
        Queue::assertPushedOnce(SendWhatsAppMessage::class);
        Queue::assertPushed(SendWhatsAppMessage::class, fn ($job) => $job->deliveryId === $image->id);

        Queue::fake();
        $this->send($image);
        $this->assertSame(WhatsAppDeliveryState::Accepted, $image->refresh()->state);
        Queue::assertPushed(ProcessConversationTurn::class, fn ($job) => $job->conversationId === $last->inboundMessage->conversation_id);
        Queue::fake();
        app(ReconcileConversationTurns::class)();
        Queue::assertPushedOnce(ProcessConversationTurn::class);
        $this->assertSame($last->id, $this->claim()->turnId);
        Http::assertSentCount(2);
    }

    #[TestWith(['rejected', '130429', WhatsAppDeliveryState::Failed])]
    #[TestWith(['uncertain', null, WhatsAppDeliveryState::Uncertain])]
    public function test_inflight_retryable_and_uncertain_predecessors_block_attempts_and_reconciliation(
        string $status, ?string $code, WhatsAppDeliveryState $state,
    ): void {
        $this->inbound('first', type: 'image');
        $first = $this->delivery('first');
        $text = $this->inbound('text');
        $this->inbound('last', type: 'audio');
        $last = $this->delivery('last');
        $other = $this->inbound('independent', sender: 'US.OTHER');
        $this->assertSame($other->id, $this->claim('US.OTHER')->turnId);

        Http::fake([self::Webhook => function () use ($first, $last, $status, $code): PromiseInterface {
            $this->assertSame(WhatsAppDeliveryState::Sending, $first->refresh()->state);
            $this->assertSame(AiTurnOutcome::NotDue, $this->claim());
            $this->send($last);
            $this->assertSame(0, $last->refresh()->attempt_count);

            return Http::response(array_filter(['status' => $status, 'provider_error_code' => $code]));
        }]);
        $this->send($first);
        $this->assertSame($state, $first->refresh()->state);
        $this->assertSame(AiTurnOutcome::NotDue, $this->claim());
        $this->send($last);
        Queue::fake();
        app(ReconcileConversationTurns::class)();
        app(ReconcileWhatsAppDeliveries::class)();
        Queue::assertNothingPushed();
        $this->assertSame(0, $text->refresh()->attempt_count);
        $this->assertSame(0, $last->refresh()->attempt_count);
        Http::assertSentCount(1);
    }

    #[TestWith(['accepted_only'])]
    #[TestWith(['delayed'])]
    #[TestWith(['unrelated'])]
    public function test_inadequate_confirmation_evidence_requires_a_fresh_delivered_proposal(string $evidence): void
    {
        $this->acceptOutboundSends();
        if ($evidence === 'unrelated') {
            $this->inbound('information');
            $this->reply();
            $information = $this->delivery('information');
            $this->send($information);
            $this->postDeliveryStatus($information, 'read');
        }
        [$proposal, $appointment] = $this->requestCancellation();
        $request = $this->delivery('prepare');
        $this->send($request);
        $early = $this->inbound('early');
        if ($evidence === 'delayed') {
            $this->postDeliveryStatus($request, 'delivered');
            $this->assertGreaterThan($early->inbound_message_id, $request->refresh()->delivery_evidence_order);
        }

        $confirm = app(ConfirmAppointmentProposal::class);
        $claim = $this->claim();
        $result = $confirm->handle($this->business, $claim, true);
        $this->assertSame('confirmation_required', $result['status']);
        $fresh = AppointmentProposal::findOrFail($result['fresh_proposal']['proposal_id']);
        $this->assertSame(AppointmentProposalState::Prepared, $fresh->state);
        $this->assertSame(AppointmentProposalState::Rejected, $proposal->refresh()->state);
        $this->assertSame('confirmed', $appointment->refresh()->status);
        $this->assertDatabaseCount('appointment_audits', 0);

        $this->turns->complete($this->business, $claim, '¿Confirmas la cancelación?');
        $freshDelivery = $this->delivery('early');
        $this->send($freshDelivery);
        $this->postDeliveryStatus($freshDelivery, 'read');
        $proof = $freshDelivery->refresh()->delivery_evidence_order;
        $this->postDeliveryStatus($freshDelivery, 'delivered');
        $this->assertSame($proof, $freshDelivery->refresh()->delivery_evidence_order);
        $later = $this->inbound('later');
        $this->assertLessThan($later->inbound_message_id, $proof);
        $this->assertSame('cancelled', $confirm->handle($this->business, $this->claim(), true)['outcome']);
        $this->assertSame($later->id, $fresh->refresh()->confirming_turn_id);
        $this->assertDatabaseCount('appointment_audits', 1);
    }

    #[TestWith(['information'])]
    #[TestWith(['prepare'])]
    public function test_terminal_failure_fences_claims_pending_proposals_and_unsent_deliveries(string $failedReply): void
    {
        $this->acceptOutboundSends();
        $this->inbound('information');
        $this->reply();
        $information = $this->delivery('information');
        $this->send($information);
        [$proposal, $appointment] = $this->requestCancellation();
        $request = $this->delivery('prepare');
        $this->send($request);
        if ($failedReply === 'information') {
            $this->postDeliveryStatus($request, 'delivered');
        }
        $confirming = $this->inbound('confirmation');
        $claim = $this->claim();
        $this->inbound('dependent', type: 'image');
        $dependent = $this->delivery('dependent');

        $failed = $this->delivery($failedReply);
        $this->postDeliveryStatus($failed, 'failed', '131026');

        $conversation = $confirming->inboundMessage->conversation;
        $this->assertNotNull($conversation->interrupted_at);
        $this->assertNotNull($failed->refresh()->terminal_handled_at);
        $this->assertSame(AiTurnState::ClosedWithoutResponse, $confirming->refresh()->state);
        $this->assertSame(AiTurnOutcome::StaleAttempt, $this->turns->complete($this->business, $claim, 'Stale reply'));
        $this->assertSame('not_authorized', app(ConfirmAppointmentProposal::class)->handle($this->business, $claim, true)['status']);
        $this->assertSame(AppointmentProposalState::Rejected, $proposal->refresh()->state);
        $this->assertSame('confirmed', $appointment->refresh()->status);
        $this->assertDatabaseCount('appointment_audits', 0);
        $this->send($dependent);
        $this->assertSame('conversation_interrupted', $dependent->refresh()->terminal_reason);
        $this->assertSame(0, $dependent->attempt_count);
        Http::assertSentCount(2);

        $new = $this->inbound('fresh');
        $this->assertNotSame($conversation->id, $new->inboundMessage->conversation_id);
        $this->postDeliveryStatus($failed, 'delivered');
        $this->assertSame(WhatsAppDeliveryState::Delivered, $failed->refresh()->state);
        $this->assertNotNull($failed->terminal_at);
        $this->assertSame($new->id, $this->claim()->turnId);
    }

    public function test_late_failure_of_a_standalone_reply_interrupts_the_text_already_waiting_at_acceptance(): void
    {
        $this->acceptOutboundSends();
        $this->inbound('image', type: 'image');
        $image = $this->delivery('image');
        $next = $this->inbound('first-text');
        $this->assertNull($image->inboundEvent->conversation_id);
        $this->send($image);
        $this->assertSame($next->inboundMessage->conversation_id, $image->refresh()->inboundEvent->conversation_id);
        $this->assertSame($next->id, $this->claim()->turnId);
        $this->postDeliveryStatus($image, 'failed', '131026');

        $this->assertSame(AiTurnState::ClosedWithoutResponse, $next->refresh()->state);
        $this->assertNotNull($next->inboundMessage->conversation->interrupted_at);
    }

    public function test_reconciliation_finishes_a_durable_interruption_and_never_resends_uncertain_work(): void
    {
        $this->inbound('unsupported', type: 'audio');
        $failed = $this->delivery('unsupported');
        $later = $this->inbound('blocked');
        $this->inbound('also-blocked', type: 'image');
        Http::fake([self::Webhook => Http::failedConnection()]);
        $this->send($failed);
        $this->travelTo($failed->refresh()->uncertain_until);
        $rejectInterruption = true;
        WhatsAppMessageDelivery::updating(function (WhatsAppMessageDelivery $delivery) use (&$rejectInterruption): void {
            if ($rejectInterruption && $delivery->isDirty('terminal_handled_at')) {
                throw new RuntimeException('Simulated interruption persistence failure.');
            }
        });

        app(ReconcileWhatsAppDeliveries::class)();
        $this->assertNotNull($failed->refresh()->terminal_at);
        $this->assertNull($failed->terminal_handled_at);
        $this->assertNull($later->inboundMessage->conversation->interrupted_at);
        $this->assertSame(AiTurnOutcome::NotDue, $this->claim());
        Queue::fake();
        app(ReconcileConversationTurns::class)();
        Queue::assertNothingPushed();

        $rejectInterruption = false;
        app(ReconcileWhatsAppDeliveries::class)();
        $this->assertNotNull($failed->refresh()->terminal_handled_at);
        $this->assertSame(WhatsAppDeliveryState::Uncertain, $failed->state);
        $this->assertSame(AiTurnState::ClosedWithoutResponse, $later->refresh()->state);
        $this->assertSame('conversation_interrupted', $this->delivery('also-blocked')->terminal_reason);
        $this->send($failed);
        Http::assertSentCount(1);
    }

    public function test_a_late_failure_stays_with_its_original_conversation_after_inactivity(): void
    {
        $this->acceptOutboundSends();
        $old = $this->inbound('original');
        $this->reply();
        $delivery = $this->delivery('original');
        $this->send($delivery);
        $this->travel((int) config('conversation.inactivity_seconds'))->seconds();
        $new = $this->inbound('replacement');
        $claim = $this->claim();
        $this->postDeliveryStatus($delivery, 'failed', '131026');

        $this->assertNotNull($old->inboundMessage->conversation->interrupted_at);
        $this->assertNull($new->inboundMessage->conversation->interrupted_at);
        $this->assertSame($new->id, $claim->turnId);
        $this->assertInstanceOf(ConversationMessage::class, $this->turns->complete($this->business, $claim, 'New reply'));
    }

    public function test_channel_suspension_survives_new_workers_and_requires_explicit_resume(): void
    {
        $this->inbound('fails', type: 'image');
        $failed = $this->delivery('fails');
        $this->inbound('other-delivery', sender: 'US.OTHER', type: 'audio');
        $waiting = $this->delivery('other-delivery');
        $text = $this->inbound('other-text', sender: 'US.THIRD');
        $independent = $this->inbound('independent', sender: 'US.INDEPENDENT', phone: '200');
        Http::fake([self::Webhook => Http::sequence()
            ->push(['status' => 'rejected', 'provider_error_code' => '131031'])
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.after-resume'])]);
        $this->send($failed);
        $this->assertDatabaseHas('whatsapp_channel_suspensions', ['phone_number_id' => '100', 'delivery_id' => $failed->id]);
        $this->send($waiting);
        $this->assertSame(AiTurnOutcome::NotDue, app(AiTurnCoordinator::class)->claimNext($this->business, 'whatsapp', 'US.THIRD'));
        $this->assertSame($independent->id, $this->claim('US.INDEPENDENT')->turnId);
        $this->assertSame(0, $waiting->refresh()->attempt_count);
        $this->assertSame(0, $text->refresh()->attempt_count);
        Http::assertSentCount(1);

        $this->artisan('whatsapp:resume', ['phone_number_id' => '100'])->assertSuccessful();
        $this->assertDatabaseCount('whatsapp_channel_suspensions', 0);
        Queue::fake();
        app(ReconcileWhatsAppDeliveries::class)();
        app(ReconcileConversationTurns::class)();
        Queue::assertPushed(SendWhatsAppMessage::class, fn ($job) => $job->deliveryId === $waiting->id);
        Queue::assertPushed(ProcessConversationTurn::class, fn ($job) => $job->conversationId === $text->inboundMessage->conversation_id);
        $this->send($waiting);
        $this->assertSame($text->id, $this->claim('US.THIRD')->turnId);
        $this->send($failed);
        Http::assertSentCount(2);
    }

    #[TestWith([false, 'provider_rejected'])]
    #[TestWith([true, 'provider_delivery_failed'])]
    public function test_reminder_provider_failure_leaves_the_conversation_proposal_and_other_deliveries_eligible(bool $callback, string $reason): void
    {
        config(['whatsapp.customer_reminders.enabled' => true, 'whatsapp.professional_notifications.enabled' => true]);
        [$proposal, $appointment] = $this->requestCancellation();
        $reminder = CustomerReminder::schedule($this->business, $appointment, leadMinutes: (int) now()->diffInMinutes($appointment->starts_at));
        $appointment->professional->update(['notification_phone' => '+34623456789']);
        DB::transaction(fn () => app(RecordProfessionalNotifications::class)->handle($this->business, $reminder->appointmentAudit));
        $professional = WhatsAppMessageDelivery::query()->where('source', WhatsAppMessageDelivery::ProfessionalSource)->sole();
        $reply = $this->delivery('prepare');
        $transport = new FakeWhatsAppTransport(fn (WhatsAppMessageDelivery $delivery): array => $delivery->is($reminder) && ! $callback
            ? ['state' => WhatsAppDeliveryState::Failed, 'provider_error_code' => '131031']
            : ['state' => WhatsAppDeliveryState::Accepted, 'provider_message_id' => 'wamid.fake.'.$delivery->id]);
        $this->app->instance(WhatsAppTransport::class, $transport);
        $this->send($reminder);
        if ($callback) {
            $this->postDeliveryStatus($reminder, 'failed', '131031');
        }

        Queue::fake();
        app(ReconcileWhatsAppDeliveries::class)();
        Queue::assertPushed(SendWhatsAppMessage::class, fn ($job) => $job->deliveryId === $reply->id);
        Queue::assertPushed(SendWhatsAppMessage::class, fn ($job) => $job->deliveryId === $professional->id);
        Queue::assertNotPushed(SendWhatsAppMessage::class, fn ($job) => $job->deliveryId === $reminder->id);

        $this->send($reply);
        $this->send($professional);
        $this->assertSame([$reminder->id, $reply->id, $professional->id], array_column($transport->sent, 'id'));
        $this->assertSame($reason, $reminder->refresh()->terminal_reason);
        $this->assertNull($reminder->terminal_handled_at);
        $this->assertFalse($reminder->terminal_blocks_successors);
        $this->assertDatabaseCount('whatsapp_channel_suspensions', 0);
        $this->assertSame(AppointmentProposalState::Pending, $proposal->refresh()->state);
        $this->assertNull($proposal->conversation->interrupted_at);
        $this->assertSame('confirmed', $appointment->refresh()->status);
    }

    /** @return array{AppointmentProposal, Appointment} */
    private function requestCancellation(): array
    {
        $identity = ChannelIdentity::factory()->create(['external_id' => 'US.SENDER']);
        $appointment = Appointment::factory()->for($identity->customer)
            ->for(Service::factory()->for($this->business))->for(Professional::factory()->for($this->business))->create([
                'status' => 'confirmed', 'starts_at' => '2030-02-01 10:00 UTC', 'ends_at' => '2030-02-01 11:00 UTC',
            ]);
        $this->inbound('prepare');
        $claim = $this->claim();
        $result = app(PrepareAppointmentProposal::class)->handle(
            $this->business, $claim, AppointmentProposalOperation::Cancel, ['appointment_id' => $appointment->id],
        );
        $this->assertSame('prepared', $result['status']);
        $this->turns->complete($this->business, $claim, '¿Confirmas la cancelación?');

        return [AppointmentProposal::findOrFail($result['proposal_id']), $appointment];
    }

    private function inbound(string $id, string $sender = 'US.SENDER', string $type = 'text', string $phone = '100'): ?AiTurn
    {
        $this->withToken('test-inbound-token')->postJson('/api/integrations/whatsapp/inbound', [
            'phone_number_id' => $phone, 'sender_id' => $sender, 'message_id' => $id,
            'message_type' => $type, 'content' => $type === 'text' ? 'Mensaje '.$id : null,
        ])->assertAccepted();

        return $type === 'text' ? AiTurn::query()->whereRelation('inboundMessage', 'content', 'Mensaje '.$id)->sole() : null;
    }

    private function delivery(string $inboundId): WhatsAppMessageDelivery
    {
        return WhatsAppMessageDelivery::query()->whereRelation('inboundEvent', 'message_id', $inboundId)->sole();
    }

    private function claim(string $sender = 'US.SENDER'): AiTurnClaim|AiTurnOutcome
    {
        return $this->turns->claimNext($this->business, 'whatsapp', $sender);
    }

    private function reply(): void
    {
        $this->turns->complete($this->business, $this->claim(), 'Respuesta');
    }

    private function acceptOutboundSends(): void
    {
        Http::fake([self::Webhook => fn (Request $request) => Http::response([
            'status' => 'accepted', 'provider_message_id' => 'wamid.'.$request['delivery_id'],
        ])]);
    }

    private function send(WhatsAppMessageDelivery $delivery): void
    {
        (new SendWhatsAppMessage($delivery->id))->handle(app(SendWhatsAppDelivery::class));
    }

    private function postDeliveryStatus(WhatsAppMessageDelivery $delivery, string $status, ?string $code = null): void
    {
        $delivery->refresh();
        $this->withToken('test-inbound-token')->postJson('/api/integrations/whatsapp/status', [
            'phone_number_id' => $delivery->senderPhoneNumberId(),
            'attempt_id' => $delivery->attempt_id, 'provider_message_id' => $delivery->provider_message_id,
            'status' => $status, 'provider_error_code' => $code,
        ])->assertNoContent();
    }
}
