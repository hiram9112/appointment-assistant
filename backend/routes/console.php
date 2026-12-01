<?php

use App\Application\Conversation\ReconcileConversationTurns;
use App\Application\WhatsApp\ReconcileWhatsAppDeliveries;
use Illuminate\Support\Facades\Schedule;

Schedule::call(ReconcileConversationTurns::class)
    ->name('conversation:reconcile')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::call(ReconcileWhatsAppDeliveries::class)
    ->name('whatsapp:delivery:reconcile')
    ->everyThirtySeconds()
    ->withoutOverlapping(5);
