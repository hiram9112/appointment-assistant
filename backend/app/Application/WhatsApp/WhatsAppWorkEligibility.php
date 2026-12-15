<?php

namespace App\Application\WhatsApp;

use App\Application\Conversation\AiTurnState;
use App\Application\Customer\NormalizeCustomerPhone;
use App\Jobs\ProcessConversationTurn;
use App\Models\Appointment;
use App\Models\AppointmentAudit;
use App\Models\Conversation;
use App\Models\WhatsAppInboundEvent;
use App\Models\WhatsAppMessageDelivery;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class WhatsAppWorkEligibility
{
    public function __construct(private NormalizeCustomerPhone $phones) {}

    /** The caller holds the participant lock and is about to authorize a claim or one of its writes. */
    public function canProcess(Conversation $conversation, int $inboundId): bool
    {
        $event = WhatsAppInboundEvent::query()->find($inboundId);
        if ($event !== null) {
            WhatsAppChannelSuspension::lockForWork($event->phone_number_id);
        }

        return $this->eligibleTurns(DB::table('conversations')
            ->join('conversation_messages as inbound', 'inbound.conversation_id', '=', 'conversations.id')
            ->where('conversations.id', $conversation->id)->where('inbound.id', $inboundId))->exists();
    }

    /** Apply the transport barrier to a query over conversations and their inbound messages. */
    public function eligibleTurns(Builder $query): Builder
    {
        return $query->whereNull('conversations.interrupted_at')
            ->leftJoin('whatsapp_inbound_events as routing', 'routing.id', '=', 'inbound.id')
            ->where(fn (Builder $channels) => $channels->where('conversations.channel', '!=', 'whatsapp')
                ->orWhere(fn (Builder $whatsapp) => $this->withoutDeliveryBarrier(
                    $whatsapp, 'conversations.business_id', 'conversations.sender_identity', 'inbound.id', 'routing.phone_number_id',
                )));
    }

    public function eligibleDeliveries(EloquentBuilder $query, CarbonInterface $now): EloquentBuilder
    {
        return $query->where(function (EloquentBuilder $sources) use ($now): void {
            $sources->where($this->eligibleReactiveDeliveries(...));
            if (config('whatsapp.professional_notifications.enabled')) {
                $sources->orWhere($this->eligibleProfessionalDeliveries(...));
            }
            if (config('whatsapp.customer_reminders.enabled')) {
                $sources->orWhere(fn (EloquentBuilder $reminder) => $this->eligibleReminderDeliveries($reminder, $now));
            }
        });
    }

    /** Check the immutable revision and routing snapshots against the locked Appointment. */
    public function reminderInvalidationReason(WhatsAppMessageDelivery $delivery, Appointment $appointment): ?string
    {
        $revision = AppointmentAudit::query()->where('appointment_id', $appointment->id)
            ->where(fn (EloquentBuilder $audits) => $audits->where('action', 'created')
                ->orWhere(fn (EloquentBuilder $reschedule) => $reschedule->where('action', 'rescheduled')->whereRaw(<<<'SQL'
                    (before_state->>'starts_at', before_state->>'ends_at', before_state->>'professional_id')
                    IS DISTINCT FROM
                    (after_state->>'starts_at', after_state->>'ends_at', after_state->>'professional_id')
                    SQL)))
            ->orderByDesc('id')->first(['id', 'after_state']);
        $slot = $revision?->after_state;
        if ($revision?->id !== $delivery->appointment_audit_id
            || ($slot['customer_id'] ?? null) !== $appointment->customer_id
            || ($slot['service_id'] ?? null) !== $appointment->service_id
            || ($slot['professional_id'] ?? null) !== $appointment->professional_id
            || ($slot['starts_at'] ?? null) !== $appointment->starts_at->utc()->toJSON()
            || ($slot['ends_at'] ?? null) !== $appointment->ends_at->utc()->toJSON()) {
            return 'appointment_schedule_changed';
        }

        $business = $appointment->service->business;
        if (ProactiveWhatsAppSender::forBusiness($business->id)['phone_number_id'] !== $delivery->phone_number_id) {
            return 'reminder_sender_changed';
        }
        if ($this->phones->handle($appointment->customer->phone, $business->country_code) !== $delivery->recipient_phone) {
            return 'reminder_recipient_changed';
        }

        return null;
    }

    private function eligibleReminderDeliveries(EloquentBuilder $query, CarbonInterface $now): EloquentBuilder
    {
        return $query->where('source', WhatsAppMessageDelivery::CustomerReminderSource)
            ->where('scheduled_at', '<=', $now)
            ->whereHas('appointmentAudit.appointment', fn (EloquentBuilder $appointment) => $appointment
                ->where('status', 'confirmed')->where('starts_at', '>', $now))
            ->whereNotExists(fn (Builder $suspension) => $suspension->from('whatsapp_channel_suspensions')
                ->whereColumn('phone_number_id', 'whatsapp_message_deliveries.phone_number_id'));
    }

    private function eligibleProfessionalDeliveries(EloquentBuilder $query): EloquentBuilder
    {
        return $query->where('source', WhatsAppMessageDelivery::ProfessionalSource)
            ->whereNotExists(fn (Builder $suspension) => $suspension->from('whatsapp_channel_suspensions')
                ->whereColumn('phone_number_id', 'whatsapp_message_deliveries.phone_number_id'))
            // Appointment mutations serialize audit insertion and commit it with the delivery obligations.
            ->whereHas('appointmentAudit', fn (EloquentBuilder $audit) => $audit
                ->whereNotExists(fn (Builder $blocking) => $blocking->from('appointment_audits as preceding_audits')
                    ->join('whatsapp_message_deliveries as preceding_deliveries', 'preceding_deliveries.appointment_audit_id', '=', 'preceding_audits.id')
                    ->whereColumn('preceding_audits.appointment_id', 'appointment_audits.appointment_id')
                    ->whereColumn('preceding_audits.id', '<', 'appointment_audits.id')
                    ->whereColumn('preceding_deliveries.professional_id', 'whatsapp_message_deliveries.professional_id')
                    ->whereNull('preceding_deliveries.terminal_at')
                    ->whereNotIn('preceding_deliveries.state', [WhatsAppDeliveryState::Accepted, WhatsAppDeliveryState::Delivered])));
    }

    private function eligibleReactiveDeliveries(EloquentBuilder $query): EloquentBuilder
    {
        return $query->reactive()->whereHas('inboundEvent', fn (EloquentBuilder $inbound) => $this->withoutDeliveryBarrier(
            $inbound, 'whatsapp_inbound_events.business_id', 'whatsapp_inbound_events.sender_id',
            'whatsapp_inbound_events.id', 'whatsapp_inbound_events.phone_number_id',
        )->whereNotExists(fn (Builder $turns) => $turns->from('ai_turns')
            ->join('conversation_messages as earlier', 'earlier.id', '=', 'ai_turns.inbound_message_id')
            ->join('conversations', 'conversations.id', '=', 'earlier.conversation_id')
            ->where('conversations.channel', 'whatsapp')
            ->whereColumn('conversations.business_id', 'whatsapp_inbound_events.business_id')
            ->whereColumn('conversations.sender_identity', 'whatsapp_inbound_events.sender_id')
            ->whereColumn('earlier.id', '<', 'whatsapp_inbound_events.id')
            ->whereIn('ai_turns.state', AiTurnState::unfinished())
            ->whereNull('conversations.interrupted_at')
            ->whereNotExists($this->newerConversation(...))));
    }

    public function newerConversation(Builder $query): Builder
    {
        return $query->from('conversations as newer')
            ->whereColumn('newer.business_id', 'conversations.business_id')
            ->whereColumn('newer.channel', 'conversations.channel')
            ->whereColumn('newer.sender_identity', 'conversations.sender_identity')
            ->whereRaw('(newer.last_activity_at, newer.id) > (conversations.last_activity_at, conversations.id)');
    }

    public function releaseAfterCommit(int $businessId, string $senderId): void
    {
        DB::afterCommit(function () use ($businessId, $senderId): void {
            try {
                $deliveryId = $this->eligibleReactiveDeliveries(WhatsAppMessageDelivery::query()
                    ->readyToSend(now(), (int) config('whatsapp.delivery.max_attempts'))
                    ->whereHas('inboundEvent', fn (EloquentBuilder $inbound) => $inbound
                        ->where('business_id', $businessId)->where('sender_id', $senderId)))
                    ->orderBy('inbound_event_id')->value('id');
                if ($deliveryId !== null) {
                    WhatsAppDeliveryReady::dispatch($deliveryId);
                }

                $turn = $this->eligibleTurns(DB::table('ai_turns')
                    ->join('conversation_messages as inbound', 'inbound.id', '=', 'ai_turns.inbound_message_id')
                    ->join('conversations', 'conversations.id', '=', 'inbound.conversation_id')
                    ->where('conversations.business_id', $businessId)->where('conversations.channel', 'whatsapp')
                    ->where('conversations.sender_identity', $senderId)
                    ->whereIn('ai_turns.state', AiTurnState::unfinished())
                    ->whereNotExists($this->newerConversation(...)))
                    ->orderBy('inbound.id')->first(['inbound.conversation_id', 'ai_turns.next_attempt_at', 'ai_turns.claimed_until']);
                if ($turn !== null && ($turn->next_attempt_at === null || now()->gte($turn->next_attempt_at))
                    && ($turn->claimed_until === null || now()->gte($turn->claimed_until))) {
                    ProcessConversationTurn::enqueue($turn->conversation_id);
                }
            } catch (Throwable $exception) {
                Log::warning('WhatsApp continuation could not be dispatched.', ['exception_class' => $exception::class]);
            }
        });
    }

    private function withoutDeliveryBarrier(
        Builder|EloquentBuilder $query, string $business, string $participant, string $order, string $phoneNumber,
    ): Builder|EloquentBuilder {
        return $query->whereNotExists(fn (Builder $suspension) => $suspension->from('whatsapp_channel_suspensions')
            ->whereColumn('phone_number_id', $phoneNumber))
            ->whereNotExists(fn (Builder $blocking) => $blocking->from('whatsapp_inbound_events as preceding')
                ->join('whatsapp_message_deliveries as delivery', 'delivery.inbound_event_id', '=', 'preceding.id')
                ->whereColumn('preceding.business_id', $business)->whereColumn('preceding.sender_id', $participant)
                ->where(fn (Builder $barrier) => $barrier
                    ->where(fn (Builder $terminal) => $terminal->whereNotNull('delivery.terminal_at')->whereNull('delivery.terminal_handled_at'))
                    ->orWhere(fn (Builder $unresolved) => $unresolved->whereColumn('preceding.id', '<', $order)
                        ->whereNull('delivery.terminal_at')
                        ->whereNotIn('delivery.state', [WhatsAppDeliveryState::Accepted, WhatsAppDeliveryState::Delivered]))));
    }
}
