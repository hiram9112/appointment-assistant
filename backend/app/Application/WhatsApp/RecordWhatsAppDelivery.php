<?php

namespace App\Application\WhatsApp;

use App\Application\Conversation\ConversationHandler;
use App\Models\AiTurn;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\WhatsAppInboundEvent;
use App\Models\WhatsAppMessageDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

final class RecordWhatsAppDelivery
{
    public function forAssistantResponse(Conversation $conversation, AiTurn $turn, ConversationMessage $message): void
    {
        $inbound = WhatsAppInboundEvent::query()->find($turn->inbound_message_id);
        if ($inbound === null
            || $inbound->inbound_message_id !== $turn->inbound_message_id
            || $inbound->message_type !== 'text'
            || $inbound->business_id !== $conversation->business_id
            || $inbound->sender_id !== $conversation->sender_identity
            || trim($inbound->phone_number_id) === ''
            || trim($inbound->message_id) === ''
            || $inbound->idempotency_key !== $turn->inboundMessage->idempotency_key
            || $inbound->idempotency_key !== ConversationHandler::inboundIdempotencyKey(
                $conversation->business_id, $conversation->channel, $conversation->sender_identity, $inbound->message_id,
            )) {
            throw new LogicException('The WhatsApp inbound routing is missing or inconsistent.');
        }

        $this->persist($inbound, $message->content, $turn->id, $message->id);
    }

    public function forUnsupportedEvent(WhatsAppInboundEvent $inbound): void
    {
        $this->persist($inbound, 'Por el momento, solo puedo atender consultas mediante mensajes de texto. Por favor, escríbeme tu consulta.');
    }

    private function persist(WhatsAppInboundEvent $inbound, string $content, ?int $turnId = null, ?int $assistantMessageId = null): void
    {
        $delivery = WhatsAppMessageDelivery::query()->create([
            'inbound_event_id' => $inbound->id,
            'ai_turn_id' => $turnId,
            'assistant_message_id' => $assistantMessageId,
            'content' => $content,
        ]);
        if (! $delivery->exists) {
            throw new LogicException('The WhatsApp delivery could not be persisted.');
        }

        $deliveryId = $delivery->id;
        DB::afterCommit(static function () use ($deliveryId): void {
            try {
                event(new WhatsAppDeliveryReady($deliveryId));
            } catch (Throwable $exception) {
                Log::warning('WhatsApp delivery readiness could not be dispatched.', [
                    'delivery_id' => $deliveryId,
                    'exception_class' => $exception::class,
                ]);
            }
        });
    }
}
