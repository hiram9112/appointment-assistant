<?php

namespace Tests\Fixtures;

use App\Application\Conversation\ConversationHandler;
use App\Application\WhatsApp\AcceptWhatsAppInboundMessage;
use App\Application\WhatsApp\WhatsAppInboundOutcome;
use App\Models\AiTurn;
use App\Models\Business;
use App\Models\WhatsAppInboundEvent;
use LogicException;

final class WhatsAppText
{
    public static function accept(Business $business, string $sender, string $messageId, string $content): AiTurn
    {
        $outcome = app(AcceptWhatsAppInboundMessage::class)->handle($business, [
            'phone_number_id' => '100',
            'sender_id' => $sender,
            'message_id' => $messageId,
            'message_type' => 'text',
            'content' => $content,
        ]);
        if ($outcome === WhatsAppInboundOutcome::ConflictingMessage) {
            throw new LogicException('The WhatsApp text fixture reused a message identifier with different data.');
        }

        $event = WhatsAppInboundEvent::query()->where('idempotency_key',
            ConversationHandler::inboundIdempotencyKey($business->id, 'whatsapp', $sender, $messageId))->sole();

        return AiTurn::query()->where('inbound_message_id', $event->inbound_message_id)->sole();
    }
}
