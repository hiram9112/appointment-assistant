<?php

namespace Tests\Fixtures;

use App\Application\Appointment\CalendarSyncOperation;
use App\Application\Appointment\CalendarSyncOutcome;
use App\Application\Appointment\CalendarSyncRequest;
use App\Application\Appointment\CalendarSyncResult;
use App\Application\Appointment\CalendarSyncTransport;
use App\Models\AppointmentCalendarSync;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

final class FakeCalendarSyncTransport implements CalendarSyncTransport
{
    /** @var list<CalendarSyncRequest> */
    public array $requests = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    public array $events = [];

    /** @var list<string> */
    public array $inaccessible = [];

    /** @var (Closure(CalendarSyncRequest): ?CalendarSyncResult)|null */
    public ?Closure $before = null;

    /** @var (Closure(CalendarSyncRequest, CalendarSyncResult): CalendarSyncResult)|null */
    public ?Closure $after = null;

    private int $version = 0;

    public function isConfigured(): bool
    {
        return true;
    }

    public function execute(CalendarSyncRequest $request): CalendarSyncResult
    {
        if (DB::transactionLevel() !== 0 || $request->deadlineAt <= now()->timestamp) {
            throw new LogicException('Provider request issued inside a transaction or past its deadline.');
        }
        $this->requests[] = $request;
        if (in_array($request->operation, [CalendarSyncOperation::InsertEvent, CalendarSyncOperation::UpdateEvent, CalendarSyncOperation::DeleteEvent], true)) {
            $sync = AppointmentCalendarSync::query()->findOrFail($request->syncId);
            if (($sync->in_flight_operation['operation_id'] ?? null) !== $request->operationId
                || $sync->calendar_id !== $request->calendarId || $sync->event_id !== $request->eventId
                || ($sync->in_flight_operation['expected_etag'] ?? null) !== $request->expectedEtag
                || $sync->desired_audit_id !== $request->auditId) {
                throw new LogicException('Provider mutation was not checkpointed for the requested identity and revision.');
            }
        }

        $result = ($this->before !== null ? ($this->before)($request) : null) ?? $this->apply($request);

        return $this->after !== null ? ($this->after)($request, $result) : $result;
    }

    public function apply(CalendarSyncRequest $request): CalendarSyncResult
    {
        if (in_array($request->calendarId, $this->inaccessible, true)) {
            return new CalendarSyncResult(CalendarSyncOutcome::Missing);
        }
        if ($request->operation === CalendarSyncOperation::ProbeCalendar) {
            return new CalendarSyncResult(CalendarSyncOutcome::Succeeded);
        }

        $current = $this->events[$request->calendarId][$request->eventId] ?? null;
        if ($request->operation === CalendarSyncOperation::GetEvent) {
            return $current === null
                ? new CalendarSyncResult(CalendarSyncOutcome::Missing)
                : new CalendarSyncResult(CalendarSyncOutcome::Succeeded, $current);
        }
        if ($request->operation === CalendarSyncOperation::InsertEvent && $current !== null) {
            return new CalendarSyncResult(CalendarSyncOutcome::Conflict);
        }
        if ($request->operation !== CalendarSyncOperation::InsertEvent
            && ($current === null || $request->expectedEtag === null || $current['etag'] !== $request->expectedEtag)) {
            return new CalendarSyncResult(CalendarSyncOutcome::Conflict);
        }
        if ($request->operation === CalendarSyncOperation::DeleteEvent) {
            unset($this->events[$request->calendarId][$request->eventId]);

            return new CalendarSyncResult(CalendarSyncOutcome::Succeeded);
        }

        $event = $this->write($request->calendarId, $request->eventId, array_replace($request->event, [
            'organizer' => ['email' => $request->calendarId, 'self' => true],
        ]));

        return new CalendarSyncResult(CalendarSyncOutcome::Succeeded, $event);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public function write(string $calendarId, string $eventId, array $event): array
    {
        return $this->events[$calendarId][$eventId] = array_replace($event, [
            'id' => $eventId,
            'etag' => '"version-'.++$this->version.'"',
        ]);
    }

    /** @return list<CalendarSyncOperation> */
    public function operations(): array
    {
        return array_map(static fn (CalendarSyncRequest $request): CalendarSyncOperation => $request->operation, $this->requests);
    }
}
