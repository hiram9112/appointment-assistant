<?php

$configuredMap = env('WHATSAPP_BUSINESS_PHONE_NUMBER_MAP', '{}');
$phoneNumberMap = is_string($configuredMap) ? json_decode($configuredMap) : null;

return [
    'inbound_token' => env('N8N_TO_LARAVEL_TOKEN'),
    'business_phone_number_map' => is_object($phoneNumberMap) ? (array) $phoneNumberMap : [],
];
