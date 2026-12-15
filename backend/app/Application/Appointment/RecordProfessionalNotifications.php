<?php

namespace App\Application\Appointment;

use App\Application\WhatsApp\ProactiveWhatsAppSender;
use App\Application\WhatsApp\WhatsAppDeliveryReady;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Models\AppointmentAudit;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\WhatsAppMessageDelivery;
use DateTimeZone;
use LogicException;

final class RecordProfessionalNotifications
{
    private const TemplateLanguage = 'es_ES';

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
        $sender = ProactiveWhatsAppSender::forBusiness($business->id);

        if ($reassigned) {
            $this->persist($business, $audit, $before['professional_id'], $sender, 'professional_appointment_unassigned', [
                ...$commonParameters, ...AppointmentTemplateSlot::format($before, $timezone),
            ]);
        }

        $previousSlot = $template === 'professional_appointment_rescheduled' ? AppointmentTemplateSlot::format($before, $timezone) : [];
        $this->persist($business, $audit, $after['professional_id'], $sender, $template, [
            ...$commonParameters, ...$previousSlot, ...AppointmentTemplateSlot::format($after, $timezone),
        ]);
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
