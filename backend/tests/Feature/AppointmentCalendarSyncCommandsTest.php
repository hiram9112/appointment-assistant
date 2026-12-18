<?php

namespace Tests\Feature;

use App\Application\Appointment\AppointmentCalendarSyncState as State;
use App\Application\Appointment\CalendarSyncOperation as Operation;
use App\Application\Appointment\CalendarSyncOutcome as Outcome;
use App\Application\Appointment\CalendarSyncResult;
use App\Application\Appointment\CalendarSyncTransport;
use App\Application\Appointment\SynchronizeAppointmentCalendar;
use App\Models\Appointment;
use App\Models\AppointmentAudit;
use App\Models\AppointmentCalendarSync;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Fixtures\FakeCalendarSyncTransport;
use Tests\TestCase;

class AppointmentCalendarSyncCommandsTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
    }

    public function test_initialization_previews_and_pages_future_confirmed_appointments_using_the_latest_valid_audit(): void
    {
        $this->travelTo('2030-01-01 09:00:00 UTC');
        config(['calendar_sync.enabled' => false]);
        $first = Appointment::factory()->create();
        AppointmentAudit::factory()->for($first)->create(['occurred_at' => now()->subMinute()]);
        $latest = AppointmentAudit::factory()->for($first)->create(['action' => 'rescheduled', 'occurred_at' => now()->subHour()]);
        $missing = Appointment::factory()->create();
        $inconsistent = Appointment::factory()->create();
        AppointmentAudit::factory()->for($inconsistent)->create();
        AppointmentAudit::factory()->for($inconsistent)->create(['action' => 'cancelled', 'after_state' => ['status' => 'cancelled']]);
        $lastAudit = AppointmentAudit::factory()->create();
        $past = Appointment::factory()->create(['starts_at' => now()->subHours(2), 'ends_at' => now()->subHour()]);
        AppointmentAudit::factory()->for($past)->create();
        $cancelled = Appointment::factory()->create(['status' => 'cancelled']);
        AppointmentAudit::factory()->for($cancelled)->create();
        $existing = AppointmentCalendarSync::factory()->create()->refresh();
        Queue::fake();

        $this->artisan('calendar:sync:initialize', ['--dry-run' => true, '--limit' => 2])
            ->expectsOutputToContain("Appointment {$first->id}: Would initialize using audit {$latest->id}.")
            ->expectsOutputToContain("Appointment {$missing->id}: Missing a valid audit")
            ->expectsOutput("Continue with --after-id={$missing->id}.")
            ->assertSuccessful();
        $this->assertDatabaseCount('appointment_calendar_syncs', 1);

        $this->artisan('calendar:sync:initialize', ['--limit' => 2])->assertSuccessful();
        $this->artisan('calendar:sync:initialize', ['--after-id' => $missing->id])
            ->expectsOutputToContain("Appointment {$inconsistent->id}: Missing a valid audit")
            ->expectsOutputToContain("Appointment {$lastAudit->appointment_id}: Initialized using audit {$lastAudit->id}.")
            ->expectsOutput('Appointments inspected: 2.')
            ->assertSuccessful();
        $this->artisan('calendar:sync:initialize')
            ->expectsOutput('Appointments inspected: 2.')
            ->assertSuccessful();

        $this->assertSame($latest->id, $first->calendarSync()->sole()->desired_audit_id);
        $this->assertSame($lastAudit->id, $lastAudit->appointment->calendarSync()->sole()->desired_audit_id);
        $this->assertSame($existing->getAttributes(), $existing->fresh()->getAttributes());
        $this->assertDatabaseCount('appointment_calendar_syncs', 3);
        $this->assertDatabaseCount('appointment_audits', 8);
        Queue::assertNothingPushed();
    }

    public function test_explicit_reconciliation_retries_a_failed_appointment_and_repairs_a_synced_one_after_routing_changes(): void
    {
        $transport = $this->enableFakeProvider();
        $sync = $this->routedRecord();
        $unrelated = AppointmentCalendarSync::factory()->create()->refresh();
        $transport->before = fn () => new CalendarSyncResult(Outcome::Rejected);
        app(SynchronizeAppointmentCalendar::class)->handle($sync->id);
        $this->assertSame(State::Failed, $sync->refresh()->state);
        $allocatedId = $sync->event_id;

        $transport->before = null;
        $this->artisan('calendar:sync:reconcile', ['appointment_id' => $sync->appointment_id])
            ->expectsOutputToContain('synced; attempts: 1.')
            ->assertSuccessful();
        $this->assertSame($allocatedId, $sync->refresh()->event_id);

        $sync->appointment->professional->update(['google_calendar_id' => 'corrected@example.test']);
        $this->artisan('calendar:sync:reconcile', ['appointment_id' => $sync->appointment_id])->assertSuccessful();

        $this->assertSame(State::Synced, $sync->refresh()->state);
        $this->assertSame('corrected@example.test', $sync->calendar_id);
        $this->assertNotSame($allocatedId, $sync->event_id);
        $this->assertSame([], $transport->events['original@example.test']);
        $this->assertSame([Operation::GetEvent, Operation::DeleteEvent, Operation::InsertEvent], array_slice($transport->operations(), -3));
        $this->assertSame($unrelated->getAttributes(), $unrelated->fresh()->getAttributes());
    }

    public function test_explicit_reconciliation_preserves_an_active_claim_and_respects_durable_backoff(): void
    {
        $this->freezeSecond();
        $transport = $this->enableFakeProvider();
        $sync = $this->routedRecord();
        $sync->update([
            'state' => State::Syncing, 'claim_token' => (string) Str::uuid(),
            'claimed_until' => now()->addMinutes(5), 'claimed_audit_id' => $sync->desired_audit_id,
            'attempt_count' => 1,
        ]);
        $active = $sync->refresh()->getAttributes();
        $this->artisan('calendar:sync:reconcile', ['appointment_id' => $sync->appointment_id])
            ->expectsOutputToContain('Another execution owns')
            ->assertFailed();
        $this->assertSame($active, $sync->fresh()->getAttributes());
        $this->assertSame([], $transport->requests);

        $this->travelTo($sync->claimed_until);
        $transport->before = fn () => new CalendarSyncResult(Outcome::Retryable);
        app(SynchronizeAppointmentCalendar::class)->handle($sync->id);
        $pending = $sync->fresh()->getAttributes();

        $this->artisan('calendar:sync:reconcile', ['appointment_id' => $sync->appointment_id])
            ->expectsOutputToContain('Revision backoff until:')
            ->assertFailed();

        $this->assertSame($pending, $sync->fresh()->getAttributes());
        $this->assertSame([Operation::InsertEvent], $transport->operations());
    }

    public function test_explicit_reconciliation_waits_for_the_provider_after_automatic_attempts_are_exhausted(): void
    {
        $this->travelTo('2030-01-01 09:00:00.500 UTC');
        $transport = $this->enableFakeProvider();
        $sync = $this->routedRecord();
        $engine = app(SynchronizeAppointmentCalendar::class);
        $transport->after = fn () => new CalendarSyncResult(Outcome::Uncertain);
        $engine->handle($sync->id);
        $operation = $sync->fresh()->in_flight_operation;

        $transport->after = null;
        $transport->before = fn () => new CalendarSyncResult(Outcome::Retryable);
        $this->travel(30)->seconds();
        $engine->handle($sync->id);

        $this->travel(120)->seconds();
        $transport->before = fn () => new CalendarSyncResult(Outcome::Retryable, retryAfterSeconds: 180);
        $engine->handle($sync->id);

        $sync->refresh();
        $this->assertSame(State::Failed, $sync->state);
        $this->assertSame(3, $sync->attempt_count);
        $this->assertNull($sync->next_attempt_at);
        $this->assertSame('2030-01-01T09:05:31+00:00', $sync->provider_retry_until->utc()->toAtomString());
        $this->assertSame($operation, $sync->in_flight_operation);

        $transport->before = null;
        $this->travelTo('2030-01-01 09:05:30.999 UTC');
        $this->artisan('calendar:sync:reconcile', ['appointment_id' => $sync->appointment_id])
            ->expectsOutputToContain('Provider retry delay until:')
            ->assertFailed();
        $this->assertSame($sync->getAttributes(), $sync->fresh()->getAttributes());
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent, Operation::GetEvent], $transport->operations());

        $this->travelTo('2030-01-01 09:05:31 UTC');
        $engine->handle($sync->id);
        $this->assertSame($sync->getAttributes(), $sync->fresh()->getAttributes());
        $this->artisan('calendar:sync:reconcile', ['appointment_id' => $sync->appointment_id])
            ->expectsOutputToContain('synced; attempts: 1.')
            ->assertSuccessful();

        $sync->refresh();
        $this->assertSame($operation['event_id'], $sync->event_id);
        $this->assertNull($sync->provider_retry_until);
        $this->assertNull($sync->in_flight_operation);
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent, Operation::GetEvent, Operation::GetEvent], $transport->operations());
    }

    public function test_invalid_bounds_and_appointment_ids_are_rejected_without_writing(): void
    {
        $appointment = Appointment::factory()->create();

        $this->artisan('calendar:sync:initialize', ['--limit' => 1001])->assertExitCode(2);
        $this->artisan('calendar:sync:initialize', ['--after-id' => -1])->assertExitCode(2);
        $this->artisan('calendar:sync:reconcile', ['appointment_id' => 'invalid'])->assertExitCode(2);
        $this->artisan('calendar:sync:reconcile', ['appointment_id' => $appointment->id])
            ->expectsOutputToContain('No Calendar synchronization record exists')
            ->assertFailed();

        $this->assertDatabaseCount('appointment_calendar_syncs', 0);
    }

    private function routedRecord(): AppointmentCalendarSync
    {
        $sync = AppointmentCalendarSync::factory()->create();
        $sync->appointment->professional->update(['google_calendar_id' => 'original@example.test']);

        return $sync;
    }

    private function enableFakeProvider(): FakeCalendarSyncTransport
    {
        config([
            'calendar_sync.enabled' => true, 'calendar_sync.max_attempts' => 3,
            'calendar_sync.retry_delays_seconds' => [30, 120], 'calendar_sync.claim_seconds' => 300,
            'queue.connections.redis.retry_after' => 270,
        ]);
        $transport = new FakeCalendarSyncTransport;
        $this->app->instance(CalendarSyncTransport::class, $transport);

        return $transport;
    }
}
