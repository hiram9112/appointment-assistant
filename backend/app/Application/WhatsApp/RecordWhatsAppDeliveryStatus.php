<?php

namespace App\Application\WhatsApp;

use App\Models\WhatsAppInboundEvent;
use App\Models\WhatsAppMessageDelivery;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

final class RecordWhatsAppDeliveryStatus
{
    public function __construct(
        private WhatsAppDeliveryLifecycle $lifecycle,
        private WhatsAppChannelSuspension $suspension,
    ) {}

    /** @param array{phone_number_id: string, attempt_id?: ?string, provider_message_id: string, status: string, provider_error_code?: ?string} $event */
    public function handle(array $event): ?string
    {
        $phoneNumberId = $event['phone_number_id'];
        $providerMessageId = $event['provider_message_id'];
        $attemptId = strtolower($event['attempt_id'] ?? '');
        $candidates = ($attemptId !== ''
            ? WhatsAppMessageDelivery::query()->where('attempt_id', $attemptId)
            : $this->withProviderReference($phoneNumberId, $providerMessageId))
            ->limit(2)->get();

        if ($candidates->isEmpty()) {
            return 'unknown_reference';
        }
        if ($candidates->count() !== 1) {
            return 'conflicting_reference';
        }

        return $this->lifecycle->updateUnderLock($candidates->first(), function (WhatsAppMessageDelivery $delivery) use (
            $event, $phoneNumberId, $providerMessageId, $attemptId
        ): ?string {
            if ($delivery->senderPhoneNumberId() !== $phoneNumberId
                || ($attemptId !== '' && $delivery->attempt_id !== $attemptId)
                || ($attemptId === '' && $delivery->provider_message_id !== $providerMessageId)) {
                return 'conflicting_reference';
            }

            return $this->applyEvidence($delivery, $providerMessageId, $event['status'], now(), $event['provider_error_code'] ?? null)
                ? null : 'conflicting_reference';
        });
    }

    /** Apply provider evidence with the delivery row locked (and the participant lock for reactive replies). */
    public function applyEvidence(
        WhatsAppMessageDelivery $delivery,
        string $providerMessageId,
        string $status,
        CarbonInterface $now,
        ?string $code = null,
    ): bool {
        if ($delivery->provider_message_id !== null && $delivery->provider_message_id !== $providerMessageId) {
            return false;
        }

        $phoneNumberId = $delivery->senderPhoneNumberId();
        // Serialize provider reference bindings across delivery sources for this sender.
        DB::select("select pg_advisory_xact_lock(hashtext('whatsapp_delivery_provider_reference'), hashtext(?))", [
            json_encode([$phoneNumberId, $providerMessageId], JSON_THROW_ON_ERROR),
        ]);
        if ($this->withProviderReference($phoneNumberId, $providerMessageId)->whereKeyNot($delivery->id)->exists()) {
            return false;
        }

        if ($delivery->state === WhatsAppDeliveryState::Delivered
            || ($status === 'sent' && $delivery->accepted_at !== null)) {
            return true;
        }

        if ($delivery->state === WhatsAppDeliveryState::Uncertain) {
            $this->lifecycle->expireDueState($delivery, $now);
        }
        $delivery->provider_message_id = $providerMessageId;
        $delivery->claimed_until = null;
        $delivery->next_attempt_at = null;
        $delivery->uncertain_until = null;

        if ($status === 'failed') {
            if ($delivery->terminal_at === null) {
                $this->suspension->suspendForFailure($delivery, $code);
            }
            if ($delivery->state !== WhatsAppDeliveryState::Failed || $delivery->accepted_at === null
                || $delivery->provider_error_code === null) {
                $delivery->provider_error_code = $code;
            }
            $delivery->state = WhatsAppDeliveryState::Failed;
            $this->lifecycle->markTerminal($delivery, 'provider_delivery_failed', $now);
        } else {
            if ($delivery->source === WhatsAppMessageDelivery::ReactiveSource
                && $delivery->accepted_at === null && $delivery->terminal_at === null) {
                $this->associateWaitingConversation($delivery->inboundEvent);
            }
            $delivery->state = $status === 'sent' ? WhatsAppDeliveryState::Accepted : WhatsAppDeliveryState::Delivered;
            if ($delivery->state === WhatsAppDeliveryState::Delivered) {
                $delivery->delivered_at = $now;
                if ($delivery->source === WhatsAppMessageDelivery::ReactiveSource) {
                    $delivery->delivery_evidence_order = WhatsAppInboundEvent::nextParticipantOrder();
                }
            }
            if ($delivery->terminal_at === null) {
                $delivery->provider_error_code = null;
            }
        }
        $delivery->accepted_at ??= $now;

        return true;
    }

    /** A standalone unsupported reply and any text already waiting behind it share a Conversation. */
    private function associateWaitingConversation(WhatsAppInboundEvent $event): void
    {
        if ($event->inbound_message_id !== null || $event->conversation_id !== null) {
            return;
        }

        $conversationId = WhatsAppInboundEvent::query()->where('business_id', $event->business_id)
            ->where('sender_id', $event->sender_id)->where('id', '>', $event->id)
            ->whereNotNull('inbound_message_id')->orderBy('id')->value('conversation_id');
        if ($conversationId !== null && ! $event->update(['conversation_id' => $conversationId])) {
            throw new LogicException('The WhatsApp reply could not be associated with its waiting Conversation.');
        }
    }

    private function withProviderReference(string $phoneNumberId, string $providerMessageId): Builder
    {
        return WhatsAppMessageDelivery::query()->where('provider_message_id', $providerMessageId)
            ->where(fn (Builder $sender) => $sender->where('phone_number_id', $phoneNumberId)
                ->orWhere(fn (Builder $reactive) => $reactive->whereRelation('inboundEvent', 'phone_number_id', $phoneNumberId)));
    }
}
