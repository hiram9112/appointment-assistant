<?php

namespace App\Application\WhatsApp;

final readonly class WhatsAppDeliveryReady
{
    public function __construct(public int $deliveryId) {}
}
