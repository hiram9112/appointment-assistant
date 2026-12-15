<?php

namespace App\Application\Appointment;

enum AppointmentCalendarSyncState: string
{
    case Pending = 'pending';
    case Syncing = 'syncing';
    case Synced = 'synced';
    case Failed = 'failed';
}
