<?php

namespace App\Application\WhatsApp;

use App\Models\Appointment;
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
        private WhatsAppTransport $transport,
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
            $accepted = $result['state'] === WhatsAppDeliveryState::Accepted;
            // An in-flight reminder may be invalidated while the provider accepts the same attempt.
            if (! $this->ownsClaim($delivery, $claim, $now)
                || ($delivery->terminal_at !== null && (! $accepted || $delivery->source !== WhatsAppMessageDelivery::CustomerReminderSource))) {
                return;
            }

            if ($accepted) {
                if ($this->status->applyEvidence($delivery, $result['provider_message_id'], 'sent', $now)) {
                    return;
                }

                Log::warning('WhatsApp send acceptance correlation failed.', [
                    'delivery_id' => $delivery->id,
                    'attempt_id' => $delivery->attempt_id,
                ]);
            }

            if ($delivery->terminal_at === null) {
                $this->lifecycle->recordSendFailure($delivery, $result['provider_error_code'] ?? null, $now);
            }
        });
    }

    /** Recheck a committed claim under lock, releasing the locks before the transport call. */
    private function canSend(WhatsAppMessageDelivery $claim): bool
    {
        return $this->lifecycle->updateUnderLock($claim, function (WhatsAppMessageDelivery $delivery, ?Appointment $appointment) use ($claim): bool {
            return $delivery->terminal_at === null
                && $this->ownsClaim($delivery, $claim, now())
                && $this->canAuthorize($delivery, $appointment, $claim)
                && $this->ownsClaim($delivery, $claim, now());
        }, lockReminderAppointment: true);
    }

    private function ownsClaim(WhatsAppMessageDelivery $delivery, WhatsAppMessageDelivery $claim, CarbonInterface $now): bool
    {
        return $delivery->state === WhatsAppDeliveryState::Sending
            && $delivery->attempt_id === $claim->attempt_id && $delivery->claimed_until?->gt($now);
    }

    private function claim(int $deliveryId): ?WhatsAppMessageDelivery
    {
        $maxAttempts = $this->lifecycle->maxAttempts();
        $candidate = WhatsAppMessageDelivery::query()->with('inboundEvent')
            ->readyToSend(now(), $maxAttempts)->find($deliveryId);
        if ($candidate === null) {
            return null;
        }

        return $this->lifecycle->updateUnderLock($candidate, function (WhatsAppMessageDelivery $delivery, ?Appointment $appointment): ?WhatsAppMessageDelivery {
            if ($delivery->terminal_at !== null || ! $this->canAuthorize($delivery, $appointment)) {
                return null;
            }

            $delivery->state = WhatsAppDeliveryState::Sending;
            $delivery->attempt_count++;
            $delivery->attempt_id = (string) Str::uuid();
            $delivery->claimed_until = now()->addSeconds(self::ClaimLeaseSeconds);
            $delivery->next_attempt_at = null;
            $delivery->provider_error_code = null;

            return $delivery;
        }, lockReminderAppointment: true);
    }

    private function canAuthorize(WhatsAppMessageDelivery $delivery, ?Appointment $appointment, ?WhatsAppMessageDelivery $claim = null): bool
    {
        if ($appointment !== null) {
            if ($this->lifecycle->expireReminder($delivery, $appointment, now())) {
                return false;
            }

            // Conversational mutations already hold the sender lock before the Appointment.
            // Never wait on that lock while holding the Appointment and delivery rows.
            if (! WhatsAppChannelSuspension::tryLockForWork($delivery->senderPhoneNumberId())) {
                $this->releaseUnsubmittedClaim($delivery, $claim);

                return false;
            }
        } else {
            WhatsAppChannelSuspension::lockForWork($delivery->senderPhoneNumberId());
        }

        $now = now();
        $query = WhatsAppMessageDelivery::query()->whereKey($delivery->id);
        if ($claim === null) {
            $query->readyToSend($now, $this->lifecycle->maxAttempts());
        }
        if (! $this->eligibility->eligibleDeliveries($query, $now)->exists()) {
            if ($appointment !== null && $claim !== null && WhatsAppChannelSuspension::isSuspended($delivery->senderPhoneNumberId())) {
                $this->releaseUnsubmittedClaim($delivery, $claim);
            }

            return false;
        }

        if ($appointment !== null) {
            $reason = $this->eligibility->reminderInvalidationReason($delivery, $appointment);
            if ($reason !== null) {
                $this->lifecycle->markTerminal($delivery, $reason, now());

                return false;
            }

            return ! $this->lifecycle->expireReminder($delivery, $appointment, now());
        }

        return true;
    }

    /** Release the unused reservation while final authorization still owns the delivery row. */
    private function releaseUnsubmittedClaim(WhatsAppMessageDelivery $delivery, ?WhatsAppMessageDelivery $claim): void
    {
        if ($claim === null || $delivery->terminal_at !== null || ! $this->ownsClaim($delivery, $claim, now())) {
            return;
        }

        $delivery->state = WhatsAppDeliveryState::Pending;
        $delivery->attempt_count--;
        $delivery->attempt_id = null;
        $delivery->claimed_until = null;
    }
}
