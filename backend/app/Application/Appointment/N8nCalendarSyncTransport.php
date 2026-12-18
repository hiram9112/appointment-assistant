<?php

namespace App\Application\Appointment;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class N8nCalendarSyncTransport implements CalendarSyncTransport
{
    private readonly string $url;

    private readonly string $token;

    public function __construct()
    {
        $url = config('calendar_sync.outbound_url');
        $token = config('calendar_sync.outbound_token');
        $this->url = is_string($url) ? $url : '';
        $this->token = is_string($token) ? $token : '';
    }

    public function isConfigured(): bool
    {
        return filter_var($this->url, FILTER_VALIDATE_URL) !== false
            && parse_url($this->url, PHP_URL_SCHEME) === 'https'
            && parse_url($this->url, PHP_URL_USER) === null
            && parse_url($this->url, PHP_URL_FRAGMENT) === null
            && $this->token !== ''
            && preg_match('/[\x00-\x20\x7f]/', $this->token) === 0;
    }

    public function execute(CalendarSyncRequest $request): CalendarSyncResult
    {
        if (config('calendar_sync.enabled') !== true || ! $this->isConfigured()) {
            return new CalendarSyncResult(CalendarSyncOutcome::Rejected);
        }

        $timeout = min(30, $request->deadlineAt - now()->getTimestampMs() / 1000);
        if ($timeout <= 0) {
            return new CalendarSyncResult(CalendarSyncOutcome::Retryable);
        }

        try {
            $response = Http::acceptJson()->withToken($this->token)
                ->connectTimeout(min(10, $timeout))->timeout($timeout)->withoutRedirecting()
                ->post($this->url, [
                    'operation_id' => $request->operationId,
                    'operation' => $request->operation->value,
                    'sync_id' => (string) $request->syncId,
                    'audit_id' => (string) $request->auditId,
                    'calendar_id' => $request->calendarId,
                    'event_id' => $request->eventId,
                    'expected_etag' => $request->expectedEtag,
                    'deadline_at' => $request->deadlineAt,
                    'event' => $request->event,
                ]);
        } catch (ConnectionException) {
            return $this->uncertain($request, 'webhook_connection_failed');
        }

        $webhookStatus = $response->status();
        $body = in_array($webhookStatus, [200, 400, 408], true) ? $response->json() : null;
        if (! is_array($body) || ($body['operation_id'] ?? null) !== $request->operationId
            || ($body['operation'] ?? null) !== $request->operation->value
            || ! array_key_exists('provider_status', $body)) {
            return $this->uncertain($request, 'webhook_response_unverified');
        }

        $providerStatus = $body['provider_status'];
        if ($providerStatus !== null && (! is_int($providerStatus) || $providerStatus < 100 || $providerStatus > 599)) {
            return $this->uncertain($request, 'webhook_response_unverified');
        }

        if ($webhookStatus === 200 && ($body['outcome'] ?? null) === 'succeeded') {
            return $this->success($request, $body);
        }

        $reason = $body['reason'] ?? null;
        $outcome = match ($webhookStatus) {
            200 => $this->failureOutcome($request->operation, $providerStatus, $reason),
            400 => $providerStatus === null && $reason === 'invalid_request' ? CalendarSyncOutcome::Rejected : null,
            408 => $providerStatus === null && $reason === 'deadline_elapsed' ? CalendarSyncOutcome::Rejected : null,
            default => null,
        };
        $retryAfter = $body['retry_after_seconds'] ?? null;
        if ($outcome === null || ($body['outcome'] ?? null) !== strtolower($outcome->name)
            || array_key_exists('event', $body) || array_key_exists('removed_event_id', $body)
            || array_key_exists('calendar_accessible', $body)
            || ($retryAfter !== null && ($webhookStatus !== 200 || ! is_int($retryAfter) || $retryAfter < 1 || $retryAfter > 2147483647))) {
            return $this->uncertain($request, 'webhook_response_unverified');
        }

        if (in_array($outcome, [CalendarSyncOutcome::Rejected, CalendarSyncOutcome::Retryable, CalendarSyncOutcome::Uncertain], true)) {
            $this->report($request, $reason, $providerStatus);
        }

        return new CalendarSyncResult(
            $reason === 'deadline_elapsed' ? CalendarSyncOutcome::Retryable : $outcome,
            retryAfterSeconds: $retryAfter,
        );
    }

