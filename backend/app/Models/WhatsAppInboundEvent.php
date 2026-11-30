<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppInboundEvent extends Model
{
    public $incrementing = false;

    protected $table = 'whatsapp_inbound_events';

    protected $fillable = [
        'id', 'business_id', 'inbound_message_id', 'idempotency_key',
        'phone_number_id', 'sender_id', 'message_id', 'message_type',
    ];

    public function inboundMessage(): BelongsTo
    {
        return $this->belongsTo(ConversationMessage::class);
    }
}
