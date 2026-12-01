<?php

$configuredMap = env('WHATSAPP_BUSINESS_PHONE_NUMBER_MAP', '{}');
$phoneNumberMap = is_string($configuredMap) ? json_decode($configuredMap) : null;

return [
    'inbound_token' => env('N8N_TO_LARAVEL_TOKEN'),
    'outbound_token' => env('LARAVEL_TO_N8N_TOKEN'),
    'outbound_url' => env('N8N_WHATSAPP_SEND_URL'),
    'business_phone_number_map' => is_object($phoneNumberMap) ? (array) $phoneNumberMap : [],
];
