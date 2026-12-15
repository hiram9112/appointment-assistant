<?php

namespace App\Application\WhatsApp;

use App\Application\Conversation\AiTurnCoordinator;
use App\Application\Conversation\AiTurnState;
use App\Application\Conversation\ConversationHandler;
use App\Application\Conversation\ConversationOutcome;
use App\Application\Conversation\ConversationParticipantLock;
use App\Models\AiTurn;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\WhatsAppInboundEvent;
use App\Models\WhatsAppMessageDelivery;
use Illuminate\Support\Facades\DB;
use LogicException;

final class AcceptWhatsAppInboundMessage
{
    public function __construct(
        private ConversationParticipantLock $lock,
        private AiTurnCoordinator $turns,
        private RecordWhatsAppDelivery $deliveries,
    ) {}

    /** @param array{phone_number_id: string, sender_id: string, sender_phone?: string, message_id: string, message_type: string, content?: string} $message */
    public function handle(Business $business, array $message): WhatsAppInboundOutcome
    {
        return DB::transaction(function () use ($business, $message): WhatsAppInboundOutcome {
            $this->lock->acquire($business->id, 'whatsapp', $message['sender_id']);
            $key = ConversationHandler::inboundIdempotencyKey($business->id, 'whatsapp', $message['sender_id'], $message['message_id']);
            $existing = WhatsAppInboundEvent::query()->where('idempotency_key', $key)->first();
            $isText = $message['message_type'] === 'text';

            if ($existing !== null) {
                if ($existing->business_id !== $business->id || $existing->sender_id !== $message['sender_id']
                    || $existing->message_id !== $message['message_id']) {
                    throw new LogicException('The WhatsApp inbound routing is inconsistent.');
                }
                $matches = $existing->phone_number_id === $message['phone_number_id']
                    && $existing->message_type === $message['message_type']
                    && (! $isText || $existing->inboundMessage->content === $message['content']);
                if ($matches && $isText) {
                    $turn = AiTurn::query()->where('inbound_message_id', $existing->inbound_message_id)->firstOrFail();
                    $this->assertCompletedTurnHasDelivery($turn, $existing);
                }

                return $matches ? WhatsAppInboundOutcome::Duplicate : WhatsAppInboundOutcome::ConflictingMessage;
            }

            $inboundMessageId = null;
            $conversationId = null;
            $outcome = WhatsAppInboundOutcome::Accepted;
            if ($isText) {
                $turn = $this->turns->inbound($business, 'whatsapp', $message['sender_id'], $message['message_id'], $message['content']);
                if ($turn === ConversationOutcome::ConflictingMessage) {
                    return WhatsAppInboundOutcome::ConflictingMessage;
                }
                $this->assertCompletedTurnHasDelivery($turn, null);
                $inboundMessageId = $turn->inbound_message_id;
                $conversationId = $turn->inboundMessage->conversation_id;
                $outcome = $turn->wasRecentlyCreated ? WhatsAppInboundOutcome::Accepted : WhatsAppInboundOutcome::Duplicate;
            } elseif (ConversationMessage::query()->where('idempotency_key', $key)->exists()) {
                return WhatsAppInboundOutcome::ConflictingMessage;
            } else {
                $conversation = Conversation::query()->where('business_id', $business->id)
                    ->where('channel', 'whatsapp')->where('sender_identity', $message['sender_id'])
                    ->orderByDesc('last_activity_at')->orderByDesc('id')->first();
                if ($conversation?->isActive()) {
                    $conversationId = $conversation->id;
                }
            }

            // Use the same sequence as Conversation messages so support for other formats preserves the existing text order.
            // The participant lock serializes allocation; gaps from rollbacks or assistant messages are harmless.
            $acceptanceOrder = $inboundMessageId
                ?? WhatsAppInboundEvent::nextParticipantOrder();
            $inbound = WhatsAppInboundEvent::query()->create([
                'id' => $acceptanceOrder,
                'business_id' => $business->id,
                'inbound_message_id' => $inboundMessageId,
                'conversation_id' => $conversationId,
                'idempotency_key' => $key,
                'phone_number_id' => $message['phone_number_id'],
                'sender_id' => $message['sender_id'],
                'sender_phone' => $message['sender_phone'] ?? null,
                'message_id' => $message['message_id'],
                'message_type' => $message['message_type'],
            ]);
            if (! $inbound->exists) {
                throw new LogicException('The WhatsApp inbound event could not be persisted.');
            }
            if (! $isText) {
                $this->deliveries->forUnsupportedEvent($inbound);
            }

            return $outcome;
        });
    }

    private function assertCompletedTurnHasDelivery(AiTurn $turn, ?WhatsAppInboundEvent $event): void
    {
        if ($turn->state === AiTurnState::Completed && ($event === null || ! WhatsAppMessageDelivery::query()
            ->where('inbound_event_id', $event->id)
            ->where('ai_turn_id', $turn->id)
            ->where('assistant_message_id', $turn->assistant_message_id)
            ->exists())) {
            throw new LogicException('The completed WhatsApp turn has no matching durable delivery.');
        }
    }
}
