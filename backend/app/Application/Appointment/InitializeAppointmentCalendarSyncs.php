<?php

namespace App\Application\Appointment;

use App\Models\Appointment;
use Illuminate\Support\Facades\DB;

final class InitializeAppointmentCalendarSyncs
{
    public function __construct(private RecordAppointmentCalendarSync $record) {}

    /** @return array<int, string> */
    public function handle(int $afterId, int $limit, bool $dryRun): array
    {
        $ids = Appointment::query()->where('id', '>', $afterId)->where('status', 'confirmed')
            ->where('starts_at', '>', now()->toAtomString())->whereDoesntHave('calendarSync')
            ->orderBy('id')->limit($limit)->pluck('id');
        $results = [];
        foreach ($ids as $id) {
            $results[$id] = $this->initialize($id, $dryRun);
        }

        return $results;
    }

    private function initialize(int $id, bool $dryRun): string
    {
        return DB::transaction(function () use ($id, $dryRun): string {
            $query = Appointment::query();
            if (! $dryRun) {
                $query->lockForUpdate();
            }

            $appointment = $query->find($id);
            if ($appointment === null || $appointment->status !== 'confirmed'
                || ! $appointment->starts_at->isFuture() || $appointment->calendarSync()->exists()) {
                return 'Skipped; no longer eligible.';
            }

            $audit = $appointment->audits()->reorder('id', 'desc')->first();
            if ($audit === null || ! in_array($audit->action, ['created', 'rescheduled'], true)
                || ($audit->after_state['status'] ?? null) !== 'confirmed') {
                return 'Missing a valid audit for the current confirmed state.';
            }

            if ($dryRun) {
                return "Would initialize using audit {$audit->id}.";
            }

            $this->record->handle($audit);

            return "Initialized using audit {$audit->id}.";
        });
    }
}
