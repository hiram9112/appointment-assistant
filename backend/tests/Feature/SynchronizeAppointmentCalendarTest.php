<?php

namespace Tests\Feature;

use App\Application\Appointment\AppointmentCalendarSyncState;
use App\Application\Appointment\CalendarRepresentationState;
use App\Application\Appointment\CalendarSyncOperation as Operation;
use App\Application\Appointment\CalendarSyncOutcome as Outcome;
use App\Application\Appointment\CalendarSyncRequest;
use App\Application\Appointment\CalendarSyncResult;
use App\Application\Appointment\RecordAppointmentCalendarSync;
use App\Application\Appointment\SynchronizeAppointmentCalendar;
use App\Models\Appointment;
use App\Models\AppointmentAudit;
use App\Models\AppointmentCalendarSync;
use App\Models\Professional;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\FakeCalendarSyncTransport;
use Tests\TestCase;

class SynchronizeAppointmentCalendarTest extends TestCase
{
    use DatabaseTruncation;

    private const CalendarA = 'a@example.test';

    private const CalendarB = 'b@example.test';

    protected function beforeTruncatingDatabase(): void
    {
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
    }

    public function test_event_uses_local_times_across_spring_dst_and_persisted_buffers(): void
    {
        $sync = $this->syncRecord([
            'starts_at' => '2030-03-10 06:55:00+00:00',
            'ends_at' => '2030-03-10 07:30:00+00:00',
            'buffer_before_minutes' => 25,
            'buffer_after_minutes' => 15,
        ]);
        $appointment = $sync->appointment->refresh();
        $appointment->service->business->update(['timezone' => 'America/New_York']);
        $appointment->service->update(['name' => 'Consultation', 'buffer_before_minutes' => 5, 'buffer_after_minutes' => 5]);
        $appointment->customer->update(['first_name' => 'Ana', 'last_name' => 'Torres']);
        $appointment->professional->update(['display_name' => 'Mara']);
        $transport = new FakeCalendarSyncTransport;

        $this->engine($transport)->handle($sync->id);

        $event = $this->assertPresent($transport, $sync);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $event['id']);
        $this->assertSame('Consultation — Ana Torres', $event['summary']);
        $this->assertSame(['dateTime' => '2030-03-10T01:30:00-05:00', 'timeZone' => 'America/New_York'], $event['start']);
        $this->assertSame(['dateTime' => '2030-03-10T03:45:00-04:00', 'timeZone' => 'America/New_York'], $event['end']);
        $this->assertSame(implode("\n", [
            'Customer: Ana Torres',
            'Service: Consultation',
            'Professional: Mara',
            'Appointment start: 10/03/2030 01:55',
            'Appointment end: 10/03/2030 03:30',
            'Time zone: America/New_York',
            'Status: confirmed',
            "Appointment ID: {$appointment->id}",
        ]), $event['description']);
        $this->assertSame([
            'owner' => 'appointment-assistant',
            'appointment_id' => (string) $appointment->id,
            'calendar_id' => self::CalendarA,
            'event_id' => $event['id'],
            'audit_id' => (string) $sync->desired_audit_id,
        ], $event['extendedProperties']['private']);
        $this->assertSame('9', $event['colorId']);
        $this->assertSame('opaque', $event['transparency']);
        $this->assertSame(['useDefault' => false, 'overrides' => []], $event['reminders']);
        $this->assertSame([], $event['attendees']);
        $this->assertSame($appointment->getAttributes(), $appointment->fresh()->getAttributes());
        $this->assertDatabaseCount('appointment_audits', 1);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
    }

    public function test_fall_dst_buffers_use_elapsed_minutes_during_the_repeated_hour(): void
    {
        $sync = $this->syncRecord([
            'starts_at' => '2030-11-03 06:10:00+00:00',
            'ends_at' => '2030-11-03 06:30:00+00:00',
            'buffer_before_minutes' => 30,
        ]);
        $sync->appointment->service->business->update(['timezone' => 'America/New_York']);
        $transport = new FakeCalendarSyncTransport;

        $this->engine($transport)->handle($sync->id);

        $event = $this->assertPresent($transport, $sync);
        $this->assertSame('2030-11-03T01:40:00-04:00', $event['start']['dateTime']);
        $this->assertSame('2030-11-03T01:30:00-05:00', $event['end']['dateTime']);
        $this->assertStringContainsString("Appointment start: 03/11/2030 01:10\n", $event['description']);
    }

    public function test_event_description_shows_each_local_date_for_an_appointment_crossing_midnight(): void
    {
        $sync = $this->syncRecord([
            'starts_at' => '2030-07-14 21:50:00+00:00',
            'ends_at' => '2030-07-14 22:20:00+00:00',
            'buffer_before_minutes' => 15,
            'buffer_after_minutes' => 20,
        ]);
        $sync->appointment->service->business->update(['timezone' => 'Europe/Madrid']);
        $transport = new FakeCalendarSyncTransport;

        $this->engine($transport)->handle($sync->id);

        $event = $this->assertPresent($transport, $sync);
        $this->assertStringContainsString(
            "Appointment start: 14/07/2030 23:50\nAppointment end: 15/07/2030 00:20\nTime zone: Europe/Madrid\n",
            $event['description'],
        );
        $this->assertSame(['dateTime' => '2030-07-14T23:35:00+02:00', 'timeZone' => 'Europe/Madrid'], $event['start']);
        $this->assertSame(['dateTime' => '2030-07-15T00:40:00+02:00', 'timeZone' => 'Europe/Madrid'], $event['end']);
    }

    #[TestWith(['completed', '10'])]
    #[TestWith(['no_show', '11'])]
    public function test_attendance_updates_the_existing_event_with_its_historical_schedule(string $status, string $color): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $this->revise($sync, ['status' => $status]);

        $engine->handle($sync->id);

        $event = $this->assertPresent($transport, $sync);
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent, Operation::UpdateEvent], $transport->operations());
        $this->assertSame($original['etag'], $transport->requests[2]->expectedEtag);
        $this->assertSame($original['id'], $event['id']);
        $this->assertSame($original['start'], $event['start']);
        $this->assertSame($original['end'], $event['end']);
        $this->assertSame($color, $event['colorId']);
        $this->assertSame('transparent', $event['transparency']);
        $this->assertStringContainsString("Status: $status", $event['description']);
    }

    public function test_multiple_pending_revisions_converge_directly_to_the_latest_and_synced_runs_are_noops(): void
    {
        $this->travelTo('2031-01-01 10:00:00 UTC');
        $sync = $this->syncRecord();
        $this->revise($sync, ['buffer_before_minutes' => 10]);
        $latest = $this->revise($sync, ['buffer_before_minutes' => 20]);
        $sync->appointment->service->business->update(['timezone' => 'UTC']);
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);

        $engine->handle($sync->id);
        $sync->appointment->customer->update(['first_name' => 'Edited']);
        $engine->handle($sync->id);

        $event = $this->assertPresent($transport, $sync);
        $this->assertSame([Operation::InsertEvent], $transport->operations());
        $this->assertSame('2030-01-01T09:40:00+00:00', $event['start']['dateTime']);
        $this->assertSame('9', $event['colorId']);
        $this->assertSame($latest->id, $sync->last_synced_audit_id);
    }

    public function test_cancelled_before_allocation_completes_without_provider_calls(): void
    {
        $sync = $this->syncRecord();
        $this->revise($sync, ['status' => 'cancelled']);
        $transport = new FakeCalendarSyncTransport;

        $this->engine($transport)->handle($sync->id);

        $this->assertAbsent($sync);
        $this->assertSame([], $transport->requests);
        $this->assertSame(0, $sync->attempt_count);
    }

    public function test_missing_routing_preserves_previous_event_without_attempts_but_allows_cancellation(): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $this->revise($sync, ['professional_id' => $this->professional($sync, null)->id]);

        $engine->handle($sync->id);

        $sync->refresh();
        $this->assertSame(AppointmentCalendarSyncState::Pending, $sync->state);
        $this->assertSame(0, $sync->attempt_count);
        $this->assertSame($original['id'], $sync->event_id);
        $this->assertSame([Operation::InsertEvent], $transport->operations());

        $this->revise($sync, ['status' => 'cancelled']);
        $engine->handle($sync->id);

        $this->assertAbsent($sync);
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent, Operation::DeleteEvent], $transport->operations());
        $this->assertSame($original['etag'], $transport->requests[2]->expectedEtag);
        $this->assertSame([], $transport->events[self::CalendarA]);
    }

    #[TestWith([false], 'before initial insert')]
    #[TestWith([true], 'before reading an existing event')]
    public function test_losing_routing_after_claim_but_before_any_request_preserves_attempt_budget(bool $hasEvent): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        if ($hasEvent) {
            $engine->handle($sync->id);
            $this->revise($sync, ['buffer_after_minutes' => 5]);
        }
        $sync->update(['attempt_count' => 1]);
        $sync->refresh();
        $professional = $sync->appointment->professional;
        Event::listen('eloquent.updated: '.AppointmentCalendarSync::class, function (AppointmentCalendarSync $updated) use ($sync, $professional): void {
            if ($updated->is($sync) && $updated->claim_token !== null && $updated->wasChanged('claim_token')) {
                DB::afterCommit(fn () => $professional->update(['google_calendar_id' => null]));
            }
        });
        $requests = $transport->requests;

        $engine->handle($sync->id);

        $pending = $sync->fresh();
        $this->assertNull($professional->fresh()->google_calendar_id);
        $this->assertSame($requests, $transport->requests);
        $this->assertSame(AppointmentCalendarSyncState::Pending, $pending->state);
        $this->assertSame($sync->attempt_count, $pending->attempt_count);
        $this->assertNull($pending->claim_token);
        $this->assertNull($pending->next_attempt_at);
        $this->assertSame($sync->calendar_id, $pending->calendar_id);
        $this->assertSame($sync->event_id, $pending->event_id);
        $this->assertSame($sync->etag, $pending->etag);
    }

    public function test_losing_routing_during_an_authorized_read_keeps_the_charged_attempt(): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $this->revise($sync, ['buffer_after_minutes' => 5]);
        $transport->before = function (CalendarSyncRequest $request) use ($sync): ?CalendarSyncResult {
            if ($request->operation === Operation::GetEvent) {
                $this->assertSame(1, $sync->fresh()->attempt_count);
                $sync->appointment->professional->update(['google_calendar_id' => null]);
            }

            return null;
        };

        $engine->handle($sync->id);

        $sync->refresh();
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent], $transport->operations());
        $this->assertSame(AppointmentCalendarSyncState::Pending, $sync->state);
        $this->assertSame(1, $sync->attempt_count);
        $this->assertSame($original['id'], $sync->event_id);
        $this->assertNull($sync->claim_token);
    }

    public function test_disabled_integration_leaves_the_obligation_untouched(): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        config(['calendar_sync.enabled' => false]);

        $this->engine($transport)->handle($sync->id);

        $this->assertSame([], $transport->requests);
        $this->assertSame($sync->getAttributes(), $sync->fresh()->getAttributes());
    }

    public function test_reassignment_deletes_the_previous_representation_before_creating_a_new_identity(): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $old = $this->assertPresent($transport, $sync);
        $this->revise($sync, ['professional_id' => $this->professional($sync, self::CalendarB)->id]);
        $transport->before = function (CalendarSyncRequest $request) use ($transport, $sync): ?CalendarSyncResult {
            if ($request->operation === Operation::InsertEvent) {
                $this->assertSame([], $transport->events[self::CalendarA]);
                $this->assertSame(self::CalendarB, $sync->fresh()->calendar_id);
            }

            return null;
        };

        $engine->handle($sync->id);

        $event = $this->assertPresent($transport, $sync, self::CalendarB);
        $this->assertNotSame($old['id'], $event['id']);
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent, Operation::DeleteEvent, Operation::InsertEvent], $transport->operations());
    }

    public function test_reassignment_back_to_original_professional_before_cleanup_keeps_the_existing_identity(): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $originalProfessional = $sync->appointment->professional_id;
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $this->revise($sync, ['professional_id' => $this->professional($sync, self::CalendarB)->id]);
        $this->revise($sync, ['professional_id' => $originalProfessional]);

        $engine->handle($sync->id);

        $this->assertSame($original['id'], $this->assertPresent($transport, $sync)['id']);
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent, Operation::UpdateEvent], $transport->operations());
    }

    public function test_explicit_reconciliation_rechecks_the_configured_calendar_before_mutating(): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $this->assertPresent($transport, $sync);
        $transport->after = function (CalendarSyncRequest $request, CalendarSyncResult $result) use ($sync): CalendarSyncResult {
            if ($request->operation === Operation::GetEvent) {
                $sync->appointment->professional->update(['google_calendar_id' => self::CalendarB]);
            }

            return $result;
        };

        $engine->handle($sync->id, reconcile: true);

        $this->assertPresent($transport, $sync, self::CalendarB);
        $this->assertSame([], $transport->events[self::CalendarA]);
        $this->assertSame([Operation::GetEvent, Operation::DeleteEvent, Operation::InsertEvent], array_slice($transport->operations(), -3));
    }

    public function test_reassignment_back_during_delete_does_not_create_in_the_obsolete_calendar(): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $originalProfessional = $sync->appointment->professional_id;
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $this->revise($sync, ['professional_id' => $this->professional($sync, self::CalendarB)->id]);
        $transport->after = function (CalendarSyncRequest $request, CalendarSyncResult $result) use ($sync, $originalProfessional): CalendarSyncResult {
            if ($request->operation === Operation::DeleteEvent) {
                $this->revise($sync, ['professional_id' => $originalProfessional]);
            }

            return $result;
        };

        $engine->handle($sync->id);

        $sync->refresh();
        $this->assertSame(AppointmentCalendarSyncState::Pending, $sync->state);
        $this->assertSame(CalendarRepresentationState::Absent, $sync->representation_state);

        $engine->handle($sync->id);

        $this->assertNotSame($original['id'], $this->assertPresent($transport, $sync)['id']);
        $this->assertArrayNotHasKey(self::CalendarB, $transport->events);
    }

    public function test_expired_worker_after_delete_cannot_checkpoint_and_replacement_recovers_the_old_identity_first(): void
    {
        $this->freezeSecond();
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $this->revise($sync, ['professional_id' => $this->professional($sync, self::CalendarB)->id]);
        $transport->after = function (CalendarSyncRequest $request, CalendarSyncResult $result): CalendarSyncResult {
            if ($request->operation === Operation::DeleteEvent) {
                $this->travel(301)->seconds();
            }

            return $result;
        };

        $engine->handle($sync->id);

        $sync->refresh();
        $this->assertSame(AppointmentCalendarSyncState::Syncing, $sync->state);
        $this->assertSame(1, $sync->attempt_count);
        $this->assertSame($original['id'], $sync->event_id);
        $this->assertSame('delete_event', $sync->in_flight_operation['type']);
        $this->assertArrayNotHasKey(self::CalendarB, $transport->events);

        $engine->handle($sync->id);

        $this->assertPresent($transport, $sync, self::CalendarB);
        $this->assertSame(2, $sync->attempt_count);
        $this->assertSame([Operation::GetEvent, Operation::ProbeCalendar, Operation::InsertEvent], array_slice($transport->operations(), -3));
    }

    #[TestWith([false], 'lost insert response')]
    #[TestWith([true], 'malformed insert success')]
    public function test_applied_insert_with_unproven_response_is_adopted_by_exact_identity(bool $malformed): void
    {
        $this->freezeSecond();
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $transport->after = fn (CalendarSyncRequest $request, CalendarSyncResult $result): CalendarSyncResult => $request->operation === Operation::InsertEvent
            ? new CalendarSyncResult($malformed ? Outcome::Succeeded : Outcome::Uncertain)
            : $result;

        $engine->handle($sync->id);
        $sync->refresh();
        $allocated = $sync->event_id;
        $this->assertSame(CalendarRepresentationState::Allocated, $sync->representation_state);
        $this->assertSame(1, $sync->attempt_count);
        $this->assertSame('insert_event', $sync->in_flight_operation['type']);
        $this->assertSame($allocated, $sync->in_flight_operation['event_id']);
        $this->assertSame(AppointmentCalendarSyncState::Pending, $sync->state);

        $this->travel(31)->seconds();
        $engine->handle($sync->id);

        $this->assertSame($allocated, $this->assertPresent($transport, $sync)['id']);
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent], $transport->operations());
    }

    public function test_definitively_rejected_insert_is_retried_with_the_original_allocation(): void
    {
        $this->freezeSecond();
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $transport->before = fn () => new CalendarSyncResult(Outcome::Retryable);
        $engine->handle($sync->id);
        $sync->refresh();
        $allocated = $sync->event_id;
        $this->assertNull($sync->in_flight_operation);

        $engine->handle($sync->id);
        $this->assertSame([Operation::InsertEvent], $transport->operations());

        $this->travel(31)->seconds();
        $transport->before = null;
        $engine->handle($sync->id);

        $this->assertSame($allocated, $this->assertPresent($transport, $sync)['id']);
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent, Operation::ProbeCalendar, Operation::InsertEvent], $transport->operations());
    }

    #[TestWith([true], 'owned conflict')]
    #[TestWith([false], 'foreign conflict')]
    public function test_insert_conflict_is_adopted_only_with_matching_ownership(bool $owned): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $transport->before = function (CalendarSyncRequest $request) use ($owned, $transport): ?CalendarSyncResult {
            if ($request->operation === Operation::InsertEvent) {
                $event = $request->event + ['organizer' => ['email' => $request->calendarId, 'self' => true]];
                if (! $owned) {
                    $event['extendedProperties']['private']['calendar_id'] = 'another-calendar@example.test';
                }
                $transport->write($request->calendarId, $request->eventId, $event);
            }

            return null;
        };

        $this->engine($transport)->handle($sync->id);

        $this->assertSame([Operation::InsertEvent, Operation::GetEvent], $transport->operations());
        if ($owned) {
            $this->assertPresent($transport, $sync);
        } else {
            $sync->refresh();
            $this->assertSame(AppointmentCalendarSyncState::Failed, $sync->state);
            $this->assertSame('calendar_event_ownership_unverified', $sync->last_error);
            $this->assertSame(CalendarRepresentationState::Allocated, $sync->representation_state);
        }
    }

    #[TestWith([Operation::UpdateEvent])]
    #[TestWith([Operation::DeleteEvent])]
    public function test_applied_conditional_mutation_with_a_lost_response_is_not_replayed(Operation $lost): void
    {
        $this->freezeSecond();
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $this->revise($sync, $lost === Operation::UpdateEvent ? ['buffer_after_minutes' => 8] : ['status' => 'cancelled']);
        $transport->after = fn (CalendarSyncRequest $request, CalendarSyncResult $result): CalendarSyncResult => $request->operation === $lost
            ? new CalendarSyncResult(Outcome::Uncertain)
            : $result;

        $engine->handle($sync->id);

        $this->assertSame($original['etag'], $sync->fresh()->in_flight_operation['expected_etag']);
        $this->travel(31)->seconds();
        $engine->handle($sync->id);

        $this->assertSame(1, count(array_keys($transport->operations(), $lost, true)));
        if ($lost === Operation::UpdateEvent) {
            $this->assertNotSame($original['etag'], $this->assertPresent($transport, $sync)['etag']);
        } else {
            $this->assertAbsent($sync);
        }
    }

    #[TestWith([Operation::UpdateEvent])]
    #[TestWith([Operation::DeleteEvent])]
    public function test_conditional_conflict_reads_the_new_etag_before_mutating(Operation $mutation): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $this->revise($sync, $mutation === Operation::UpdateEvent ? ['buffer_after_minutes' => 8] : ['status' => 'cancelled']);
        $transport->before = function (CalendarSyncRequest $request) use ($mutation, $transport, $original): ?CalendarSyncResult {
            if ($request->operation === $mutation && $request->expectedEtag === $original['etag']) {
                $transport->write(self::CalendarA, $original['id'], array_replace($original, ['summary' => 'External edit']));
            }

            return null;
        };

        $engine->handle($sync->id);

        $this->assertSame([Operation::InsertEvent, Operation::GetEvent, $mutation, Operation::GetEvent, $mutation], $transport->operations());
        $this->assertNotSame($original['etag'], $transport->requests[4]->expectedEtag);
        if ($mutation === Operation::UpdateEvent) {
            $this->assertSame($original['summary'], $this->assertPresent($transport, $sync)['summary']);
        } else {
            $this->assertAbsent($sync);
        }
    }

    public function test_proven_cancellation_completes_even_on_the_last_allowed_pass(): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $this->revise($sync, ['status' => 'cancelled']);
        config(['calendar_sync.max_attempts' => 1]);
        $conflictsRemaining = 2;
        $transport->before = function (CalendarSyncRequest $request) use (&$conflictsRemaining, $transport, $original): ?CalendarSyncResult {
            if ($request->operation === Operation::DeleteEvent && $conflictsRemaining > 0) {
                $conflictsRemaining--;
                $transport->write(self::CalendarA, $original['id'], $original);
            }

            return null;
        };

        $engine->handle($sync->id);

        $this->assertAbsent($sync);
        $this->assertSame(3, count(array_keys($transport->operations(), Operation::DeleteEvent, true)));
    }

    public function test_unchanged_etag_cannot_settle_an_uncertain_delete_after_reassignment_back(): void
    {
        $this->freezeSecond();
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $originalProfessional = $sync->appointment->professional_id;
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $this->revise($sync, ['professional_id' => $this->professional($sync, self::CalendarB)->id]);
        $transport->before = fn (CalendarSyncRequest $request): ?CalendarSyncResult => $request->operation === Operation::DeleteEvent
            ? new CalendarSyncResult(Outcome::Uncertain)
            : null;
        $engine->handle($sync->id);
        $this->revise($sync, ['professional_id' => $originalProfessional]);

        $engine->handle($sync->id);

        $sync->refresh();
        $this->assertSame('calendar_mutation_unresolved', $sync->last_error);
        $this->assertSame($original['etag'], $sync->in_flight_operation['expected_etag']);
        $this->assertSame(AppointmentCalendarSyncState::Pending, $sync->state);
        $this->assertSame(Operation::GetEvent, end($transport->requests)->operation);

        $transport->write(self::CalendarA, $original['id'], $original);
        $this->travel(31)->seconds();
        $engine->handle($sync->id);

        $this->assertSame($original['id'], $this->assertPresent($transport, $sync)['id']);
    }

    public function test_explicit_reconciliation_repairs_manual_edits_but_leaves_an_equivalent_event_alone(): void
    {
        $sync = $this->syncRecord(['buffer_after_minutes' => 5]);
        $sync->appointment->service->business->update(['timezone' => 'UTC']);
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $equivalent = $original;
        $equivalent['start']['dateTime'] = '2030-01-01T10:00:00.000Z';
        unset($equivalent['transparency'], $equivalent['attendees'], $equivalent['reminders']['overrides']);
        $transport->write(self::CalendarA, $original['id'], $equivalent);
        $engine->handle($sync->id, reconcile: true);

        $this->assertSame([Operation::InsertEvent, Operation::GetEvent], $transport->operations());
        $edited = $original;
        $edited['start']['dateTime'] = '2030-01-01T09:00:00Z';
        $edited['description'] = 'Edited';
        $edited['reminders'] = ['useDefault' => true];
        $edited['attendees'] = [['email' => 'guest@example.test']];
        $edited['extendedProperties']['private']['audit_id'] = '0';
        $transport->write(self::CalendarA, $original['id'], $edited);

        $engine->handle($sync->id, reconcile: true);

        $repaired = $this->assertPresent($transport, $sync);
        $this->assertSame(array_diff_key($original, ['etag' => null]), array_diff_key($repaired, ['etag' => null]));
        $this->assertSame([Operation::GetEvent, Operation::UpdateEvent], array_slice($transport->operations(), -2));
    }

    public function test_access_probe_distinguishes_a_missing_event_from_an_inaccessible_calendar(): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        unset($transport->events[self::CalendarA][$original['id']]);
        $transport->inaccessible = [self::CalendarA];

        $engine->handle($sync->id, reconcile: true);

        $sync->refresh();
        $this->assertSame(AppointmentCalendarSyncState::Failed, $sync->state);
        $this->assertSame('calendar_access_unverified', $sync->last_error);
        $this->assertSame($original['id'], $sync->event_id);
        $this->assertSame([Operation::GetEvent, Operation::ProbeCalendar], array_slice($transport->operations(), -2));

        $transport->inaccessible = [];
        $engine->handle($sync->id, reconcile: true);

        $this->assertNotSame($original['id'], $this->assertPresent($transport, $sync)['id']);
        $this->assertSame([Operation::GetEvent, Operation::ProbeCalendar, Operation::InsertEvent], array_slice($transport->operations(), -3));
    }

    public function test_owned_tombstone_is_replaced_with_a_new_identity_after_confirming_calendar_access(): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $tombstone = [
            'id' => $original['id'],
            'status' => 'cancelled',
            'organizer' => $original['organizer'],
            'extendedProperties' => $original['extendedProperties'],
        ];
        $transport->events[self::CalendarA][$original['id']] = $tombstone;

        $engine->handle($sync->id, reconcile: true);

        $sync->refresh();
        $this->assertSame([Operation::GetEvent, Operation::ProbeCalendar, Operation::InsertEvent], array_slice($transport->operations(), 1));
        $this->assertSame(AppointmentCalendarSyncState::Synced, $sync->state);
        $this->assertSame(CalendarRepresentationState::Present, $sync->representation_state);
        $this->assertSame($sync->desired_audit_id, $sync->last_synced_audit_id);
        $this->assertSame(self::CalendarA, $sync->calendar_id);
        $this->assertNotSame($original['id'], $sync->event_id);
        $this->assertSame($tombstone, $transport->events[self::CalendarA][$original['id']]);
        $this->assertSame('confirmed', $transport->events[self::CalendarA][$sync->event_id]['status']);
        $this->assertSame($transport->events[self::CalendarA][$sync->event_id]['etag'], $sync->etag);
    }

    #[TestWith([true, ['self' => true], true], 'owned tombstone')]
    #[TestWith([false, null, false], 'minimal tombstone')]
    #[TestWith([true, null, false], 'missing organizer')]
    #[TestWith([true, ['self' => false], false], 'organizer is not this calendar')]
    public function test_n8n_transport_leaves_tombstone_ownership_and_recreation_to_the_engine(bool $hasPrivateProperties, ?array $organizer, bool $isOwned): void
    {
        $this->freezeSecond();
        $sync = $this->syncRecord();
        $fake = new FakeCalendarSyncTransport;
        $this->engine($fake)->handle($sync->id);
        $original = $this->assertPresent($fake, $sync);
        $lastSyncedAuditId = $sync->last_synced_audit_id;
        $tombstone = ['id' => $original['id'], 'status' => 'cancelled'];
        if ($hasPrivateProperties) {
            $tombstone['extendedProperties'] = $original['extendedProperties'];
        }
        if ($organizer !== null) {
            $tombstone['organizer'] = $organizer;
        }

        $webhook = 'https://n8n.example.test/webhook/appointment-assistant/google-calendar/sync';
        config(['calendar_sync.outbound_url' => $webhook, 'calendar_sync.outbound_token' => 'calendar-machine-token']);
        Http::preventStrayRequests();
        Http::fake([$webhook => function (Request $request) use ($tombstone): PromiseInterface {
            $evidence = match (Operation::from($request['operation'])) {
                Operation::GetEvent => ['event' => $tombstone],
                Operation::ProbeCalendar => ['calendar_accessible' => true],
                Operation::InsertEvent => ['event' => $request['event'] + [
                    'kind' => 'calendar#event', 'id' => $request['event_id'], 'etag' => '"replacement"',
                    'organizer' => ['self' => true],
                ]],
                default => $this->fail("Unexpected Calendar request: {$request['operation']}"),
            };

            return Http::response([
                'operation_id' => $request['operation_id'], 'operation' => $request['operation'],
                'provider_status' => 200, 'outcome' => 'succeeded', 'reason' => null,
            ] + $evidence);
        }]);

        app(SynchronizeAppointmentCalendar::class)->handle($sync->id, reconcile: true);

        $sync->refresh();
        $operations = Http::recorded()->map(fn (array $exchange) => Operation::from($exchange[0]['operation']))->all();
        $this->assertSame(CalendarRepresentationState::Present, $sync->representation_state);
        $this->assertSame(self::CalendarA, $sync->calendar_id);
        if ($isOwned) {
            $this->assertSame([Operation::GetEvent, Operation::ProbeCalendar, Operation::InsertEvent], $operations);
            $this->assertSame(AppointmentCalendarSyncState::Synced, $sync->state);
            $this->assertNotSame($original['id'], $sync->event_id);
            $this->assertSame('"replacement"', $sync->etag);
        } else {
            $this->assertSame([Operation::GetEvent], $operations);
            $this->assertSame(AppointmentCalendarSyncState::Failed, $sync->state);
            $this->assertSame('calendar_event_ownership_unverified', $sync->last_error);
            $this->assertSame($original['id'], $sync->event_id);
            $this->assertSame($original['etag'], $sync->etag);
            $this->assertSame($lastSyncedAuditId, $sync->last_synced_audit_id);
        }
    }

    #[TestWith([false], 'cancellation')]
    #[TestWith([true], 'reassignment')]
    public function test_tombstone_without_ownership_evidence_preserves_the_persisted_identity(bool $reassign): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $lastSyncedAuditId = $sync->last_synced_audit_id;
        $tombstone = ['id' => $original['id'], 'status' => 'cancelled'];
        $transport->events[self::CalendarA][$original['id']] = $tombstone;
        $this->revise($sync, $reassign
            ? ['professional_id' => $this->professional($sync, self::CalendarB)->id]
            : ['status' => 'cancelled']);

        $engine->handle($sync->id);

        $sync->refresh();
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent], $transport->operations());
        $this->assertSame([self::CalendarA => [$original['id'] => $tombstone]], $transport->events);
        $this->assertSame(AppointmentCalendarSyncState::Failed, $sync->state);
        $this->assertSame('calendar_event_ownership_unverified', $sync->last_error);
        $this->assertSame(CalendarRepresentationState::Present, $sync->representation_state);
        $this->assertSame(self::CalendarA, $sync->calendar_id);
        $this->assertSame($original['id'], $sync->event_id);
        $this->assertSame($original['etag'], $sync->etag);
        $this->assertSame($lastSyncedAuditId, $sync->last_synced_audit_id);
    }

    #[TestWith([null], 'organizer omitted')]
    #[TestWith([['email' => self::CalendarA]], 'organizer self omitted')]
    #[TestWith([['email' => self::CalendarB, 'self' => false]], 'organizer is not this calendar')]
    public function test_private_properties_alone_do_not_authorize_deletion_without_organizer_confirmation(?array $organizer): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $unverified = $original;
        unset($unverified['organizer']);
        if ($organizer !== null) {
            $unverified['organizer'] = $organizer;
        }
        $transport->events[self::CalendarA][$original['id']] = $unverified;
        $this->revise($sync, ['status' => 'cancelled']);

        $engine->handle($sync->id);

        $sync->refresh();
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent], $transport->operations());
        $this->assertSame(AppointmentCalendarSyncState::Failed, $sync->state);
        $this->assertSame('calendar_event_ownership_unverified', $sync->last_error);
        $this->assertSame($original['id'], $sync->event_id);
        $this->assertSame($original['etag'], $sync->etag);
        $this->assertSame($unverified, $transport->events[self::CalendarA][$original['id']]);
    }

    public function test_an_event_with_evidence_of_an_external_move_is_neither_deleted_nor_replaced(): void
    {
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $tombstone = $transport->write(self::CalendarA, $original['id'], array_replace($original, [
            'status' => 'cancelled',
            'organizer' => ['self' => false, 'email' => self::CalendarB],
        ]));
        $this->revise($sync, ['status' => 'cancelled']);

        $engine->handle($sync->id);

        $sync->refresh();
        $this->assertSame(AppointmentCalendarSyncState::Failed, $sync->state);
        $this->assertSame('calendar_event_ownership_unverified', $sync->last_error);
        $this->assertSame($original['id'], $sync->event_id);
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent], $transport->operations());
        $this->assertSame($tombstone, $transport->events[self::CalendarA][$original['id']]);
    }

    #[TestWith([false], 'cancellation')]
    #[TestWith([true], 'reassignment')]
    public function test_absent_readback_does_not_settle_an_obsolete_insert_even_after_its_deadline(bool $reassign): void
    {
        $this->freezeSecond();
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $transport->before = fn (CalendarSyncRequest $request): ?CalendarSyncResult => $request->operation === Operation::InsertEvent
            ? new CalendarSyncResult(Outcome::Uncertain)
            : null;
        $engine->handle($sync->id);
        $operation = $sync->fresh()->in_flight_operation;
        $this->revise($sync, $reassign
            ? ['professional_id' => $this->professional($sync, self::CalendarB)->id]
            : ['status' => 'cancelled']);
        $this->travel(31)->seconds();

        foreach ([31, 121, 1] as $advance) {
            $engine->handle($sync->id);
            $this->travel($advance)->seconds();
        }

        $sync->refresh();
        $this->assertSame(AppointmentCalendarSyncState::Failed, $sync->state);
        $this->assertSame(3, $sync->attempt_count);
        $this->assertSame('calendar_mutation_unresolved', $sync->last_error);
        $this->assertSame($operation, $sync->in_flight_operation);
        $this->assertSame($operation['event_id'], $sync->event_id);
        $this->assertSame(1, count(array_keys($transport->operations(), Operation::InsertEvent, true)));
        $this->assertNull($sync->last_synced_audit_id);

        $transport->apply($transport->requests[0]);
        $transport->before = null;
        $engine->handle($sync->id, reconcile: true);

        $this->assertSame([], $transport->events[self::CalendarA]);
        if ($reassign) {
            $this->assertPresent($transport, $sync, self::CalendarB);
        } else {
            $this->assertAbsent($sync);
        }
    }

    public function test_new_revision_during_external_execution_keeps_older_success_but_cannot_claim_convergence(): void
    {
        $sync = $this->syncRecord();
        $claimedAudit = $sync->desired_audit_id;
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $transport->after = function (CalendarSyncRequest $request, CalendarSyncResult $result) use ($sync, $engine): CalendarSyncResult {
            if ($request->operation === Operation::InsertEvent) {
                $before = $sync->fresh();
                $this->revise($sync, ['buffer_after_minutes' => 8]);
                $engine->handle($sync->id);
                $this->assertSame($before->claim_token, $sync->fresh()->claim_token);
            }

            return $result;
        };

        $engine->handle($sync->id);

        $sync->refresh();
        $this->assertSame(AppointmentCalendarSyncState::Pending, $sync->state);
        $this->assertSame(CalendarRepresentationState::Present, $sync->representation_state);
        $this->assertSame($claimedAudit, $sync->last_synced_audit_id);
        $this->assertSame(0, $sync->attempt_count);
        $this->assertSame([Operation::InsertEvent], $transport->operations());

        $engine->handle($sync->id);

        $this->assertPresent($transport, $sync);
        $this->assertSame([Operation::GetEvent, Operation::UpdateEvent], array_slice($transport->operations(), -2));
    }

    public function test_stale_worker_cannot_authorize_an_update_after_its_read(): void
    {
        $this->freezeSecond();
        $sync = $this->syncRecord();
        $transport = new FakeCalendarSyncTransport;
        $engine = $this->engine($transport);
        $engine->handle($sync->id);
        $original = $this->assertPresent($transport, $sync);
        $this->revise($sync, ['buffer_after_minutes' => 5]);
        $transport->after = function (CalendarSyncRequest $request, CalendarSyncResult $result) use ($sync, $engine, $transport): CalendarSyncResult {
            if ($request->operation === Operation::GetEvent) {
                $transport->after = null;
                $this->travel(301)->seconds();
                $engine->handle($sync->id);
            }

            return $result;
        };

        $engine->handle($sync->id);

        $this->assertNotSame($original['etag'], $this->assertPresent($transport, $sync)['etag']);
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent, Operation::GetEvent, Operation::UpdateEvent], $transport->operations());
    }

    private function engine(FakeCalendarSyncTransport $transport): SynchronizeAppointmentCalendar
    {
        return app(SynchronizeAppointmentCalendar::class, ['transport' => $transport]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function syncRecord(array $attributes = []): AppointmentCalendarSync
    {
        config(['calendar_sync.enabled' => true]);
        $appointment = Appointment::factory()->create($attributes);
        $appointment->professional->update(['google_calendar_id' => self::CalendarA]);
        $audit = AppointmentAudit::factory()->for($appointment)->create();

        return AppointmentCalendarSync::factory()->for($appointment)->for($audit, 'desiredAudit')->create()->refresh();
    }

    private function professional(AppointmentCalendarSync $sync, ?string $calendar): Professional
    {
        return Professional::factory()->create([
            'business_id' => $sync->appointment->service->business_id,
            'google_calendar_id' => $calendar,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function revise(AppointmentCalendarSync $sync, array $attributes): AppointmentAudit
    {
        return DB::transaction(function () use ($sync, $attributes): AppointmentAudit {
            $appointment = Appointment::query()->lockForUpdate()->findOrFail($sync->appointment_id);
            $appointment->update($attributes);
            $audit = AppointmentAudit::factory()->for($appointment)->create();
            app(RecordAppointmentCalendarSync::class)->handle($audit);

            return $audit;
        });
    }

    /** @return array<string, mixed> */
    private function assertPresent(FakeCalendarSyncTransport $transport, AppointmentCalendarSync $sync, string $calendar = self::CalendarA): array
    {
        $sync->refresh();
        $this->assertSame(AppointmentCalendarSyncState::Synced, $sync->state);
        $this->assertSame(CalendarRepresentationState::Present, $sync->representation_state);
        $this->assertSame($calendar, $sync->calendar_id);
        $this->assertSame($sync->desired_audit_id, $sync->last_synced_audit_id);
        $this->assertNull($sync->in_flight_operation);
        $this->assertNull($sync->claim_token);
        $this->assertCount(1, $transport->events[$calendar]);
        $event = $transport->events[$calendar][$sync->event_id];
        $this->assertSame($event['etag'], $sync->etag);
        $this->assertSame((string) $sync->desired_audit_id, $event['extendedProperties']['private']['audit_id']);

        return $event;
    }

    private function assertAbsent(AppointmentCalendarSync $sync): void
    {
        $sync->refresh();
        $this->assertSame(AppointmentCalendarSyncState::Synced, $sync->state);
        $this->assertSame(CalendarRepresentationState::Absent, $sync->representation_state);
        $this->assertSame($sync->desired_audit_id, $sync->last_synced_audit_id);
        $this->assertNull($sync->event_id);
        $this->assertNull($sync->etag);
        $this->assertNull($sync->in_flight_operation);
    }
}
