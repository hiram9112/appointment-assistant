<?php

namespace App\Application\Appointment;

use App\Models\Appointment;
use App\Models\AppointmentCalendarSync;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;

final class SynchronizeAppointmentCalendar
{
    public const JobTimeoutSeconds = 240;

    private const ExecutionSeconds = 210;

    private const RequestSeconds = 30;

    private const MaxPasses = 3;

    public function __construct(
        private CalendarSyncTransport $transport,
        private AppointmentCalendarEvent $events,
    ) {}

    public function isEnabled(): bool
    {
        if (config('calendar_sync.enabled') !== true || ! $this->transport->isConfigured()) {
            return false;
        }

        $reservation = (int) config('queue.connections.redis.retry_after');
        $lease = (int) config('calendar_sync.claim_seconds');
        if ($reservation <= self::JobTimeoutSeconds || $lease <= $reservation) {
            Log::warning('Invalid Calendar synchronization timeout configuration.', [
                'job_timeout_seconds' => self::JobTimeoutSeconds,
                'redis_retry_after_seconds' => $reservation,
                'claim_seconds' => $lease,
            ]);

            return false;
        }

        return true;
    }

    public function handle(int $syncId, bool $reconcile = false): void
    {
        if (! $this->isEnabled()) {
            return;
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Calendar synchronization must run outside an existing transaction.');
        }
        $deadline = now()->timestamp + self::ExecutionSeconds;
        $candidate = AppointmentCalendarSync::query()->find($syncId);
        $claim = $candidate === null ? null : $this->claim($candidate, $reconcile);
        if ($claim === null) {
            return;
        }

        $deadline = min($deadline, $claim->claimed_until->timestamp - 1);
        for ($pass = 0; $pass < self::MaxPasses; $pass++) {
            if (! $this->synchronize($claim, $deadline, firstPass: $pass === 0)) {
                return;
            }
        }

        $this->failAttempt($claim, 'calendar_convergence_limit');
    }

    private function claim(AppointmentCalendarSync $candidate, bool $reconcile): ?AppointmentCalendarSync
    {
        return $this->underLock($candidate, function (AppointmentCalendarSync $sync, Appointment $appointment) use ($reconcile): ?AppointmentCalendarSync {
            $now = now();
            if ($sync->claimed_until?->gt($now) || $sync->next_attempt_at?->gt($now) || $sync->provider_retry_until?->gt($now)
                || (! $reconcile && in_array($sync->state, [AppointmentCalendarSyncState::Synced, AppointmentCalendarSyncState::Failed], true))) {
                return null;
            }

            $calendar = $this->desiredCalendar($appointment);
            if ($calendar === null && $appointment->status !== 'cancelled') {
                $this->release($sync, AppointmentCalendarSyncState::Pending);

                return null;
            }
            if (! $reconcile && $sync->attempt_count >= $this->maxAttempts()) {
                $sync->last_error = $sync->in_flight_operation === null
                    ? 'calendar_attempts_exhausted'
                    : 'calendar_mutation_unresolved';
                $this->release($sync, AppointmentCalendarSyncState::Failed);
                $this->logFailure($sync);

                return null;
            }
            if ($reconcile) {
                $sync->attempt_count = 0;
                $sync->last_error = null;
            }
            $sync->provider_retry_until = null;

            $sync->fill([
                'state' => AppointmentCalendarSyncState::Syncing,
                'claimed_audit_id' => $sync->desired_audit_id,
                'claim_token' => (string) Str::uuid(),
                'claimed_until' => $now->addSeconds((int) config('calendar_sync.claim_seconds')),
                'next_attempt_at' => null,
            ]);

            return $sync;
        });
    }

    private function synchronize(AppointmentCalendarSync $claim, int $deadline, bool $firstPass): bool
    {
        $prepared = $this->checkpoint($claim, function (AppointmentCalendarSync $sync, Appointment $appointment) use ($deadline, $firstPass): ?array {
            if (! $this->canProceed($sync, $appointment, $this->desiredCalendar($appointment))) {
                return null;
            }
            if ($sync->event_id === null) {
                return [$sync, null];
            }

            $read = $this->readRequest($sync, CalendarSyncOperation::GetEvent, $deadline);
            if ($read === null) {
                $this->finishFailure($sync, 'calendar_execution_limit');

                return null;
            }
            if ($firstPass) {
                // Charge at authorization so an interrupted request still counts after the claim expires.
                $sync->attempt_count++;
            }

            return [$sync, $read];
        });
        if ($prepared === null) {
            return false;
        }

        [$sync, $read] = $prepared;
        $event = null;
        if ($read !== null) {
            $observation = $this->readEvent($claim, $sync, $read, $deadline);
            if ($observation === null || ! $this->recordObservation($claim, $observation)) {
                return false;
            }
            $event = $observation->event;
        }

        $request = $this->authorize($claim, $event, $deadline, chargeAttempt: $firstPass && $read === null);

        return $request !== null && $this->recordMutation($claim, $request, $this->transport->execute($request));
    }

