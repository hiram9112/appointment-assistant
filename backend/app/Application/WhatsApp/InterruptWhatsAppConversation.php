<?php

namespace App\Application\WhatsApp;

use App\Application\Conversation\AiTurnFailureReason;
use App\Application\Conversation\AiTurnState;
use App\Application\Conversation\AppointmentProposals;
use App\Application\Conversation\ConversationParticipantLock;
use App\Models\AiTurn;
use App\Models\Conversation;
use App\Models\WhatsAppInboundEvent;
use App\Models\WhatsAppMessageDelivery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

final class InterruptWhatsAppConversation
{
    public function __construct(
        private ConversationParticipantLock $participantLock,
        private WhatsAppWorkEligibility $eligibility,
    ) {}

    /** The terminal marker already blocks the participant until this transaction commits. */
    public function handle(WhatsAppMessageDelivery $candidate): void
    {
        try {
            $event = $candidate->inboundEvent;
            DB::transaction(function () use ($candidate, $event): void {
                $this->participantLock->acquire($event->business_id, 'whatsapp', $event->sender_id);
                $delivery = WhatsAppMessageDelivery::query()->lockForUpdate()->findOrFail($candidate->id);
                if ($delivery->terminal_at === null || $delivery->terminal_handled_at !== null) {
                    return;
                }
                $event = $delivery->inboundEvent;

                $participantEvents = WhatsAppInboundEvent::query()->where('business_id', $event->business_id)
                    ->where('sender_id', $event->sender_id);
                $conversationIds = $event->conversation_id === null ? [] : [$event->conversation_id];
                if ($delivery->terminal_blocks_successors) {
                    // This reply never released the barrier; already accepted successors still depend on it.
                    $conversationIds = (clone $participantEvents)->where('id', '>', $event->id)
                        ->whereNotNull('conversation_id')->distinct()->pluck('conversation_id')->merge($conversationIds)->unique()->all();
                }

                $now = now();
                Conversation::query()->whereKey($conversationIds)->whereNull('interrupted_at')->update(['interrupted_at' => $now]);
                AppointmentProposals::invalidateUnexecuted($conversationIds);
                AiTurn::query()->whereIn('state', AiTurnState::unfinished())->whereHas('inboundMessage', fn (Builder $message) => $message
                    ->whereIn('conversation_id', $conversationIds))->update([
                        'state' => AiTurnState::ClosedWithoutResponse,
                        'terminal_at' => $now,
                        'terminal_reason' => AiTurnFailureReason::UnresolvedFailure,
                        'claim_token' => null,
                        'claimed_until' => null,
                        'next_attempt_at' => null,
                    ]);

                $dependents = $participantEvents->where(fn (Builder $affected) => $affected
                    ->whereIn('conversation_id', $conversationIds)
                    ->when($delivery->terminal_blocks_successors, fn (Builder $query) => $query->orWhere('id', '>', $event->id)));
                WhatsAppMessageDelivery::query()->whereIn('inbound_event_id', $dependents->select('id'))
                    ->whereNull('terminal_at')->whereNotIn('state', [WhatsAppDeliveryState::Accepted, WhatsAppDeliveryState::Delivered])
                    ->update([
                        'state' => DB::raw("CASE WHEN state IN ('sending', 'uncertain') THEN 'uncertain' ELSE 'failed' END"),
                        'claimed_until' => null, 'next_attempt_at' => null, 'uncertain_until' => null,
                        'terminal_at' => $now, 'terminal_reason' => 'conversation_interrupted', 'terminal_handled_at' => $now,
                    ]);

                $delivery->terminal_handled_at = $now;
                if (! $delivery->save()) {
                    throw new LogicException('The WhatsApp interruption could not be persisted.');
                }
                $this->eligibility->releaseAfterCommit($event->business_id, $event->sender_id);
            });
        } catch (Throwable $exception) {
            Log::warning('WhatsApp terminal interruption is still pending.', [
                'delivery_id' => $candidate->id,
                'exception_class' => $exception::class,
            ]);
        }
    }
}
