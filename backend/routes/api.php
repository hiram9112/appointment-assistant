<?php

use App\Http\Controllers\WhatsAppInboundController;
use App\Http\Controllers\WhatsAppStatusController;
use App\Http\Middleware\AuthenticateN8n;
use Illuminate\Support\Facades\Route;

Route::post('integrations/whatsapp/inbound', WhatsAppInboundController::class)
    ->middleware(AuthenticateN8n::class);
Route::post('integrations/whatsapp/status', WhatsAppStatusController::class)
    ->middleware(AuthenticateN8n::class);
