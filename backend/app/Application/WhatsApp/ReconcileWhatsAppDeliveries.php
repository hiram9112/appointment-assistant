<?php

namespace App\Application\WhatsApp;

use App\Models\Appointment;
use App\Models\WhatsAppMessageDelivery;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

final class ReconcileWhatsAppDeliveries
{
    private const CycleKey = 'whatsapp:delivery:reconcile:scan-cycle';

    public function __construct(
        private WhatsAppDeliveryLifecycle $lifecycle,
        private WhatsAppTransport $transport,
        private InterruptWhatsAppConversation $interrupt,
        private WhatsAppWorkEligibility $eligibility,
    ) {}

    public function __invoke(): void
    {
        $batchSize = (int) config('whatsapp.delivery.reconciliation_batch_size');
        $unhandled = WhatsAppMessageDelivery::query()->reactive()->with('inboundEvent')
            ->whereNotNull('terminal_at')->whereNull('terminal_handled_at')
            ->orderBy('id')->limit($batchSize)->get();
        foreach ($unhandled as $delivery) {
            $this->interrupt->handle($delivery);
        }
        $this->expireDueStates($batchSize, now());

        if ($this->transport->isConfigured()) {
            $this->dispatchReadyDeliveries($batchSize);
        }
    }

    private function expireDueStates(int $batchSize, CarbonInterface $now): void
    {
        $maxAttempts = $this->lifecycle->maxAttempts();
        $expired = WhatsAppMessageDelivery::query()->with('inboundEvent', 'appointmentAudit')->whereNull('terminal_at')
            ->where(fn (Builder $states) => $states
                ->where(fn (Builder $sending) => $sending->where('state', WhatsAppDeliveryState::Sending)
                    ->where('claimed_until', '<=', $now))
                ->orWhere(fn (Builder $uncertain) => $uncertain->where('state', WhatsAppDeliveryState::Uncertain)
                    ->where('uncertain_until', '<=', $now))
                ->orWhere(fn (Builder $failed) => $failed->where('state', WhatsAppDeliveryState::Failed)
                    ->whereNotNull('next_attempt_at')->where('attempt_count', '>=', $maxAttempts))
                ->orWhere(fn (Builder $reminder) => $reminder->where('source', WhatsAppMessageDelivery::CustomerReminderSource)
                    ->whereNotIn('state', [WhatsAppDeliveryState::Accepted, WhatsAppDeliveryState::Delivered])
                    ->whereRelation('appointmentAudit.appointment', 'starts_at', '<=', $now)))
            ->orderBy('id')->limit($batchSize)->get();

        foreach ($expired as $delivery) {
            $this->lifecycle->updateUnderLock(
                $delivery,
                fn (WhatsAppMessageDelivery $locked, ?Appointment $appointment) => $this->lifecycle->expireDueState($locked, now(), $appointment),
                lockReminderAppointment: true,
            );
        }
    }

    private function dispatchReadyDeliveries(int $batchSize): void
    {
        $cycle = Cache::get(self::CycleKey);
        $afterId = $cycle['after'] ?? 0;
        $throughId = $cycle['through'] ?? (int) WhatsAppMessageDelivery::query()->max('id');
        $now = now();
        $ids = $this->eligibility->eligibleDeliveries(WhatsAppMessageDelivery::query()->readyToSend($now, $this->lifecycle->maxAttempts()), $now)
            ->where('id', '>', $afterId)->where('id', '<=', $throughId)
            ->orderBy('id')->limit($batchSize)->pluck('id');

        foreach ($ids as $id) {
            WhatsAppDeliveryReady::dispatch($id);
        }

        // An eligible delivery that stays pending cannot keep the scan from reaching later deliveries.
        if ($ids->count() === $batchSize && $ids->last() < $throughId) {
            Cache::forever(self::CycleKey, ['after' => $ids->last(), 'through' => $throughId]);
        } elseif ($cycle !== null) {
            Cache::forget(self::CycleKey);
        }
    }
}
