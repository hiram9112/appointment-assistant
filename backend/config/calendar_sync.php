<?php

$positiveInteger = static fn (mixed $value): int|false => is_int($value) || is_string($value)
    ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
$configuredDelays = env('CALENDAR_SYNC_RETRY_DELAYS_SECONDS', '30,120');
$retryDelays = is_string($configuredDelays) ? array_map($positiveInteger, explode(',', $configuredDelays)) : [];

$url = env('N8N_GOOGLE_CALENDAR_SYNC_URL', '');
$token = env('LARAVEL_TO_N8N_CALENDAR_TOKEN', '');
$validUrl = is_string($url) && filter_var($url, FILTER_VALIDATE_URL) !== false
    && parse_url($url, PHP_URL_SCHEME) === 'https'
    && parse_url($url, PHP_URL_USER) === null
    && parse_url($url, PHP_URL_FRAGMENT) === null;
$validToken = is_string($token) && $token !== '' && preg_match('/[\x00-\x20\x7f]/', $token) === 0;

return [
    'enabled' => env('GOOGLE_CALENDAR_SYNC_ENABLED', false) === true && $validUrl && $validToken,
    'outbound_url' => $validUrl ? $url : '',
    'outbound_token' => $validToken ? $token : '',
    'max_attempts' => $positiveInteger(env('CALENDAR_SYNC_MAX_ATTEMPTS')) ?: 3,
    'retry_delays_seconds' => $retryDelays !== [] && ! in_array(false, $retryDelays, true) ? $retryDelays : [30, 120],
    'reconciliation_batch_size' => $positiveInteger(env('CALENDAR_SYNC_RECONCILIATION_BATCH_SIZE')) ?: 100,
    'claim_seconds' => $positiveInteger(env('CALENDAR_SYNC_CLAIM_SECONDS')) ?: 300,
];
