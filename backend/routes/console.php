<?php

use App\Application\Appointment\AppointmentCalendarSyncState;
use App\Application\Appointment\InitializeAppointmentCalendarSyncs;
use App\Application\Appointment\ReconcileAppointmentCalendarSyncs;
use App\Application\Appointment\SynchronizeAppointmentCalendar;
use App\Application\Conversation\ReconcileConversationTurns;
use App\Application\WhatsApp\ReconcileWhatsAppDeliveries;
use App\Application\WhatsApp\WhatsAppChannelSuspension;
use App\Models\AppointmentCalendarSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::call(ReconcileConversationTurns::class)
    ->name('conversation:reconcile')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::call(ReconcileWhatsAppDeliveries::class)
    ->name('whatsapp:delivery:reconcile')
    ->everyThirtySeconds()
    ->withoutOverlapping(5);

Schedule::call(ReconcileAppointmentCalendarSyncs::class)
    ->name('calendar:sync:scan')
    ->everyMinute()
    ->withoutOverlapping(5);

Artisan::command(
    'calendar:sync:initialize {--dry-run : Report without creating sync records}
    {--after-id=0 : Start after this Appointment ID} {--limit=100 : Maximum Appointments to inspect (1-1000)}',
    function (InitializeAppointmentCalendarSyncs $initialize): int {
        $afterId = filter_var($this->option('after-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($afterId === false || $limit === false) {
            $this->error('Provide a non-negative --after-id and a --limit from 1 to 1000.');

            return Command::INVALID;
        }

        $results = $initialize->handle($afterId, $limit, (bool) $this->option('dry-run'));
        foreach ($results as $id => $result) {
            $this->line("Appointment {$id}: {$result}");
        }
        $this->info('Appointments inspected: '.count($results).'.');
        if (count($results) === $limit) {
            $this->line('Continue with --after-id='.array_key_last($results).'.');
        }

        return Command::SUCCESS;
    },
)->purpose('Initialize Calendar synchronization for a bounded page of future confirmed Appointments');

Artisan::command('calendar:sync:reconcile {appointment_id}', function (SynchronizeAppointmentCalendar $synchronize, string $appointment_id): int {
    $appointmentId = filter_var($appointment_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($appointmentId === false) {
        $this->error('Provide a positive Appointment ID.');

        return Command::INVALID;
    }

    $sync = AppointmentCalendarSync::query()->where('appointment_id', $appointmentId)->first();
    if ($sync === null || ! $synchronize->isEnabled()) {
        $this->error($sync === null
            ? 'No Calendar synchronization record exists for this Appointment.'
            : 'Calendar synchronization is disabled or not configured. Check the transport and worker timing settings.');

        return Command::FAILURE;
    }

    $synchronize->handle($sync->id, reconcile: true);
    $sync->refresh();
    $this->line("Appointment {$appointmentId}, sync {$sync->id}, revision {$sync->desired_audit_id}: {$sync->state->value}; attempts: {$sync->attempt_count}.");
    if ($sync->state === AppointmentCalendarSyncState::Syncing) {
        $this->warn('Another execution owns the synchronization claim.');
    }
    if ($sync->last_error !== null) {
        $this->warn("Last failure: {$sync->last_error}.");
    }
    if ($sync->next_attempt_at?->isFuture()) {
        $this->line("Revision backoff until: {$sync->next_attempt_at->toAtomString()}.");
    }
    if ($sync->provider_retry_until?->isFuture()) {
        $this->line("Provider retry delay until: {$sync->provider_retry_until->toAtomString()}.");
    }

    return $sync->state === AppointmentCalendarSyncState::Synced ? Command::SUCCESS : Command::FAILURE;
})->purpose('Retry or reconcile Calendar synchronization for one Appointment');

Artisan::command('whatsapp:resume {phone_number_id}', function (WhatsAppChannelSuspension $suspension, string $phone_number_id): void {
    if ($suspension->resume($phone_number_id)) {
        $this->info('WhatsApp integration resumed. Scheduled reconciliation will recover eligible work.');
    } else {
        $this->info('No WhatsApp suspension exists for that phone number identifier.');
    }
})->purpose('Resume a WhatsApp integration after repairing its provider configuration');
