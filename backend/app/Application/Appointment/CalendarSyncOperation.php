<?php

namespace App\Application\Appointment;

enum CalendarSyncOperation: string
{
    case GetEvent = 'get_event';
    case InsertEvent = 'insert_event';
    case UpdateEvent = 'update_event';
    case DeleteEvent = 'delete_event';
    case ProbeCalendar = 'probe_calendar';
}