    private function readEvent(AppointmentCalendarSync $claim, AppointmentCalendarSync $sync, CalendarSyncRequest $request, int $deadline): ?CalendarSyncResult
    {
        $result = $this->transport->execute($request);
        $deleted = ($result->event['status'] ?? null) === 'cancelled';
        if ($result->outcome === CalendarSyncOutcome::Succeeded) {
            if (($result->event['id'] ?? null) !== $sync->event_id
                || (! $deleted && $this->eventEtag($result->event) === null)) {
                $this->failAttempt($claim, 'calendar_event_read_unverified');

                return null;
            }
            if (! $this->events->owns($sync, $result->event)) {
                $this->failAttempt($claim, 'calendar_event_ownership_unverified', permanent: true);

                return null;
            }
            if (! $deleted) {
                return $result;
            }
        } elseif ($result->outcome !== CalendarSyncOutcome::Missing || ($result->retryAfterSeconds ?? 0) > 0) {
            $this->failAttempt($claim, 'calendar_event_read_failed', permanent: $result->outcome === CalendarSyncOutcome::Rejected, retryAfterSeconds: $result->retryAfterSeconds);

            return null;
        }

        $request = $this->readRequest($sync, CalendarSyncOperation::ProbeCalendar, $deadline);
        if ($request !== null) {
            $probe = $this->transport->execute($request);
            if ($probe->outcome === CalendarSyncOutcome::Succeeded) {
                return new CalendarSyncResult(CalendarSyncOutcome::Missing);
            }
            $permanent = in_array($probe->outcome, [CalendarSyncOutcome::Missing, CalendarSyncOutcome::Rejected], true);
            $this->failAttempt($claim, 'calendar_access_unverified', permanent: $permanent, retryAfterSeconds: $probe->retryAfterSeconds);
        } else {
            $this->failAttempt($claim, 'calendar_execution_limit');
        }

        return null;
    }

    private function recordObservation(AppointmentCalendarSync $claim, CalendarSyncResult $observation): bool
    {
        return $this->checkpoint($claim, function (AppointmentCalendarSync $sync) use ($observation): bool {
            $operation = $sync->in_flight_operation;
            $etag = $this->eventEtag($observation->event);

            // A deadline bounds execution; it does not prove that a provider write cannot land later.
            if ($operation !== null && (
                ($operation['type'] === CalendarSyncOperation::InsertEvent->value && $observation->event === null)
                || ($etag !== null && $etag === ($operation['expected_etag'] ?? null))
            )) {
                $this->finishFailure($sync, 'calendar_mutation_unresolved');

                return false;
            }

            if ($observation->event !== null) {
                $this->recordPresent($sync, $etag);
            } elseif ($sync->representation_state === CalendarRepresentationState::Present || $operation !== null) {
                // Never reuse a retired identity. An old conditional write cannot affect its replacement.
                $this->recordAbsent($sync);
            }

            return true;
        }) ?? false;
    }

    /** @param  array<string, mixed>|null  $observed */
    private function authorize(AppointmentCalendarSync $claim, ?array $observed, int $deadline, bool $chargeAttempt): ?CalendarSyncRequest
    {
        return $this->checkpoint($claim, function (AppointmentCalendarSync $sync, Appointment $appointment) use ($observed, $deadline, $chargeAttempt): ?CalendarSyncRequest {
            $calendar = $this->desiredCalendar($appointment);
            if (! $this->canProceed($sync, $appointment, $calendar)) {
                return null;
            }

            if ($observed === null && $sync->calendar_id !== $calendar) {
                $this->recordAbsent($sync);
            }
            if ($observed === null && $calendar === null) {
                $this->complete($sync, null, null);

                return null;
            }

            $now = now()->timestamp;
            $requestDeadline = min($now + self::RequestSeconds, $deadline);
            if ($requestDeadline <= $now) {
                $this->finishFailure($sync, 'calendar_execution_limit');

                return null;
            }

            $payload = null;
            if ($observed === null) {
                $operation = CalendarSyncOperation::InsertEvent;
                if ($sync->event_id === null) {
                    $sync->calendar_id = $calendar;
                    $sync->event_id = str_replace('-', '', (string) Str::uuid());
                    $sync->representation_state = CalendarRepresentationState::Allocated;
                }
                $payload = $this->events->build($appointment, $sync);
            } elseif ($sync->calendar_id !== $calendar) {
                $operation = CalendarSyncOperation::DeleteEvent;
            } else {
                $operation = CalendarSyncOperation::UpdateEvent;
                $payload = $this->events->build($appointment, $sync);
                if ($this->events->matches($observed, $payload)) {
                    $this->complete($sync, $calendar, $calendar);

                    return null;
                }
            }

            $request = new CalendarSyncRequest(
                (string) Str::uuid(), $operation, $sync->id, $sync->claimed_audit_id,
                $sync->calendar_id, $sync->event_id, $sync->etag, $requestDeadline, $payload,
            );
            $sync->in_flight_operation = [
                'operation_id' => $request->operationId,
                'type' => $operation->value,
                'calendar_id' => $request->calendarId,
                'event_id' => $request->eventId,
                'audit_id' => $request->auditId,
                'expected_etag' => $request->expectedEtag,
                'started_at' => $now,
                'deadline_at' => $request->deadlineAt,
            ];
            if ($chargeAttempt) {
                $sync->attempt_count++;
            }

            return $request;
        });
    }

