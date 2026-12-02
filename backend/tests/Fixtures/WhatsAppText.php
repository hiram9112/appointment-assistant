<?php

namespace Tests\Fixtures;

use App\Application\Conversation\ConversationHandler;
use App\Application\WhatsApp\AcceptWhatsAppInboundMessage;
use App\Application\WhatsApp\RecordWhatsAppDeliveryStatus;
use App\Application\WhatsApp\SendWhatsAppDelivery;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Application\WhatsApp\WhatsAppInboundOutcome;
use App\Models\AiTurn;
use App\Models\Business;
use App\Models\ConversationMessage;
use App\Models\WhatsAppInboundEvent;
use App\Models\WhatsAppMessageDelivery;
use Illuminate\Support\Facades\Http;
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

    public static function deliverReply(ConversationMessage $message): void
    {
        $delivery = WhatsAppMessageDelivery::query()->where('assistant_message_id', $message->id)->sole();
        $url = 'https://n8n.example.test/test-send/'.$delivery->id;
        $providerId = 'wamid.fixture-'.$delivery->id;
        $oldConfig = config()->getMany(['whatsapp.outbound_url', 'whatsapp.outbound_token']);
        config(['whatsapp.outbound_url' => $url, 'whatsapp.outbound_token' => 'test-only']);
        try {
            Http::fake([$url => Http::response(['status' => 'accepted', 'provider_message_id' => $providerId])]);
            app(SendWhatsAppDelivery::class)->handle($delivery->id);
            if ($delivery->refresh()->state !== WhatsAppDeliveryState::Accepted) {
                throw new LogicException('The WhatsApp reply was not eligible for fixture delivery.');
            }
            $rejection = app(RecordWhatsAppDeliveryStatus::class)->handle([
                'phone_number_id' => $delivery->inboundEvent->phone_number_id,
                'attempt_id' => $delivery->attempt_id,
                'provider_message_id' => $providerId,
                'status' => 'delivered',
            ]);
            if ($rejection !== null) {
                throw new LogicException('The WhatsApp fixture delivery callback was rejected.');
            }
        } finally {
            config($oldConfig);
        }
    }
}
