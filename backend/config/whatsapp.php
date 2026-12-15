<?php

$configuredMap = env('WHATSAPP_BUSINESS_PHONE_NUMBER_MAP', '{}');
$phoneNumberMap = is_string($configuredMap) ? json_decode($configuredMap) : null;
$configuredNotificationSenders = env('WHATSAPP_PROFESSIONAL_NOTIFICATION_SENDERS', '{}');
$notificationSenders = is_string($configuredNotificationSenders) ? json_decode($configuredNotificationSenders) : null;

$positiveInteger = static fn (mixed $value): int|false => is_int($value) || is_string($value)
    ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
$configuredDelays = env('WHATSAPP_DELIVERY_RETRY_DELAYS_SECONDS', '30,120');
$retryDelays = is_string($configuredDelays) ? array_map($positiveInteger, explode(',', $configuredDelays)) : [];

return [
    'inbound_token' => env('N8N_TO_LARAVEL_TOKEN'),
    'outbound_token' => env('LARAVEL_TO_N8N_TOKEN'),
    'outbound_url' => env('N8N_WHATSAPP_SEND_URL'),
    'business_phone_number_map' => is_object($phoneNumberMap) ? (array) $phoneNumberMap : [],
    'professional_notifications' => [
        'enabled' => env('WHATSAPP_PROFESSIONAL_NOTIFICATIONS_ENABLED', false) === true,
        'senders' => is_object($notificationSenders) ? (array) $notificationSenders : null,
    ],
    'customer_reminders' => [
        'enabled' => env('WHATSAPP_CUSTOMER_REMINDERS_ENABLED', false) === true,
    ],
    'delivery' => [
        'max_attempts' => $positiveInteger(env('WHATSAPP_DELIVERY_MAX_ATTEMPTS')) ?: 3,
        'retry_delays_seconds' => $retryDelays !== [] && ! in_array(false, $retryDelays, true) ? $retryDelays : [30, 120],
        'uncertainty_seconds' => $positiveInteger(env('WHATSAPP_DELIVERY_UNCERTAINTY_SECONDS')) ?: 180,
        'reconciliation_batch_size' => $positiveInteger(env('WHATSAPP_DELIVERY_RECONCILIATION_BATCH_SIZE')) ?: 100,
    ],
];
