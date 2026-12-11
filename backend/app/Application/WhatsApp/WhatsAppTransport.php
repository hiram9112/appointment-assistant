<?php

namespace App\Application\WhatsApp;

use App\Models\WhatsAppMessageDelivery;

interface WhatsAppTransport
{
    public function isConfigured(): bool;

    /** @return array{state: WhatsAppDeliveryState, provider_message_id?: string, provider_error_code?: string} */
    public function send(WhatsAppMessageDelivery $delivery): array;
}
