<?php

namespace App\Application\Appointment;

use DateTimeImmutable;
use DateTimeZone;

final class AppointmentTemplateSlot
{
    /**
     * @param  array{starts_at: string, ends_at: string}  $snapshot
     * @return array{string, string}
     */
    public static function format(array $snapshot, DateTimeZone $timezone): array
    {
        $start = (new DateTimeImmutable($snapshot['starts_at']))->setTimezone($timezone);
        $end = (new DateTimeImmutable($snapshot['ends_at']))->setTimezone($timezone);

        return [$start->format('d/m/Y'), $start->format('H:i').'–'.$end->format('H:i')];
    }
}
