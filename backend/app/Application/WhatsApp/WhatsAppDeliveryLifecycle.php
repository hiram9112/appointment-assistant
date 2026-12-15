<?php

namespace App\Application\WhatsApp;

use App\Application\Conversation\ConversationParticipantLock;
use App\Models\Appointment;
use App\Models\WhatsAppMessageDelivery;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

final class WhatsAppDeliveryLifecycle
{
    /**
     * Meta documents these synchronous send errors as throttling or a temporary throughput upgrade.
     *
     * @see https://developers.facebook.com/documentation/business-messaging/whatsapp/support/error-codes
     */
    private const TemporaryRejections = ['4', '80007', '130429', '131056', '131057'];

    /** These errors from the send response establish rejection and need a change before retrying. */
    private const DefinitiveRejections = ['0', '10', '100', '190', '130497', '131005', '131008', '131009',
        '131026', '131030', '131031', '131047', '131048', '131051', '131042', '133010'];

    public function __construct(
        private ConversationParticipantLock $participantLock,
        private WhatsAppChannelSuspension $suspension,
        private InterruptWhatsAppConversation $interrupt,
        private WhatsAppWorkEligibility $eligibility,
    ) {}

    public function maxAttempts(): int
    {
        return (int) config('whatsapp.delivery.max_attempts');
    }

    /**
     * @template TResult
     *
     * @param  Closure(WhatsAppMessageDelivery, ?Appointment): TResult  $update
     * @return TResult
     */
    public function updateUnderLock(WhatsAppMessageDelivery $candidate, Closure $update, bool $lockReminderAppointment = false): mixed
    {
        $inbound = $candidate->inboundEvent;

        return DB::transaction(function () use ($candidate, $inbound, $update, $lockReminderAppointment): mixed {
            if ($inbound !== null) {
                $this->participantLock->acquire($inbound->business_id, 'whatsapp', $inbound->sender_id);
            }
            $appointment = $lockReminderAppointment && $candidate->source === WhatsAppMessageDelivery::CustomerReminderSource
                ? $candidate->appointmentAudit->appointment()->lockForUpdate()->firstOrFail()
                : null;
            $delivery = WhatsAppMessageDelivery::query()->lockForUpdate()->findOrFail($candidate->id);
            $result = $update($delivery, $appointment);

            if ($delivery->isDirty() && ! $delivery->save()) {
                throw new LogicException('The WhatsApp delivery update could not be persisted.');
            }

            if ($inbound !== null) {
                if ($delivery->wasChanged('terminal_at') && $delivery->terminal_handled_at === null) {
                    DB::afterCommit(fn () => $this->interrupt->handle($delivery));
                } elseif ($delivery->wasChanged('accepted_at') && $delivery->terminal_at === null) {
                    $this->eligibility->releaseAfterCommit($inbound->business_id, $inbound->sender_id);
                }
            }

            return $result;
        });
    }

    public function recordSendFailure(WhatsAppMessageDelivery $delivery, ?string $code, CarbonInterface $now): void
    {
        $delivery->claimed_until = null;
        $delivery->provider_error_code = $code;

        if (in_array($code, self::TemporaryRejections, true)) {
            $delivery->state = WhatsAppDeliveryState::Failed;
            if ($delivery->attempt_count < $this->maxAttempts()) {
                $delays = config('whatsapp.delivery.retry_delays_seconds');
                $delay = $delays[min($delivery->attempt_count, count($delays)) - 1];
                $delivery->next_attempt_at = $now->copy()->addSeconds($delay);
            } else {
                $this->markTerminal($delivery, 'retry_exhausted', $now);
            }
        } elseif (in_array($code, self::DefinitiveRejections, true)) {
            $delivery->state = WhatsAppDeliveryState::Failed;
            $this->suspension->suspendForFailure($delivery, $code);
            $this->markTerminal($delivery, 'provider_rejected', $now);
        } else {
            $this->markUncertain($delivery, $now);
        }
    }

    public function expireDueState(WhatsAppMessageDelivery $delivery, CarbonInterface $now, ?Appointment $appointment = null): void
    {
        if ($delivery->terminal_at !== null || $this->expireReminder($delivery, $appointment, $now)) {
            return;
        }

        if ($delivery->state === WhatsAppDeliveryState::Sending && $delivery->claimed_until?->lte($now)) {
            $this->markUncertain($delivery, $now);
        } elseif ($delivery->state === WhatsAppDeliveryState::Uncertain && $delivery->uncertain_until?->lte($now)) {
            $this->markTerminal($delivery, 'uncertainty_expired', $now);
        } elseif ($delivery->state === WhatsAppDeliveryState::Failed && $delivery->next_attempt_at !== null
            && $delivery->attempt_count >= $this->maxAttempts()) {
            $this->markTerminal($delivery, 'retry_exhausted', $now);
        }
    }

    public function expireReminder(WhatsAppMessageDelivery $delivery, ?Appointment $appointment, CarbonInterface $now): bool
    {
        if ($appointment === null || $appointment->starts_at->gt($now)
            || in_array($delivery->state, [WhatsAppDeliveryState::Accepted, WhatsAppDeliveryState::Delivered], true)) {
            return false;
        }

        $this->markTerminal($delivery, 'appointment_started', $now);

        return true;
    }

    public function markTerminal(WhatsAppMessageDelivery $delivery, string $reason, CarbonInterface $now): void
    {
        $delivery->next_attempt_at = null;
        if ($delivery->source === WhatsAppMessageDelivery::ReactiveSource && $delivery->terminal_at === null) {
            $delivery->terminal_blocks_successors = $delivery->accepted_at === null;
        }
        $delivery->terminal_at ??= $now;
        $delivery->terminal_reason ??= $reason;
    }

    private function markUncertain(WhatsAppMessageDelivery $delivery, CarbonInterface $now): void
    {
        $delivery->state = WhatsAppDeliveryState::Uncertain;
        $delivery->claimed_until = null;
        $delivery->uncertain_until = $now->copy()->addSeconds((int) config('whatsapp.delivery.uncertainty_seconds'));
    }
}
