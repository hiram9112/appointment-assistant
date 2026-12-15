<?php

namespace Tests\Fixtures;

use App\Application\Appointment\AppendAppointmentAudit;
use App\Application\Appointment\RecordCustomerReminders;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\ChannelIdentity;
use App\Models\Customer;
use App\Models\Service;
use App\Models\WhatsAppMessageDelivery;
use Illuminate\Support\Facades\DB;

final class CustomerReminder
{
    public static function schedule(
        Business $business,
        ?Appointment $appointment = null,
        int $startsInMinutes = 10,
        int $leadMinutes = 10,
        string $sender = '100',
    ): WhatsAppMessageDelivery {
        $business->update(['customer_reminders_enabled' => true, 'customer_reminder_minutes' => $leadMinutes]);
        config([
            'whatsapp.business_phone_number_map' => [$sender => $business->id],
            'whatsapp.professional_notifications.senders' => [],
        ]);
        $appointment ??= Appointment::factory()
            ->for(Customer::factory()->has(ChannelIdentity::factory(), 'channelIdentities'))
            ->for(Service::factory()->for($business))
            ->create([
                'starts_at' => now()->addMinutes($startsInMinutes),
                'ends_at' => now()->addMinutes($startsInMinutes + 30),
            ]);
        $appointment->customer->update(['phone' => '612 345 678']);

        $audit = DB::transaction(function () use ($appointment, $business) {
            $locked = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);
            $audit = app(AppendAppointmentAudit::class)->created($locked, 'system', 'scheduler', 'internal');
            app(RecordCustomerReminders::class)->handle($business, $audit, now()->toDateTimeImmutable());

            return $audit;
        });

        return WhatsAppMessageDelivery::query()->where('source', WhatsAppMessageDelivery::CustomerReminderSource)
            ->where('appointment_audit_id', $audit->id)->sole();
    }
}