    /** @param  array<string, mixed>  $body */
    private function success(CalendarSyncRequest $request, array $body): CalendarSyncResult
    {
        $event = $body['event'] ?? null;
        $removed = $body['removed_event_id'] ?? null;
        $accessible = $body['calendar_accessible'] ?? null;
        $status = $body['provider_status'];
        $verified = match ($request->operation) {
            CalendarSyncOperation::DeleteEvent => $status === 204 && $request->eventId !== null
                && $removed === $request->eventId && $event === null && $accessible === null,
            CalendarSyncOperation::ProbeCalendar => $status === 200 && $accessible === true && $event === null && $removed === null,
            default => ($status === 200 || ($status === 201 && $request->operation === CalendarSyncOperation::InsertEvent))
                && $removed === null && $accessible === null && $this->hasEventEvidence($request, $event),
        };

        return $verified && ($body['reason'] ?? null) === null && ($body['retry_after_seconds'] ?? null) === null
            ? new CalendarSyncResult(CalendarSyncOutcome::Succeeded, $event)
            : $this->uncertain($request, 'provider_evidence_unverified', $status);
    }

    private function hasEventEvidence(CalendarSyncRequest $request, mixed $event): bool
    {
        if (! is_array($event) || $request->eventId === null || ($event['id'] ?? null) !== $request->eventId
            || array_key_exists('error', $event)) {
            return false;
        }

        if ($request->operation === CalendarSyncOperation::GetEvent && ($event['status'] ?? null) === 'cancelled') {
            return ! array_key_exists('kind', $event) || $event['kind'] === 'calendar#event';
        }

        return ($event['kind'] ?? null) === 'calendar#event'
            && is_string($event['etag'] ?? null) && preg_match('/\A"[^"\x00-\x20\x7f]+"\z/', $event['etag']) === 1
            && in_array($event['status'] ?? 'confirmed', ['confirmed', 'tentative'], true)
            && ($request->operation !== CalendarSyncOperation::UpdateEvent || $event['etag'] !== $request->expectedEtag);
    }

    private function failureOutcome(CalendarSyncOperation $operation, ?int $status, mixed $reason): ?CalendarSyncOutcome
    {
        $read = in_array($operation, [CalendarSyncOperation::GetEvent, CalendarSyncOperation::ProbeCalendar], true);
        $conditional = in_array($operation, [CalendarSyncOperation::UpdateEvent, CalendarSyncOperation::DeleteEvent], true);

        return match (true) {
            $reason === 'provider_unverified' => CalendarSyncOutcome::Uncertain,
            $reason === 'authentication_failed' && $status === null => CalendarSyncOutcome::Rejected,
            $reason === 'authentication_refreshed' && $status === 401 => CalendarSyncOutcome::Retryable,
            $reason === 'rate_limited' && in_array($status, [403, 429], true) => CalendarSyncOutcome::Retryable,
            $reason === 'permission_denied' && $status === 403,
            $reason === 'provider_request_rejected' && $status === 400,
            $reason === 'calendar_not_writable' && $status === 200 && $operation === CalendarSyncOperation::ProbeCalendar => CalendarSyncOutcome::Rejected,
            $reason === 'resource_missing' && ($status === 404 || ($status === 410 && $operation !== CalendarSyncOperation::ProbeCalendar)) => $read
                ? CalendarSyncOutcome::Missing : CalendarSyncOutcome::Conflict,
            $reason === 'identity_conflict' && $status === 409 && $operation === CalendarSyncOperation::InsertEvent,
            $reason === 'etag_conflict' && $status === 412 && $conditional => CalendarSyncOutcome::Conflict,
            default => null,
        };
    }

    private function uncertain(CalendarSyncRequest $request, string $reason, ?int $providerStatus = null): CalendarSyncResult
    {
        $this->report($request, $reason, $providerStatus);

        return new CalendarSyncResult(CalendarSyncOutcome::Uncertain);
    }

    private function report(CalendarSyncRequest $request, string $reason, ?int $providerStatus): void
    {
        Log::warning('Calendar transport did not verify success.', [
            'sync_id' => $request->syncId,
            'audit_id' => $request->auditId,
            'operation_id' => $request->operationId,
            'operation' => $request->operation->value,
            'reason' => $reason,
            'provider_status' => $providerStatus,
        ]);
    }
}
