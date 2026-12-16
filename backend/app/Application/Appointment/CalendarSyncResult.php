<?php

namespace App\Application\Appointment;

final readonly class CalendarSyncResult
{
    /** @param  array<string, mixed>|null  $event */
    public function __construct(
        public CalendarSyncOutcome $outcome,
        public ?array $event = null,
        public ?int $retryAfterSeconds = null,
    ) {}
}
