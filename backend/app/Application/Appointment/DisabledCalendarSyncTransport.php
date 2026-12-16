<?php

namespace App\Application\Appointment;

use LogicException;

final class DisabledCalendarSyncTransport implements CalendarSyncTransport
{
    public function isConfigured(): bool
    {
        return false;
    }

    public function execute(CalendarSyncRequest $request): CalendarSyncResult
    {
        throw new LogicException('No Calendar synchronization transport is configured.');
    }
}
