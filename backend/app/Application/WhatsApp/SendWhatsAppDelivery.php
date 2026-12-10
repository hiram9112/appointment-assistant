<?php

namespace App\Application\WhatsApp;

use App\Models\WhatsAppMessageDelivery;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;

final class SendWhatsAppDelivery
{
    private const ClaimLeaseSeconds = 300;

    public function __construct(
        private WhatsAppDeliveryLifecycle $lifecycle,
        private N8nWhatsAppTransport $transport,
        private RecordWhatsAppDeliveryStatus $status,
        private WhatsAppWorkEligibility $eligibility,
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
        if ($claim === null || ! $this->canSend($claim)) {
            return;
        }

        $result = $this->transport->send($claim);

        $this->lifecycle->updateUnderLock($claim, function (WhatsAppMessageDelivery $delivery) use ($claim, $result): void {
            $now = now();
            if (! $this->ownsClaim($delivery, $claim, $now)) {
                return;
            }

            if ($result['state'] === WhatsAppDeliveryState::Accepted) {
                if ($this->status->applyEvidence($delivery, $result['provider_message_id'], 'sent', $now)) {
                    return;
                }

                Log::warning('WhatsApp send acceptance correlation failed.', [
                    'delivery_id' => $delivery->id,
                    'attempt_id' => $delivery->attempt_id,
                ]);
            }

            $this->lifecycle->recordSendFailure($delivery, $result['provider_error_code'] ?? null, $now);
        });
    }

    /** Recheck a committed claim under lock, releasing the locks before the transport call. */
    private function canSend(WhatsAppMessageDelivery $claim): bool
    {
        return $this->lifecycle->updateUnderLock($claim, function (WhatsAppMessageDelivery $delivery) use ($claim): bool {
            WhatsAppChannelSuspension::lockForWork($delivery->inboundEvent->phone_number_id);

            return $this->eligibility->eligibleDeliveries(WhatsAppMessageDelivery::query()->whereKey($delivery->id))->exists()
                && $this->ownsClaim($delivery, $claim, now());
        });
    }

    private function ownsClaim(WhatsAppMessageDelivery $delivery, WhatsAppMessageDelivery $claim, CarbonInterface $now): bool
    {
        return $delivery->state === WhatsAppDeliveryState::Sending && $delivery->terminal_at === null
            && $delivery->attempt_id === $claim->attempt_id && $delivery->claimed_until?->gt($now);
    }

    private function claim(int $deliveryId): ?WhatsAppMessageDelivery
    {
        $maxAttempts = $this->lifecycle->maxAttempts();
        $candidate = WhatsAppMessageDelivery::query()->with('inboundEvent')
            ->reactive()->readyToSend(now(), $maxAttempts)->find($deliveryId);
        if ($candidate === null) {
            return null;
        }

        return $this->lifecycle->updateUnderLock($candidate, function (WhatsAppMessageDelivery $delivery) use ($maxAttempts): ?WhatsAppMessageDelivery {
            $now = now();
            WhatsAppChannelSuspension::lockForWork($delivery->inboundEvent->phone_number_id);
            if (! $this->eligibility->eligibleDeliveries(WhatsAppMessageDelivery::query()
                ->whereKey($delivery->id)->readyToSend($now, $maxAttempts))->exists()) {
                return null;
            }

            $delivery->state = WhatsAppDeliveryState::Sending;
            $delivery->attempt_count++;
            $delivery->attempt_id = (string) Str::uuid();
            $delivery->claimed_until = $now->addSeconds(self::ClaimLeaseSeconds);
            $delivery->next_attempt_at = null;
            $delivery->provider_error_code = null;

            return $delivery;
        });
    }
}
