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
    public const ReactiveSource = 'reactive';

    public const ProfessionalSource = 'professional';

    public const CustomerReminderSource = 'customer_reminder';

    protected $table = 'whatsapp_message_deliveries';

    protected $attributes = ['source' => self::ReactiveSource, 'state' => 'pending', 'attempt_count' => 0];

    protected $fillable = [
        'source', 'inbound_event_id', 'ai_turn_id', 'assistant_message_id', 'content',
        'appointment_audit_id', 'professional_id', 'phone_number_id', 'recipient_phone',
        'template_name', 'template_language', 'template_parameters', 'scheduled_at',
    ];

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
            'template_parameters' => 'array',
            'scheduled_at' => 'immutable_datetime',
        ];
    }

    #[Scope]
    protected function reactive(Builder $query): void
    {
        $query->where('source', self::ReactiveSource);
    }

    #[Scope]
    protected function readyToSend(Builder $query, CarbonInterface $now, int $maxAttempts): void
    {
        $query->where('source', '<>', self::CustomerReminderSource)
            ->whereNull('terminal_at')->where('attempt_count', '<', $maxAttempts)
            ->where(fn (Builder $states) => $states->where('state', WhatsAppDeliveryState::Pending)
                ->orWhere(fn (Builder $retry) => $retry->where('state', WhatsAppDeliveryState::Failed)
                    ->where('next_attempt_at', '<=', $now)));
    }

    public function senderPhoneNumberId(): ?string
    {
        return $this->source === self::ReactiveSource ? $this->inboundEvent->phone_number_id : $this->phone_number_id;
    }

    public function inboundEvent(): BelongsTo
    {
        return $this->belongsTo(WhatsAppInboundEvent::class);
    }

    public function appointmentAudit(): BelongsTo
    {
        return $this->belongsTo(AppointmentAudit::class);
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class);
    }
}
