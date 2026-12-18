<?php

namespace App\Application\Appointment;

interface CalendarSyncTransport
{
    public function isConfigured(): bool;

    /**
     * Perform one exact operation without mutation retries or guest notifications.
     * Enforce the deadline and forward the expected ETag as If-Match for updates and deletes.
     * An update must never create a missing event.
     *
     * Return success evidence from the addressed resource (including its ID and ETag for a
     * live event), or confirmed removal for a successful delete. A successful calendar probe
     * establishes access to events in that calendar. Missing on a read still requires a probe.
     * Conflict, Retryable and Rejected must prove that a mutation did not apply. Return Uncertain
     * on timeouts, malformed or uncorrelated responses, and any other indeterminate outcome.
     * Include a validated provider retry delay in seconds when an unsuccessful response directs
     * this synchronization to wait before contacting the provider again.
     */
    public function execute(CalendarSyncRequest $request): CalendarSyncResult;
}
