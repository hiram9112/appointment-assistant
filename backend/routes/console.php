<?php

use App\Application\Conversation\ReconcileConversationTurns;
use App\Application\WhatsApp\ReconcileWhatsAppDeliveries;
use App\Application\WhatsApp\WhatsAppChannelSuspension;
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

Artisan::command('whatsapp:resume {phone_number_id}', function (WhatsAppChannelSuspension $suspension, string $phone_number_id): void {
    if ($suspension->resume($phone_number_id)) {
        $this->info('WhatsApp integration resumed. Scheduled reconciliation will recover eligible work.');
    } else {
        $this->info('No WhatsApp suspension exists for that phone number identifier.');
    }
})->purpose('Resume a WhatsApp integration after repairing its provider configuration');
