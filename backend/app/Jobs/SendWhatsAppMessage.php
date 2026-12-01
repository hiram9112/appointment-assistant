<?php

namespace App\Jobs;

use App\Application\WhatsApp\SendWhatsAppDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SendWhatsAppMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public readonly int $deliveryId)
    {
        $this->onQueue('whatsapp-delivery');
    }

    public function handle(SendWhatsAppDelivery $delivery): void
    {
        $delivery->handle($this->deliveryId);
    }
}
