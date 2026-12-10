<?php

namespace App\Application\WhatsApp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class WhatsAppDeliveryReady
{
    public function __construct(public int $deliveryId) {}

    public static function afterCommit(int $deliveryId): void
    {
        DB::afterCommit(static fn () => self::dispatch($deliveryId));
    }

    public static function dispatch(int $deliveryId): void
    {
        try {
            event(new self($deliveryId));
        } catch (Throwable $exception) {
            Log::warning('WhatsApp delivery readiness could not be dispatched.', [
                'delivery_id' => $deliveryId,
                'exception_class' => $exception::class,
            ]);
        }
    }
}
