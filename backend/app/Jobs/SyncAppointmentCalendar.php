<?php

namespace App\Jobs;

use App\Application\Appointment\SynchronizeAppointmentCalendar;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SyncAppointmentCalendar implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = SynchronizeAppointmentCalendar::JobTimeoutSeconds;

    public function __construct(public readonly int $syncId)
    {
        $this->onConnection('redis')->onQueue('calendar-sync');
    }

    public function handle(SynchronizeAppointmentCalendar $synchronize): void
    {
        $synchronize->handle($this->syncId);
    }
}
