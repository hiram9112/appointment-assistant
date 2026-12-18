<?php

namespace App\Application\Appointment;

enum CalendarRepresentationState: string
{
    case Absent = 'absent';
    case Allocated = 'allocated';
    case Present = 'present';
}
