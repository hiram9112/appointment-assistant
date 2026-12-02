<?php

namespace App\Models;

use App\Application\WhatsApp\WhatsAppDeliveryState;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppMessageDelivery extends Model
{
    protected $table = 'whatsapp_message_deliveries';

    protected $attributes = ['state' => 'pending', 'attempt_count' => 0];

    protected $fillable = ['inbound_event_id', 'ai_turn_id', 'assistant_message_id', 'content'];

    protected function casts(): array
    {
        return [
            'state' => WhatsAppDeliveryState::class,
            'attempt_count' => 'integer',
            'claimed_until' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'next_attempt_at' => 'immutable_datetime',
            'uncertain_until' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'terminal_at' => 'immutable_datetime',
            'terminal_handled_at' => 'immutable_datetime',
            'terminal_blocks_successors' => 'boolean',
        ];
    }

    #[Scope]
    protected function readyToSend(Builder $query, CarbonInterface $now, int $maxAttempts): void
    {
        $query->whereNull('terminal_at')->where('attempt_count', '<', $maxAttempts)
            ->where(fn (Builder $states) => $states->where('state', WhatsAppDeliveryState::Pending)
                ->orWhere(fn (Builder $retry) => $retry->where('state', WhatsAppDeliveryState::Failed)
                    ->where('next_attempt_at', '<=', $now)));
    }

    public function inboundEvent(): BelongsTo
    {
        return $this->belongsTo(WhatsAppInboundEvent::class);
    }
}
