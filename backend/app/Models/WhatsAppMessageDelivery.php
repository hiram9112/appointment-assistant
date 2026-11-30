<?php

namespace App\Models;

use App\Application\WhatsApp\WhatsAppDeliveryState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppMessageDelivery extends Model
{
    protected $table = 'whatsapp_message_deliveries';

    protected $attributes = ['state' => 'pending'];

    protected $fillable = ['inbound_event_id', 'ai_turn_id', 'assistant_message_id', 'content'];

    protected function casts(): array
    {
        return ['state' => WhatsAppDeliveryState::class];
    }

    public function inboundEvent(): BelongsTo
    {
        return $this->belongsTo(WhatsAppInboundEvent::class);
    }
}
