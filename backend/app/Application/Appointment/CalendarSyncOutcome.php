<?php

namespace App\Application\Appointment;

enum CalendarSyncOutcome
{
    case Succeeded;
    case Missing;
    case Conflict;
    case Retryable;
    case Rejected;
    case Uncertain;
}
