<?php

namespace Tests\Feature;

use App\Application\Conversation\AiTurnClaim;
use App\Application\Conversation\AiTurnCoordinator;
use App\Application\Conversation\AiTurnFailure;
use App\Application\Conversation\AiTurnFailureReason;
use App\Application\Conversation\AiTurnOutcome;
use App\Application\Conversation\AiTurnState;
use App\Application\Conversation\AppointmentProposalOperation;
use App\Application\Conversation\AppointmentProposalState;
use App\Application\Conversation\ConfirmAppointmentProposal;
use App\Application\Conversation\ConversationAgent;
use App\Application\Conversation\ConversationTurnProcessor;
use App\Application\Conversation\PrepareAppointmentProposal;
use App\Application\WhatsApp\AcceptWhatsAppInboundMessage;
use App\Application\WhatsApp\WhatsAppDeliveryReady;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Application\WhatsApp\WhatsAppInboundOutcome;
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
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\WhatsAppText;
use Tests\TestCase;

class WhatsAppMessageDeliveryTest extends TestCase
{
    use DatabaseMigrations;

    private const PhoneNumberId = '00123456789012345';

    private const SenderId = 'US.TEST-SENDER';

    public function test_accepted_assistant_text_and_routing_are_snapshotted_once_after_commit(): void
    {
        $business = Business::factory()->create();
        $this->acceptText($business, 'wamid.answer');
        $turns = app(AiTurnCoordinator::class);
        $claim = $turns->claimNext($business, 'whatsapp', self::SenderId, leaseSeconds: 1);
        $this->travel(10)->minutes();
        $current = $turns->claimNext($business, 'whatsapp', self::SenderId);
        Queue::fake([SendWhatsAppMessage::class]);
        $dispatchedIds = [];
        Event::listen(WhatsAppDeliveryReady::class, function (WhatsAppDeliveryReady $ready) use (&$dispatchedIds): void {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame(AiTurnState::Completed, AiTurn::sole()->state);
            $dispatchedIds[] = WhatsAppMessageDelivery::findOrFail($ready->deliveryId)->id;
        });
        $content = "  Sí, hay horarios disponibles.\r\n ";

        $this->assertSame(AiTurnOutcome::StaleAttempt, $turns->complete($business, $claim, 'Obsolete text'));
        $response = DB::transaction(function () use ($turns, $business, $current, $content, &$dispatchedIds): ConversationMessage {
            $response = $turns->complete($business, $current, $content);
            $this->assertSame([], $dispatchedIds);
            Queue::assertNotPushed(SendWhatsAppMessage::class);

            return $response;
        });
        $this->assertSame(AiTurnOutcome::StaleAttempt, $turns->complete($business, $current, 'Duplicate completion'));
        $response->update(['content' => 'Later history edit']);

        $delivery = WhatsAppMessageDelivery::sole();
        $this->assertSame([$delivery->id], $dispatchedIds);
        Queue::assertPushedOnce(SendWhatsAppMessage::class);
        Queue::assertPushedOn('whatsapp-delivery', SendWhatsAppMessage::class, ['deliveryId' => $delivery->id]);
        $this->assertSame(WhatsAppDeliveryState::Pending, $delivery->state);
        $this->assertSame($response->id, $delivery->assistant_message_id);
        $this->assertSame($current->turnId, $delivery->ai_turn_id);
        $this->assertSame($content, $delivery->content);
        $this->assertSame($current->inboundMessage->id, $delivery->inbound_event_id);
        $this->assertSame($business->id, $delivery->inboundEvent->business_id);
        $this->assertSame(self::PhoneNumberId, $delivery->inboundEvent->phone_number_id);
        $this->assertSame(self::SenderId, $delivery->inboundEvent->sender_id);
        $this->assertSame('wamid.answer', $delivery->inboundEvent->message_id);
    }

    public function test_rolling_back_the_outer_transaction_discards_the_delivery_handoff(): void
    {
        $business = Business::factory()->create();
        $this->acceptText($business, 'wamid.rollback');
        $turns = app(AiTurnCoordinator::class);
        $claim = $turns->claimNext($business, 'whatsapp', self::SenderId);
        Event::fake([WhatsAppDeliveryReady::class]);

        DB::beginTransaction();
        try {
            $turns->complete($business, $claim, 'Provisional reply');
            $this->assertDatabaseCount('whatsapp_message_deliveries', 1);
        } finally {
            DB::rollBack();
        }

        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
        $this->assertSame(AiTurnState::Processing, AiTurn::sole()->state);
        Event::assertNotDispatched(WhatsAppDeliveryReady::class);
    }

