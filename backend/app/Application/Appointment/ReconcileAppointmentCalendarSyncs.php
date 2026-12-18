<?php

namespace App\Application\Appointment;

use App\Models\AppointmentCalendarSync;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

final class ReconcileAppointmentCalendarSyncs
{
    private const CycleKey = 'calendar-sync:reconcile:scan-cycle';

    public function __construct(private SynchronizeAppointmentCalendar $synchronize) {}

    public function __invoke(): void
    {
        if (! $this->synchronize->isEnabled()) {
            return;
        }

        $now = now()->toAtomString();
        $batchSize = (int) config('calendar_sync.reconciliation_batch_size');
        $cycle = Cache::get(self::CycleKey);
        $afterId = $cycle['after'] ?? 0;
        $throughId = $cycle['through'] ?? (int) AppointmentCalendarSync::query()->max('id');

        $ids = AppointmentCalendarSync::query()->where('id', '>', $afterId)->where('id', '<=', $throughId)
            ->where(fn (Builder $provider) => $provider->whereNull('provider_retry_until')->orWhere('provider_retry_until', '<=', $now))
            ->where(fn (Builder $states) => $states
                ->where(fn (Builder $pending) => $pending->where('state', AppointmentCalendarSyncState::Pending)
                    ->where(fn (Builder $due) => $due->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
                    ->whereHas('appointment', fn (Builder $appointment) => $appointment
                        ->where(fn (Builder $routing) => $routing->where('status', 'cancelled')
                            ->orWhereHas('professional', fn (Builder $professional) => $professional->whereNotNull('google_calendar_id')))))
                ->orWhere(fn (Builder $expired) => $expired->where('state', AppointmentCalendarSyncState::Syncing)
                    ->where('claimed_until', '<=', $now)))
            ->orderBy('id')->limit($batchSize)->pluck('id');

        foreach ($ids as $id) {
            AppointmentCalendarSyncReady::dispatch($id);
        }

        // A fixed upper bound lets the scan return to older work even while new records arrive.
        if ($ids->count() === $batchSize && $ids->last() < $throughId) {
            Cache::forever(self::CycleKey, ['after' => $ids->last(), 'through' => $throughId]);
        } elseif ($cycle !== null) {
            Cache::forget(self::CycleKey);
        }
    }
}
