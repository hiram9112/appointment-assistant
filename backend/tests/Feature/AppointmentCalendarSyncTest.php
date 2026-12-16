<?php

namespace Tests\Feature;

use App\Application\Appointment\AppointmentCalendarSyncState;
use App\Application\Appointment\CalendarRepresentationState;
use App\Models\Appointment;
use App\Models\AppointmentAudit;
use App\Models\AppointmentCalendarSync;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AppointmentCalendarSyncTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_migrations_preserve_existing_appointments_and_audits_without_scheduling_work(): void
    {
        $routingMigration = require database_path('migrations/2026_12_15_160326_add_google_calendar_id_to_professionals_table.php');
        $syncMigration = require database_path('migrations/2026_12_15_160327_create_appointment_calendar_syncs_table.php');
        $providerRetryMigration = require database_path('migrations/2026_12_16_114624_add_provider_retry_until_to_appointment_calendar_syncs_table.php');
        $audit = AppointmentAudit::factory()->create()->refresh();
        $appointment = $audit->appointment;
        $syncMigration->down();
        $routingMigration->down();

        $routingMigration->up();
        $syncMigration->up();

        $this->assertSame($appointment->getAttributes(), $appointment->fresh()->getAttributes());
        $this->assertSame($audit->getAttributes(), $audit->fresh()->getAttributes());
        $this->assertNull($appointment->professional->google_calendar_id);
        $this->assertDatabaseCount('appointment_calendar_syncs', 0);

        $sync = $appointment->calendarSync()->create(['desired_audit_id' => $audit->id])->refresh();
        $this->assertTrue($sync->appointment->is($appointment));
        $this->assertTrue($sync->desiredAudit->is($audit));
        $this->assertSame(AppointmentCalendarSyncState::Pending, $sync->state);
        $this->assertSame(CalendarRepresentationState::Absent, $sync->representation_state);
        $this->assertSame(0, $sync->attempt_count);
        $this->assertNotNull($sync->created_at);
        $this->assertNotNull($sync->updated_at);

        $previousAttributes = $sync->getAttributes();
        $providerRetryMigration->up();

        $this->assertSame($previousAttributes + ['provider_retry_until' => null], $sync->fresh()->getAttributes());
    }

    public function test_postgresql_allows_at_most_one_sync_record_per_appointment(): void
    {
        $sync = AppointmentCalendarSync::factory()->create();
        $newAudit = AppointmentAudit::factory()->for($sync->appointment)->create();

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23505');
        DB::transaction(fn () => $sync->appointment->calendarSync()->create(['desired_audit_id' => $newAudit->id]));
    }

    public function test_postgresql_rejects_reuse_of_an_allocated_external_identity_for_another_appointment(): void
    {
        $identity = [
            'representation_state' => CalendarRepresentationState::Allocated,
            'calendar_id' => 'fake-calendar@example.test',
            'event_id' => 'f71a0123',
        ];
        AppointmentCalendarSync::factory()->create($identity);
        $otherSync = AppointmentCalendarSync::factory()->create();

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23505');
        DB::transaction(fn () => $otherSync->update($identity));
    }

    #[TestWith(['desired_audit_id'])]
    #[TestWith(['last_synced_audit_id'])]
    #[TestWith(['claimed_audit_id'])]
    #[TestWith(['in_flight_operation'])]
    public function test_postgresql_rejects_audit_references_from_another_appointment(string $column): void
    {
        $sync = AppointmentCalendarSync::factory()->create();
        $foreignAudit = AppointmentAudit::factory()->create();
        $attributes = $this->claimAttributes($sync->desired_audit_id);
        $attributes[$column] = $column === 'in_flight_operation' ? $this->operation($foreignAudit->id) : $foreignAudit->id;

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23503');
        DB::transaction(fn () => $sync->update($attributes));
    }

    #[TestWith([['state' => 'unknown']])]
    #[TestWith([['representation_state' => 'unknown']])]
    #[TestWith([['state' => 'syncing']])]
    #[TestWith([['state' => 'synced']])]
    #[TestWith([['claim_token' => '96ebb272-34ab-4b19-a457-4a38339f8744']])]
    #[TestWith([['attempt_count' => -1]])]
    #[TestWith([['state' => 'failed', 'next_attempt_at' => '2030-01-01 10:00:00+00']])]
    #[TestWith([['last_synced_at' => '2030-01-01 10:00:00+00']])]
    #[TestWith([['calendar_id' => 'outside-state@example.test']])]
    #[TestWith([['representation_state' => 'allocated', 'event_id' => 'f71a0123']])]
    #[TestWith([['representation_state' => 'present', 'calendar_id' => 'missing-event@example.test']])]
    public function test_postgresql_rejects_inconsistent_sync_states(array $attributes): void
    {
        $sync = AppointmentCalendarSync::factory()->create();

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23514');
        DB::transaction(fn () => DB::table('appointment_calendar_syncs')->where('id', $sync->id)->update($attributes));
    }

    #[TestWith([['calendar_id' => 'different-calendar@example.test']])]
    #[TestWith([['expected_etag' => null]])]
    #[TestWith([['operation_id' => null]])]
    #[TestWith([['started_at' => 1893491700.5]])]
    #[TestWith([['deadline_at' => 1893491700]])]
    #[TestWith([['deadline_at' => 'not-a-timestamp']])]
    #[TestWith([['started_at' => 1_000_000_000, 'deadline_at' => 999_999_999]])]
    #[TestWith([['payload' => ['summary' => 'Appointment data']]])]
    public function test_postgresql_rejects_invalid_in_flight_operation_metadata(array $changes): void
    {
        $sync = AppointmentCalendarSync::factory()->create();
        $attributes = $this->claimAttributes($sync->desired_audit_id);
        $attributes['in_flight_operation'] = array_replace($this->operation($sync->desired_audit_id), $changes);

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23514');
        DB::transaction(fn () => $sync->update($attributes));
    }

    public function test_postgresql_accepts_a_deadline_with_more_digits_than_the_start_time(): void
    {
        $sync = AppointmentCalendarSync::factory()->create();
        $operation = array_replace($this->operation($sync->desired_audit_id), [
            'started_at' => 999_999_999,
            'deadline_at' => 1_000_000_000,
        ]);

        $sync->update([
            ...$this->claimAttributes($sync->desired_audit_id),
            'in_flight_operation' => $operation,
        ]);

        $storedOperation = $sync->fresh()->in_flight_operation;
        $this->assertSame(999_999_999, $storedOperation['started_at']);
        $this->assertSame(1_000_000_000, $storedOperation['deadline_at']);
    }

    public function test_external_identity_claim_and_operation_survive_a_new_desired_revision(): void
    {
        $sync = AppointmentCalendarSync::factory()->create();
        $original = $sync->desiredAudit;
        $desired = AppointmentAudit::factory()->for($sync->appointment)->create();
        $operation = $this->operation($original->id);

        $sync->update([
            ...$this->claimAttributes($original->id),
            'desired_audit_id' => $desired->id,
            'attempt_count' => 2,
            'in_flight_operation' => $operation,
        ]);

        $sync->refresh();
        $this->assertTrue($sync->desiredAudit->is($desired));
        $this->assertTrue($sync->lastSyncedAudit->is($original));
        $this->assertTrue($sync->claimedAudit->is($original));
        $this->assertSame(AppointmentCalendarSyncState::Syncing, $sync->state);
        $this->assertSame(CalendarRepresentationState::Present, $sync->representation_state);
        $this->assertSame('fake-calendar@example.test', $sync->calendar_id);
        $this->assertSame('f71a0123', $sync->event_id);
        $this->assertSame('"provider-version"', $sync->etag);
        $this->assertSame('96ebb272-34ab-4b19-a457-4a38339f8744', $sync->claim_token);
        $this->assertSame('2030-01-01T10:00:00+00:00', $sync->claimed_until->format(DATE_ATOM));
        $this->assertSame('2030-01-01T09:30:00+00:00', $sync->last_synced_at->format(DATE_ATOM));
        $this->assertSame(2, $sync->attempt_count);
        $storedOperation = $sync->in_flight_operation;
        ksort($storedOperation);
        ksort($operation);
        $this->assertSame($operation, $storedOperation);
        $this->assertArrayNotHasKey('calendar_sync', $sync->appointment->load('calendarSync')->toArray());
    }

    public function test_postgresql_rejects_synced_state_for_an_outdated_revision(): void
    {
        $sync = AppointmentCalendarSync::factory()->create();
        $previousAudit = $sync->desiredAudit;
        $desired = AppointmentAudit::factory()->for($sync->appointment)->create();

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23514');
        DB::transaction(fn () => $sync->update([
            'state' => AppointmentCalendarSyncState::Synced,
            'desired_audit_id' => $desired->id,
            'last_synced_audit_id' => $previousAudit->id,
            'last_synced_at' => '2030-01-01T10:00:00+00:00',
        ]));
    }

    public function test_pending_retry_persists_its_schedule_and_diagnostic_without_a_claim(): void
    {
        $sync = AppointmentCalendarSync::factory()->create();

        $sync->update([
            'attempt_count' => 1,
            'next_attempt_at' => '2030-01-01T10:00:30+00:00',
            'last_error' => 'provider_rate_limited',
        ]);

        $sync->refresh();
        $this->assertSame(AppointmentCalendarSyncState::Pending, $sync->state);
        $this->assertSame(1, $sync->attempt_count);
        $this->assertSame('2030-01-01T10:00:30+00:00', $sync->next_attempt_at->format(DATE_ATOM));
        $this->assertSame('provider_rate_limited', $sync->last_error);
        $this->assertNull($sync->claimed_audit_id);
    }

    public function test_unresolved_insert_remains_attached_to_the_allocated_identity_after_a_failure(): void
    {
        $sync = AppointmentCalendarSync::factory()->create();
        $operation = $this->operation($sync->desired_audit_id);
        $operation['type'] = 'insert_event';
        unset($operation['expected_etag']);

        $sync->update([
            'state' => AppointmentCalendarSyncState::Failed,
            'representation_state' => CalendarRepresentationState::Allocated,
            'calendar_id' => $operation['calendar_id'],
            'event_id' => $operation['event_id'],
            'in_flight_operation' => $operation,
            'last_error' => 'provider_outcome_unresolved',
        ]);

        $sync->refresh();
        $this->assertSame('provider_outcome_unresolved', $sync->last_error);
        $this->assertSame($operation['operation_id'], $sync->in_flight_operation['operation_id']);
        $this->assertNull($sync->claim_token);
        $this->assertNull($sync->etag);
    }

    public function test_cancelled_appointment_can_be_synced_without_an_external_representation(): void
    {
        $appointment = Appointment::factory()->create(['status' => 'cancelled']);
        $audit = AppointmentAudit::factory()->for($appointment)->create(['action' => 'cancelled', 'after_state' => ['status' => 'cancelled']]);

        $sync = $appointment->calendarSync()->create([
            'state' => AppointmentCalendarSyncState::Synced,
            'desired_audit_id' => $audit->id,
            'last_synced_audit_id' => $audit->id,
            'last_synced_at' => '2030-01-01T10:00:00+00:00',
        ])->refresh();

        $this->assertSame(AppointmentCalendarSyncState::Synced, $sync->state);
        $this->assertSame(CalendarRepresentationState::Absent, $sync->representation_state);
        $this->assertNull($sync->event_id);
        $this->assertNull($sync->in_flight_operation);
    }

    private function claimAttributes(int $auditId): array
    {
        return [
            'state' => AppointmentCalendarSyncState::Syncing,
            'representation_state' => CalendarRepresentationState::Present,
            'calendar_id' => 'fake-calendar@example.test',
            'event_id' => 'f71a0123',
            'etag' => '"provider-version"',
            'claim_token' => '96ebb272-34ab-4b19-a457-4a38339f8744',
            'claimed_until' => '2030-01-01T10:00:00+00:00',
            'claimed_audit_id' => $auditId,
            'last_synced_audit_id' => $auditId,
            'last_synced_at' => '2030-01-01T09:30:00+00:00',
        ];
    }

    private function operation(int $auditId): array
    {
        return [
            'operation_id' => 'attempt-42',
            'type' => 'update_event',
            'calendar_id' => 'fake-calendar@example.test',
            'event_id' => 'f71a0123',
            'audit_id' => $auditId,
            'expected_etag' => '"provider-version"',
            'started_at' => 1893491700,
            'deadline_at' => 1893491730,
        ];
    }
}
