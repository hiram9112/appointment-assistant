<?php

namespace Tests\Fixtures;

use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Application\WhatsApp\WhatsAppTransport;
use App\Models\WhatsAppMessageDelivery;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

final class FakeWhatsAppTransport implements WhatsAppTransport
{
    /** @var list<WhatsAppMessageDelivery> */
    public array $sent = [];

    public function __construct(private ?Closure $respond = null, public bool $configured = true) {}

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function send(WhatsAppMessageDelivery $delivery): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Transport called with an open transaction.');
        }

        $this->sent[] = $delivery;

        return $this->respond === null
            ? ['state' => WhatsAppDeliveryState::Accepted, 'provider_message_id' => 'wamid.fake.'.$delivery->id]
            : ($this->respond)($delivery);
    }
}