    private function recordMutation(AppointmentCalendarSync $claim, CalendarSyncRequest $request, CalendarSyncResult $result): bool
    {
        return $this->checkpoint($claim, function (AppointmentCalendarSync $sync, Appointment $appointment) use ($request, $result): bool {
            if ($request->operationId !== ($sync->in_flight_operation['operation_id'] ?? null)) {
                return false;
            }

            if ($result->outcome === CalendarSyncOutcome::Succeeded) {
                if ($request->operation === CalendarSyncOperation::DeleteEvent) {
                    $this->recordAbsent($sync);
                    if ($appointment->status === 'cancelled' && $sync->desired_audit_id === $sync->claimed_audit_id) {
                        $this->complete($sync, null, null);

                        return false;
                    }

                    return true;
                }

                $etag = $this->eventEtag($result->event);
                if ($etag !== null && $etag !== $request->expectedEtag
                    && ($result->event['status'] ?? null) !== 'cancelled'
                    && $this->events->owns($sync, $result->event)) {
                    $this->recordPresent($sync, $etag);
                    if ($this->events->matches($result->event, $request->event)) {
                        $this->complete($sync, $request->calendarId, $this->desiredCalendar($appointment));
                    } else {
                        $this->finishFailure($sync, 'calendar_event_content_unverified');
                    }

                    return false;
                }
            } elseif (in_array($result->outcome, [CalendarSyncOutcome::Conflict, CalendarSyncOutcome::Retryable, CalendarSyncOutcome::Rejected], true)) {
                $sync->in_flight_operation = null;
                if ($result->outcome === CalendarSyncOutcome::Conflict && ($result->retryAfterSeconds ?? 0) <= 0) {
                    return true;
                }

                $this->finishFailure($sync, 'calendar_mutation_rejected', permanent: $result->outcome === CalendarSyncOutcome::Rejected, retryAfterSeconds: $result->retryAfterSeconds);

                return false;
            }

            $this->finishFailure($sync, 'calendar_mutation_unresolved', retryAfterSeconds: $result->retryAfterSeconds);

            return false;
        }) ?? false;
    }

    private function canProceed(AppointmentCalendarSync $sync, Appointment $appointment, ?string $calendar): bool
    {
        if ($sync->desired_audit_id !== $sync->claimed_audit_id || ($calendar === null && $appointment->status !== 'cancelled')) {
            $this->release($sync, AppointmentCalendarSyncState::Pending);

            return false;
        }

        return true;
    }

    private function desiredCalendar(Appointment $appointment): ?string
    {
        if ($appointment->status === 'cancelled') {
            return null;
        }

        return $appointment->professional()->sharedLock()->firstOrFail(['google_calendar_id'])->google_calendar_id;
    }

    private function complete(AppointmentCalendarSync $sync, ?string $provenCalendar, ?string $desiredCalendar): void
    {
        $sync->last_synced_audit_id = $sync->claimed_audit_id;
        $sync->last_synced_at = now();
        $sync->last_error = null;
        $state = $sync->desired_audit_id === $sync->claimed_audit_id && $provenCalendar === $desiredCalendar
            ? AppointmentCalendarSyncState::Synced
            : AppointmentCalendarSyncState::Pending;
        $this->release($sync, $state);
    }

    private function recordPresent(AppointmentCalendarSync $sync, string $etag): void
    {
        $sync->fill([
            'representation_state' => CalendarRepresentationState::Present,
            'etag' => $etag,
            'in_flight_operation' => null,
        ]);
    }

    private function recordAbsent(AppointmentCalendarSync $sync): void
    {
        $sync->fill([
            'representation_state' => CalendarRepresentationState::Absent,
            'calendar_id' => null,
            'event_id' => null,
            'etag' => null,
            'in_flight_operation' => null,
        ]);
    }

