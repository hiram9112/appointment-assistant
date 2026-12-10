<?php

namespace App\Application\Appointment;

use App\Application\WhatsApp\WhatsAppDeliveryReady;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Models\AppointmentAudit;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\WhatsAppMessageDelivery;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

final class RecordProfessionalNotifications
{
    private const TemplateLanguage = 'es';

    /** Called with the persisted audit inside the authoritative Appointment transaction. */
    public function handle(Business $business, AppointmentAudit $audit): void
    {
        $before = $audit->before_state;
        $after = $audit->after_state;
        $reassigned = $audit->action === 'rescheduled' && $before['professional_id'] !== $after['professional_id'];

        $template = match ($audit->action) {
            'created' => 'professional_appointment_created',
            'cancelled' => 'professional_appointment_cancelled',
            'rescheduled' => $reassigned ? 'professional_appointment_created' : 'professional_appointment_rescheduled',
            default => null,
        };
        if ($template === null || ($audit->action === 'rescheduled' && ! $reassigned
            && $before['starts_at'] === $after['starts_at'] && $before['ends_at'] === $after['ends_at'])) {
            return;
        }

        $customer = Customer::query()->select('first_name', 'last_name')->findOrFail($after['customer_id']);
        $commonParameters = [
            $customer->first_name.' '.$customer->last_name,
            $business->services()->findOrFail($after['service_id'])->name,
        ];
        $timezone = new DateTimeZone($business->timezone);
        $sender = $this->sender($business->id);

        if ($reassigned) {
            $this->persist($business, $audit, $before['professional_id'], $sender, 'professional_appointment_unassigned', [
                ...$commonParameters, ...$this->slot($before, $timezone),
            ]);
        }

        $previousSlot = $template === 'professional_appointment_rescheduled' ? $this->slot($before, $timezone) : [];
        $this->persist($business, $audit, $after['professional_id'], $sender, $template, [
            ...$commonParameters, ...$previousSlot, ...$this->slot($after, $timezone),
        ]);
    }

    /**
     * @param  array{starts_at: string, ends_at: string}  $snapshot
     * @return array{string, string}
     */
    private function slot(array $snapshot, DateTimeZone $timezone): array
    {
        $start = (new DateTimeImmutable($snapshot['starts_at']))->setTimezone($timezone);
        $end = (new DateTimeImmutable($snapshot['ends_at']))->setTimezone($timezone);

        return [$start->format('d/m/Y'), $start->format('H:i').'–'.$end->format('H:i')];
    }

    /** @return array{phone_number_id: ?string, reason: ?string} */
    private function sender(int $businessId): array
    {
        $senderMap = config('whatsapp.business_phone_number_map');
        $selections = config('whatsapp.professional_notifications.senders');
        if ($selections === null) {
            return ['phone_number_id' => null, 'reason' => 'invalid_sender'];
        }
        if (array_key_exists($businessId, $selections)) {
            $selected = $selections[$businessId];
            if (! is_string($selected) || ($senderMap[$selected] ?? null) !== $businessId) {
                return ['phone_number_id' => null, 'reason' => 'invalid_sender'];
            }
        } else {
            $registered = array_keys($senderMap, $businessId, strict: true);
            if (count($registered) !== 1) {
                return ['phone_number_id' => null, 'reason' => $registered === [] ? 'missing_sender' : 'ambiguous_sender'];
            }
            $selected = (string) $registered[0];
        }

        return preg_match('/\A[0-9]{1,255}\z/', $selected) === 1
            ? ['phone_number_id' => $selected, 'reason' => null]
            : ['phone_number_id' => null, 'reason' => 'invalid_sender'];
    }

    /**
     * @param  array{phone_number_id: ?string, reason: ?string}  $sender
     * @param  list<string>  $parameters
     */
    private function persist(Business $business, AppointmentAudit $audit, int $professionalId, array $sender, string $template, array $parameters): void
    {
        $phone = $business->professionals()->whereKey($professionalId)->value('notification_phone');
        $recipient = Professional::isValidNotificationPhone($phone) ? $phone : null;
        $failure = $recipient === null ? ($phone === null ? 'missing_recipient' : 'invalid_recipient') : $sender['reason'];

        $delivery = new WhatsAppMessageDelivery([
            'source' => WhatsAppMessageDelivery::ProfessionalSource,
            'appointment_audit_id' => $audit->id,
            'professional_id' => $professionalId,
            'phone_number_id' => $sender['phone_number_id'],
            'recipient_phone' => $recipient,
            'template_name' => $template,
            'template_language' => self::TemplateLanguage,
            'template_parameters' => $parameters,
        ]);
        if ($failure !== null) {
            $delivery->state = WhatsAppDeliveryState::Failed;
            $delivery->terminal_reason = $failure;
            $delivery->terminal_at = now();
        }
        if (! $delivery->save()) {
            throw new LogicException('The Professional notification could not be persisted.');
        }
        if ($failure === null) {
            WhatsAppDeliveryReady::afterCommit($delivery->id);
        }
    }
}
