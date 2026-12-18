<?php

namespace App\Application\Appointment;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class AppointmentCalendarSyncReady
{
    public function __construct(public int $syncId) {}

    public static function afterCommit(int $syncId): void
    {
        DB::afterCommit(static fn () => self::dispatch($syncId));
    }

    public static function dispatch(int $syncId): void
    {
        try {
            event(new self($syncId));
        } catch (Throwable $exception) {
            Log::warning('Appointment Calendar synchronization readiness could not be dispatched.', [
                'sync_id' => $syncId,
                'exception_class' => $exception::class,
            ]);
        }
    }
}
