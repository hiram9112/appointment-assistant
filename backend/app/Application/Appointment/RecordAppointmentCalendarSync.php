<?php

namespace App\Application\Appointment;

use App\Models\AppointmentAudit;
use App\Models\AppointmentCalendarSync;
use LogicException;

final class RecordAppointmentCalendarSync
{
    /** Called with the persisted audit while the authoritative transaction owns the Appointment row. */
    public function handle(AppointmentAudit $audit): void
    {
        $sync = AppointmentCalendarSync::query()->where('appointment_id', $audit->appointment_id)
            ->lockForUpdate()->first() ?? new AppointmentCalendarSync(['appointment_id' => $audit->appointment_id]);

        if ($sync->exists && $sync->desired_audit_id >= $audit->id) {
            return;
        }

        $sync->fill([
            'desired_audit_id' => $audit->id,
            'attempt_count' => 0,
            'next_attempt_at' => null,
            'last_error' => null,
        ]);
        if ($sync->state !== AppointmentCalendarSyncState::Syncing) {
            $sync->state = AppointmentCalendarSyncState::Pending;
        }
        if (! $sync->save()) {
            throw new LogicException('The Appointment Calendar synchronization could not be persisted.');
        }

        AppointmentCalendarSyncReady::afterCommit($sync->id);
    }
}
