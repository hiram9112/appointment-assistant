<?php

namespace App\Providers;

use App\Application\Appointment\AppointmentCalendarSyncReady;
use App\Application\Appointment\CalendarSyncTransport;
use App\Application\Appointment\DisabledCalendarSyncTransport;
use App\Application\Appointment\SynchronizeAppointmentCalendar;
use App\Application\Availability\AppointmentOccupancy;
use App\Application\Availability\PostgresAppointmentOccupancy;
use App\Application\WhatsApp\N8nWhatsAppTransport;
use App\Application\WhatsApp\WhatsAppDeliveryReady;
use App\Application\WhatsApp\WhatsAppTransport;
use App\Jobs\SendWhatsAppMessage;
use App\Jobs\SyncAppointmentCalendar;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AppointmentOccupancy::class, PostgresAppointmentOccupancy::class);
        $this->app->bind(WhatsAppTransport::class, N8nWhatsAppTransport::class);
        $this->app->bind(CalendarSyncTransport::class, DisabledCalendarSyncTransport::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(WhatsAppDeliveryReady::class, static function (WhatsAppDeliveryReady $event): void {
            Bus::dispatch(new SendWhatsAppMessage($event->deliveryId));
        });

        Event::listen(AppointmentCalendarSyncReady::class, static function (AppointmentCalendarSyncReady $event): void {
            if (app(SynchronizeAppointmentCalendar::class)->isEnabled()) {
                Bus::dispatch(new SyncAppointmentCalendar($event->syncId));
            }
        });
    }
}