    public function test_delivery_content_cannot_be_rewritten(): void
    {
        $business = Business::factory()->create();
        $this->acceptText($business, 'wamid.immutable');
        $turns = app(AiTurnCoordinator::class);
        $turns->complete($business, $turns->claimNext($business, 'whatsapp', self::SenderId), 'Original reply');
        $delivery = WhatsAppMessageDelivery::sole();

        try {
            DB::table('whatsapp_message_deliveries')->where('id', $delivery->id)->update(['content' => 'Different reply']);
            $this->fail('The delivery snapshot was rewritten.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->errorInfo[0]);
        }

        $this->assertSame('Original reply', $delivery->refresh()->content);
    }

    public function test_delivery_insert_failure_rolls_back_response_and_proposal_promotion(): void
    {
        $business = Business::factory()->create();
        [$claim, $proposal] = $this->prepareCancellation($business);
        $turns = app(AiTurnCoordinator::class);
        Event::fake([WhatsAppDeliveryReady::class]);
        $this->failDeliveryInsert(fn () => $turns->complete($business, $claim, '¿Confirmas la cancelación?'));

        $turn = AiTurn::findOrFail($claim->turnId);
        $this->assertSame(AiTurnState::Processing, $turn->state);
        $this->assertSame($claim->token, $turn->claim_token);
        $this->assertNull($turn->assistant_message_id);
        $this->assertSame(AppointmentProposalState::Prepared, $proposal->refresh()->state);
        $this->assertNull($proposal->confirmation_request_message_id);
        $this->assertDatabaseCount('conversation_messages', 1);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
        Event::assertNotDispatched(WhatsAppDeliveryReady::class);

        $response = $turns->complete($business, $claim, '¿Confirmas la cancelación?');
        $this->assertSame($response->id, WhatsAppMessageDelivery::sole()->assistant_message_id);
        $this->assertSame($response->id, $proposal->refresh()->confirmation_request_message_id);
        $this->assertSame(AppointmentProposalState::Pending, $proposal->state);
    }

    #[TestWith([null, null])]
    #[TestWith(['business_id', null])]
    #[TestWith(['sender_id', 'different-recipient'])]
    #[TestWith(['message_id', 'wamid.different'])]
    #[TestWith(['idempotency_key', 'unrelated'])]
    #[TestWith(['phone_number_id', '   '])]
    public function test_invalid_inbound_routing_rolls_back_response_turn_and_proposal_promotion(?string $column, ?string $value): void
    {
        $business = Business::factory()->create();
        [$claim, $proposal] = $this->prepareCancellation($business);
        $event = DB::table('whatsapp_inbound_events')->where('id', $claim->inboundMessage->id);
        if ($column === null) {
            $event->delete();
        } else {
            $event->update([$column => $value ?? Business::factory()->create()->id]);
        }
        Event::fake([WhatsAppDeliveryReady::class]);

        try {
            app(AiTurnCoordinator::class)->complete($business, $claim, '¿Confirmas la cancelación?');
            $this->fail('The response was accepted without valid WhatsApp routing.');
        } catch (LogicException $exception) {
            $this->assertSame('The WhatsApp inbound routing is missing or inconsistent.', $exception->getMessage());
        }

        $turn = AiTurn::findOrFail($claim->turnId);
        $this->assertSame(AiTurnState::Processing, $turn->state);
        $this->assertSame($claim->token, $turn->claim_token);
        $this->assertNull($turn->completed_at);
        $this->assertNull($turn->assistant_message_id);
        $this->assertSame(AppointmentProposalState::Prepared, $proposal->refresh()->state);
        $this->assertNull($proposal->confirmation_request_message_id);
        $this->assertDatabaseCount('conversation_messages', 1);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
        Event::assertNotDispatched(WhatsAppDeliveryReady::class);
    }

    public function test_emergency_response_with_missing_routing_retries_after_inbound_replay(): void
    {
        $business = Business::factory()->create();
        [$claim, $proposal] = $this->prepareCancellation($business);
        $turns = app(AiTurnCoordinator::class);
        $turns->fail($business, $claim, AiTurnFailure::NonRecoverable);
        DB::table('whatsapp_inbound_events')->where('id', $claim->inboundMessage->id)->delete();
        ConversationAgent::fake()->preventStrayPrompts();
        Event::fake([WhatsAppDeliveryReady::class]);

        try {
            app(ConversationTurnProcessor::class)->processNext($business, 'whatsapp', self::SenderId);
            $this->fail('The emergency response was accepted without WhatsApp routing.');
        } catch (LogicException $exception) {
            $this->assertSame('The WhatsApp inbound routing is missing or inconsistent.', $exception->getMessage());
        }

        $turn = AiTurn::findOrFail($claim->turnId);
        $this->assertSame(AiTurnState::FailureResolutionPending, $turn->state);
        $this->assertSame(AiTurnFailureReason::FinalizationFailed->value, $turn->diagnostics['finalization']['last_failure']['reason']);
        $this->assertNull($turn->completed_at);
        $this->assertNull($turn->assistant_message_id);
        $this->assertFalse($turn->fallback_used);
        $this->assertSame(AppointmentProposalState::Prepared, $proposal->refresh()->state);
        $this->assertDatabaseCount('conversation_messages', 1);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
        Event::assertNotDispatched(WhatsAppDeliveryReady::class);

        $this->acceptText($business, 'wamid.prepare', 'Cancela mi cita', WhatsAppInboundOutcome::Duplicate);
        $this->travelTo($turn->next_attempt_at);
        $response = app(ConversationTurnProcessor::class)->processNext($business, 'whatsapp', self::SenderId);

        $this->assertSame($response->id, WhatsAppMessageDelivery::sole()->assistant_message_id);
        $this->assertSame(AiTurnState::Completed, $turn->refresh()->state);
        $this->assertTrue($turn->fallback_used);
        $this->assertSame(AppointmentProposalState::Rejected, $proposal->refresh()->state);
        Event::assertDispatchedOnce(WhatsAppDeliveryReady::class);
        ConversationAgent::assertNeverPrompted();
    }

    public function test_emergency_delivery_recovers_the_committed_appointment_result_after_an_insert_failure(): void
    {
        $business = Business::factory()->create();
        [$proposalClaim, $proposal, $appointment] = $this->prepareCancellation($business);
        $turns = app(AiTurnCoordinator::class);
        WhatsAppText::deliverReply($turns->complete($business, $proposalClaim, '¿Confirmas la cancelación?'));
        $this->acceptText($business, 'wamid.confirm', 'Sí', senderPhone: '12025550103');
        config(['conversation.processing.max_attempts' => 1]);
        $confirmations = app(ConfirmAppointmentProposal::class);

        $this->failDeliveryInsert(fn () => $turns->processNext($business, 'whatsapp', self::SenderId,
            function (AiTurnClaim $claim) use ($confirmations, $business): string {
                $this->assertSame('cancelled', $confirmations->handle($business, $claim, true)['outcome']);

                return 'Tu cita ha sido cancelada.';
            }));

        $confirming = AiTurn::query()->whereKey($proposal->refresh()->confirming_turn_id)->firstOrFail();
        $committedResult = $proposal->result;
        $this->assertSame(AiTurnState::FailureResolutionPending, $confirming->state);
        $this->assertNull($confirming->assistant_message_id);
        $this->assertSame('cancelled', $appointment->refresh()->status);
        $this->assertSame('cancelled', $committedResult['outcome']);
        $this->assertDatabaseCount('appointment_audits', 1);
        $this->assertSame(1, WhatsAppMessageDelivery::query()->reactive()->count());
        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'source' => 'professional', 'appointment_audit_id' => $appointment->audits()->sole()->id,
            'terminal_reason' => 'missing_recipient', 'attempt_count' => 0,
        ]);