    private function failAttempt(AppointmentCalendarSync $claim, string $reason, bool $permanent = false, ?int $retryAfterSeconds = null): void
    {
        $this->checkpoint($claim, fn (AppointmentCalendarSync $sync) => $this->finishFailure($sync, $reason, $permanent, $retryAfterSeconds));
    }

    private function finishFailure(AppointmentCalendarSync $sync, string $reason, bool $permanent = false, ?int $retryAfterSeconds = null): void
    {
        $now = now();
        if ($retryAfterSeconds !== null && $retryAfterSeconds > 0) {
            // Round up because the sync model persists timestamps to whole seconds.
            $providerRetryUntil = $now->copy()->addSeconds($retryAfterSeconds);
            if ($providerRetryUntil->microsecond !== 0) {
                $providerRetryUntil->addSecond();
            }
            $sync->provider_retry_until = $providerRetryUntil;
        }

        $superseded = $sync->desired_audit_id !== $sync->claimed_audit_id;
        $this->release($sync, AppointmentCalendarSyncState::Pending);
        if ($superseded) {
            return;
        }

        $sync->last_error = $reason;
        if ($permanent || $sync->attempt_count >= $this->maxAttempts()) {
            $sync->state = AppointmentCalendarSyncState::Failed;
        } else {
            $delays = config('calendar_sync.retry_delays_seconds');
            $attempt = max(1, $sync->attempt_count);
            $delay = $delays[min($attempt, count($delays)) - 1];
            $sync->next_attempt_at = $now->addSeconds($delay);
        }
        $this->logFailure($sync);
    }

    private function logFailure(AppointmentCalendarSync $sync): void
    {
        $context = [
            'sync_id' => $sync->id,
            'appointment_id' => $sync->appointment_id,
            'audit_id' => $sync->desired_audit_id,
            'attempt_count' => $sync->attempt_count,
            'max_attempts' => $this->maxAttempts(),
            'state' => $sync->state->value,
            'next_attempt_at' => $sync->next_attempt_at?->toAtomString(),
            'provider_retry_until' => $sync->provider_retry_until?->toAtomString(),
            'operation_id' => $sync->in_flight_operation['operation_id'] ?? null,
            'reason' => $sync->last_error,
        ];
        DB::afterCommit(static fn () => Log::warning('Calendar synchronization attempt did not converge.', $context));
    }

    private function release(AppointmentCalendarSync $sync, AppointmentCalendarSyncState $state): void
    {
        $sync->fill([
            'state' => $state,
            'claim_token' => null,
            'claimed_until' => null,
            'claimed_audit_id' => null,
            'next_attempt_at' => null,
        ]);
    }

    private function maxAttempts(): int
    {
        return (int) config('calendar_sync.max_attempts');
    }

    private function readRequest(AppointmentCalendarSync $sync, CalendarSyncOperation $operation, int $deadline): ?CalendarSyncRequest
    {
        $now = now()->timestamp;
        $requestDeadline = min($now + self::RequestSeconds, $deadline);
        if ($requestDeadline <= $now) {
            return null;
        }

        return new CalendarSyncRequest(
            (string) Str::uuid(), $operation, $sync->id, $sync->claimed_audit_id, $sync->calendar_id,
            $operation === CalendarSyncOperation::GetEvent ? $sync->event_id : null, null, $requestDeadline,
        );
    }

    /** @param  array<string, mixed>|null  $event */
    private function eventEtag(?array $event): ?string
    {
        $etag = $event['etag'] ?? null;

        return is_string($etag) && preg_match('/\A"[^"\x00-\x20\x7f]+"\z/', $etag) === 1 ? $etag : null;
    }

    /**
     * @template TResult
     *
     * @param  Closure(AppointmentCalendarSync, Appointment): TResult  $update
     * @return TResult|null
     */
    private function checkpoint(AppointmentCalendarSync $claim, Closure $update): mixed
    {
        return $this->underLock($claim, function (AppointmentCalendarSync $sync, Appointment $appointment) use ($claim, $update): mixed {
            if ($sync->claim_token !== $claim->claim_token || ! $sync->claimed_until?->isFuture()) {
                return null;
            }

            return $update($sync, $appointment);
        });
    }

    /**
     * @template TResult
     *
     * @param  Closure(AppointmentCalendarSync, Appointment): TResult  $update
     * @return TResult|null
     */
    private function underLock(AppointmentCalendarSync $candidate, Closure $update): mixed
    {
        return DB::transaction(function () use ($candidate, $update): mixed {
            $appointment = Appointment::query()->lockForUpdate()->findOrFail($candidate->appointment_id);
            $sync = AppointmentCalendarSync::query()->lockForUpdate()->findOrFail($candidate->id);
            $result = $update($sync, $appointment);
            if ($sync->isDirty() && ! $sync->save()) {
                throw new LogicException('The Calendar synchronization checkpoint could not be persisted.');
            }

            return $result;
        });
    }
}
