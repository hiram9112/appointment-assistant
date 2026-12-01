<?php

namespace App\Application\WhatsApp;

use App\Application\Conversation\ConversationParticipantLock;
use App\Models\WhatsAppMessageDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class SendWhatsAppDelivery
{
    private const ClaimLeaseSeconds = 300;

    public function __construct(
        private ConversationParticipantLock $lock,
        private N8nWhatsAppTransport $transport,
    ) {}

    public function handle(int $deliveryId): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('WhatsApp delivery must start outside a database transaction.');
        }

        if (! $this->transport->isConfigured()) {
            return;
        }

        $claim = $this->claim($deliveryId);
        if ($claim === null) {
            return;
        }

        $result = $this->transport->send($claim);

        DB::transaction(function () use ($claim, $result): void {
            $this->lock->acquire($claim->inboundEvent->business_id, 'whatsapp', $claim->inboundEvent->sender_id);
            $now = now();
            WhatsAppMessageDelivery::query()->whereKey($claim->id)
                ->where('state', WhatsAppDeliveryState::Sending)
                ->where('attempt_id', $claim->attempt_id)
                ->where('claimed_until', '>', $now)
                ->update([
                    'state' => $result['state'],
                    'claimed_until' => null,
                    'provider_message_id' => $result['provider_message_id'] ?? null,
                    'provider_error_code' => $result['provider_error_code'] ?? null,
                    'accepted_at' => $result['state'] === WhatsAppDeliveryState::Accepted ? $now : null,
                ]);
        });
    }

    private function claim(int $deliveryId): ?WhatsAppMessageDelivery
    {
        $pending = WhatsAppMessageDelivery::query()->with('inboundEvent')
            ->where('state', WhatsAppDeliveryState::Pending)->find($deliveryId);
        if ($pending === null) {
            return null;
        }

        return DB::transaction(function () use ($pending): ?WhatsAppMessageDelivery {
            $inbound = $pending->inboundEvent;
            $this->lock->acquire($inbound->business_id, 'whatsapp', $inbound->sender_id);

            $delivery = WhatsAppMessageDelivery::query()->where('state', WhatsAppDeliveryState::Pending)
                ->lockForUpdate()->find($pending->id);
            if ($delivery === null) {
                return null;
            }

            $delivery->state = WhatsAppDeliveryState::Sending;
            $delivery->attempt_count++;
            $delivery->attempt_id = (string) Str::uuid();
            $delivery->claimed_until = now()->addSeconds(self::ClaimLeaseSeconds);
            if (! $delivery->save()) {
                throw new LogicException('The WhatsApp delivery claim could not be persisted.');
            }

            return $delivery->setRelation('inboundEvent', $inbound);
        });
    }
}