        ConversationAgent::fake()->preventStrayPrompts();
        Event::fake([WhatsAppDeliveryReady::class]);
        $response = app(ConversationTurnProcessor::class)->processNext($business, 'whatsapp', self::SenderId);

        $delivery = WhatsAppMessageDelivery::query()->where('ai_turn_id', $confirming->id)->sole();
        $this->assertStringStartsWith('Tu cita ha sido cancelada.', $response->content);
        $this->assertSame($response->content, $delivery->content);
        $this->assertSame($response->id, $delivery->assistant_message_id);
        $this->assertSame('wamid.confirm', $delivery->inboundEvent->message_id);
        $this->assertSame('12025550103', $delivery->inboundEvent->sender_phone);
        $this->assertSame(AiTurnState::Completed, $confirming->refresh()->state);
        $this->assertTrue($confirming->fallback_used);
        $this->assertSame($committedResult, $proposal->refresh()->result);
        $this->assertDatabaseCount('appointment_audits', 1);
        Event::assertDispatchedOnce(WhatsAppDeliveryReady::class);
        ConversationAgent::assertNeverPrompted();
    }

    #[TestWith(['23505', 'inbound_event_id', false])]
    #[TestWith(['23505', 'ai_turn_id', false])]
    #[TestWith(['23505', 'assistant_message_id', false])]
    #[TestWith(['23503', 'inbound_event_id', true])]
    #[TestWith(['23503', 'ai_turn_id', true])]
    #[TestWith(['23503', 'assistant_message_id', true])]
    public function test_delivery_constraints_reject_duplicate_or_missing_correlation(string $sqlState, string $column, bool $missing): void
    {
        $business = Business::factory()->create();
        $this->acceptText($business, 'wamid.ledger');
        $turns = app(AiTurnCoordinator::class);
        WhatsAppText::deliverReply($turns->complete($business, $turns->claimNext($business, 'whatsapp', self::SenderId), 'Reply'));
        $delivery = WhatsAppMessageDelivery::sole();
        $this->acceptText($business, 'wamid.second');
        $turns->complete($business, $turns->claimNext($business, 'whatsapp', self::SenderId), 'Second reply');
        $second = WhatsAppMessageDelivery::query()->whereKeyNot($delivery->id)->sole();

        try {
            $second->{$column} = $missing ? PHP_INT_MAX : $delivery->{$column};
            $second->save();
            $this->fail('Invalid delivery correlation was persisted.');
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, $exception->errorInfo[0]);
        }
    }

    public function test_web_turns_complete_without_creating_a_whatsapp_delivery(): void
    {
        $business = Business::factory()->create();
        $turns = app(AiTurnCoordinator::class);
        $turn = $turns->inbound($business, 'web', self::SenderId, 'wamid.test', 'Hello');
        Event::fake([WhatsAppDeliveryReady::class]);

        $turns->complete($business, $turns->claimNext($business, 'web', self::SenderId), 'Web reply');

        $this->assertSame(AiTurnState::Completed, $turn->refresh()->state);
        $this->assertDatabaseCount('whatsapp_inbound_events', 0);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
        Event::assertNotDispatched(WhatsAppDeliveryReady::class);
    }

    public function test_phone_migration_preserves_existing_event_and_pending_delivery(): void
    {
        $business = Business::factory()->create();
        $this->acceptText($business, 'wamid.before-phone');
        $turns = app(AiTurnCoordinator::class);
        $turns->complete($business, $turns->claimNext($business, 'whatsapp', self::SenderId), 'Reply');
        $delivery = WhatsAppMessageDelivery::sole();

        $migration = require database_path('migrations/2026_12_04_074447_add_sender_phone_to_whatsapp_inbound_events.php');
        DB::transaction(function () use ($migration): void {
            $migration->down();
            $migration->up();
        });

        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $delivery->id, 'inbound_event_id' => $delivery->inbound_event_id, 'state' => 'pending',
        ]);
        $this->assertDatabaseHas('whatsapp_inbound_events', [
            'id' => $delivery->inbound_event_id, 'sender_id' => self::SenderId, 'sender_phone' => null,
        ]);
    }

    private function acceptText(
        Business $business,
        string $messageId,
        string $content = 'Hola',
        WhatsAppInboundOutcome $expected = WhatsAppInboundOutcome::Accepted,
        ?string $senderPhone = null,
    ): void {
        $outcome = app(AcceptWhatsAppInboundMessage::class)->handle($business, [
            'phone_number_id' => self::PhoneNumberId,
            'sender_id' => self::SenderId,
            'message_id' => $messageId,
            'message_type' => 'text',
            'content' => $content,
            ...($senderPhone === null ? [] : ['sender_phone' => $senderPhone]),
        ]);
        $this->assertSame($expected, $outcome);
    }

    /** @return array{AiTurnClaim, AppointmentProposal, Appointment} */
    private function prepareCancellation(Business $business): array
    {
        $identity = ChannelIdentity::factory()->create(['external_id' => self::SenderId]);
        $appointment = Appointment::factory()->for($identity->customer)
            ->for(Service::factory()->for($business))->for(Professional::factory()->for($business))->create([
                'status' => 'confirmed', 'starts_at' => '2030-02-01 10:00 UTC', 'ends_at' => '2030-02-01 11:00 UTC',
            ]);
        $this->travelTo('2030-01-01 12:00:00 UTC');
        $this->acceptText($business, 'wamid.prepare', 'Cancela mi cita');
        $claim = app(AiTurnCoordinator::class)->claimNext($business, 'whatsapp', self::SenderId);
        $prepared = app(PrepareAppointmentProposal::class)->handle(
            $business, $claim, AppointmentProposalOperation::Cancel, ['appointment_id' => $appointment->id],
        );
        $this->assertSame('prepared', $prepared['status']);

        return [$claim, AppointmentProposal::findOrFail($prepared['proposal_id']), $appointment];
    }

    private function failDeliveryInsert(callable $operation): void
    {
        $failInsert = true;
        WhatsAppMessageDelivery::creating(function (WhatsAppMessageDelivery $delivery) use (&$failInsert): void {
            if ($failInsert && $delivery->source === WhatsAppMessageDelivery::ReactiveSource) {
                $delivery->content = null;
            }
        });
        try {
            $operation();
            $this->fail('Delivery insertion should have failed.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->errorInfo[0]);
            $this->assertStringContainsString('whatsapp_delivery_source_valid', $exception->getMessage());
        } finally {
            $failInsert = false;
        }
    }
}
