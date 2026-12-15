<?php

namespace App\Application\Appointment;

use App\Application\Customer\NormalizeCustomerPhone;
use App\Application\WhatsApp\ProactiveWhatsAppSender;
use App\Application\WhatsApp\WhatsAppDeliveryLifecycle;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Models\AppointmentAudit;
use App\Models\Business;
use App\Models\WhatsAppMessageDelivery;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

final class RecordCustomerReminders
{
    private const TemplateLanguage = 'es_ES';

    public function __construct(
        private NormalizeCustomerPhone $phones,
        private WhatsAppDeliveryLifecycle $lifecycle,
    ) {}

    /** Called with the persisted audit while the authoritative Appointment transaction holds the Appointment lock. */
    public function handle(Business $business, AppointmentAudit $audit, DateTimeImmutable $operationTime): void
    {
        if (in_array($audit->action, ['cancelled', 'completed', 'no_show'], true)) {
            $this->invalidate($audit);

            return;
        }

        if ($audit->action === 'rescheduled') {
            $before = $audit->before_state;
            $after = $audit->after_state;
            if ($before['starts_at'] === $after['starts_at']
                && $before['ends_at'] === $after['ends_at']
                && $before['professional_id'] === $after['professional_id']) {
                return;
            }
            $this->invalidate($audit);
        } elseif ($audit->action !== 'created') {
            return;
        }

        $this->schedule($business, $audit, $operationTime);
    }

    private function schedule(Business $business, AppointmentAudit $audit, DateTimeImmutable $operationTime): void
    {
        $after = $audit->after_state;
        $policy = Business::query()->select('customer_reminders_enabled', 'customer_reminder_minutes')
            ->findOrFail($business->id);
        $minutes = $policy->customer_reminder_minutes;
        if (! $policy->customer_reminders_enabled || $minutes === null || $minutes <= 0 || $after['status'] !== 'confirmed') {
            return;
        }

        $start = (new DateTimeImmutable($after['starts_at']))->setTimezone(new DateTimeZone('UTC'));
        $scheduledAt = $start->modify("-{$minutes} minutes");
        if ($start <= $operationTime || $scheduledAt < $operationTime) {
            return;
        }

        $appointment = $audit->appointment()->firstOrFail();
        $customer = $appointment->customer()->firstOrFail(['first_name', 'phone']);
        $recipient = $this->phones->handle($customer->phone, $business->country_code);
        if ($recipient === null) {
            return;
        }

        $service = $appointment->service()->firstOrFail(['name']);
        $professional = $appointment->professional()->firstOrFail(['display_name', 'first_name', 'last_name']);
        $sender = ProactiveWhatsAppSender::forBusiness($business->id);
        $delivery = new WhatsAppMessageDelivery([
            'source' => WhatsAppMessageDelivery::CustomerReminderSource,
            'appointment_audit_id' => $audit->id,
            'scheduled_at' => $scheduledAt,
            'phone_number_id' => $sender['phone_number_id'],
            'recipient_phone' => $recipient,
            'template_name' => 'customer_appointment_reminder',
            'template_language' => self::TemplateLanguage,
            'template_parameters' => [
                $customer->first_name,
                $service->name,
                $professional->display_name ?? $professional->first_name.' '.$professional->last_name,
                ...AppointmentTemplateSlot::format($after, new DateTimeZone($business->timezone)),
            ],
        ]);
        if ($sender['reason'] !== null) {
            $delivery->state = WhatsAppDeliveryState::Failed;
            $this->lifecycle->markTerminal($delivery, $sender['reason'], now());
        }
        if (! $delivery->save()) {
            throw new LogicException('The Customer reminder could not be persisted.');
        }
    }

    private function invalidate(AppointmentAudit $audit): void
    {
        $reminders = WhatsAppMessageDelivery::query()
            ->where('source', WhatsAppMessageDelivery::CustomerReminderSource)
            ->whereIn('appointment_audit_id', AppointmentAudit::query()->select('id')->where('appointment_id', $audit->appointment_id))
            ->whereNull('terminal_at')
            ->whereNotIn('state', [WhatsAppDeliveryState::Accepted, WhatsAppDeliveryState::Delivered])
            ->lockForUpdate()->get();

        foreach ($reminders as $reminder) {
            $this->lifecycle->markTerminal($reminder, 'appointment_'.$audit->action, now());
            if (! $reminder->save()) {
                throw new LogicException('The Customer reminder could not be invalidated.');
            }
        }
    }
}
