<?php

namespace App\Application\Appointment;

final readonly class CalendarSyncRequest
{
    /** @param  array<string, mixed>|null  $event */
    public function __construct(
        public string $operationId,
        public CalendarSyncOperation $operation,
        public int $syncId,
        public int $auditId,
        public string $calendarId,
        public ?string $eventId,
        public ?string $expectedEtag,
        public int $deadlineAt,
        public ?array $event = null,
    ) {}
}
