<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class WhatsAppInboundEvent extends Model
{
    public $incrementing = false;

    protected $table = 'whatsapp_inbound_events';

    protected $fillable = [
        'id', 'business_id', 'inbound_message_id', 'conversation_id', 'idempotency_key',
        'phone_number_id', 'sender_id', 'sender_phone', 'message_id', 'message_type',
    ];

    /** Inbound events and first delivery evidence share the Conversation message sequence. */
    public static function nextParticipantOrder(): int
    {
        return DB::selectOne("SELECT nextval(pg_get_serial_sequence('conversation_messages', 'id')) AS id")->id;
    }

    public function inboundMessage(): BelongsTo
    {
        return $this->belongsTo(ConversationMessage::class);
    }
}
