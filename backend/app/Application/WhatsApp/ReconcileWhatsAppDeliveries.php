<?php

namespace App\Application\WhatsApp;

use App\Models\WhatsAppMessageDelivery;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

final class ReconcileWhatsAppDeliveries
{
    private const CycleKey = 'whatsapp:delivery:reconcile:scan-cycle';

    public function __construct(
        private WhatsAppDeliveryLifecycle $lifecycle,
        private N8nWhatsAppTransport $transport,
    ) {}

    public function __invoke(): void
    {
        $batchSize = (int) config('whatsapp.delivery.reconciliation_batch_size');
        $this->expireDueStates($batchSize, now());

        if ($this->transport->isConfigured()) {
            $this->dispatchReadyDeliveries($batchSize);
        }
    }

    private function expireDueStates(int $batchSize, CarbonInterface $now): void
    {
        $maxAttempts = $this->lifecycle->maxAttempts();
        $expired = WhatsAppMessageDelivery::query()->with('inboundEvent')->whereNull('terminal_at')
            ->where(fn (Builder $states) => $states
                ->where(fn (Builder $sending) => $sending->where('state', WhatsAppDeliveryState::Sending)
                    ->where('claimed_until', '<=', $now))
                ->orWhere(fn (Builder $uncertain) => $uncertain->where('state', WhatsAppDeliveryState::Uncertain)
                    ->where('uncertain_until', '<=', $now))
                ->orWhere(fn (Builder $failed) => $failed->where('state', WhatsAppDeliveryState::Failed)
                    ->whereNotNull('next_attempt_at')->where('attempt_count', '>=', $maxAttempts)))
            ->orderBy('id')->limit($batchSize)->get();

        foreach ($expired as $delivery) {
            $this->lifecycle->updateUnderLock(
                $delivery,
                fn (WhatsAppMessageDelivery $locked) => $this->lifecycle->expireDueState($locked, now()),
            );
        }
    }

    private function dispatchReadyDeliveries(int $batchSize): void
    {
        $cycle = Cache::get(self::CycleKey);
        $afterId = $cycle['after'] ?? 0;
        $throughId = $cycle['through'] ?? (int) WhatsAppMessageDelivery::query()->max('id');
        $ids = WhatsAppMessageDelivery::query()->readyToSend(now(), $this->lifecycle->maxAttempts())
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
