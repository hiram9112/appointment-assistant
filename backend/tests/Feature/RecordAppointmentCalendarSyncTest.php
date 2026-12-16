<?php

namespace Tests\Feature;

use App\Application\Appointment\AppointmentCalendarSyncReady;
use App\Application\Appointment\AppointmentCalendarSyncState;
use App\Application\Appointment\CalendarRepresentationState;
use App\Application\Appointment\RecordAppointmentCalendarSync;
use App\Models\Appointment;
use App\Models\AppointmentAudit;
use App\Models\AppointmentCalendarSync;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RecordAppointmentCalendarSyncTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[TestWith([false], 'same audit')]
    #[TestWith([true], 'older audit')]
    public function test_replayed_audit_leaves_the_desired_revision_and_retry_metadata_unchanged(bool $older): void
    {
        $olderAudit = AppointmentAudit::factory()->create();
        $desired = AppointmentAudit::factory()->for($olderAudit->appointment)->create();
        $sync = AppointmentCalendarSync::factory()->for($olderAudit->appointment)
            ->for($desired, 'desiredAudit')->create([
                'attempt_count' => 1,
                'next_attempt_at' => now()->addMinutes(10),
                'last_error' => 'provider_rate_limited',
            ])->refresh();
        Event::fake([AppointmentCalendarSyncReady::class]);
        $this->travel(1)->minute();

        $this->register($older ? $olderAudit : $desired);

        $this->assertSame($sync->getAttributes(), $sync->fresh()->getAttributes());
        Event::assertNotDispatched(AppointmentCalendarSyncReady::class);
    }

    #[TestWith([AppointmentCalendarSyncState::Synced])]
    #[TestWith([AppointmentCalendarSyncState::Failed])]
    #[TestWith([AppointmentCalendarSyncState::Pending])]
    public function test_new_revision_is_eligible_immediately_and_keeps_the_last_success(AppointmentCalendarSyncState $state): void
    {
        $sync = AppointmentCalendarSync::factory()->create();
        $previousAuditId = $sync->desired_audit_id;
        $lastSyncedAt = '2030-01-01 09:00:00+00';
        $sync->update([
            'state' => $state,
            'last_synced_audit_id' => $previousAuditId,
            'last_synced_at' => $lastSyncedAt,
            'attempt_count' => 3,
            'next_attempt_at' => $state === AppointmentCalendarSyncState::Pending ? '2030-01-01 10:00:00+00' : null,
            'last_error' => $state === AppointmentCalendarSyncState::Synced ? null : 'provider_rate_limited',
        ]);
        $desired = AppointmentAudit::factory()->for($sync->appointment)->create();

        $this->register($desired);

        $this->assertDatabaseHas('appointment_calendar_syncs', [
            'id' => $sync->id,
            'desired_audit_id' => $desired->id,
            'last_synced_audit_id' => $previousAuditId,
            'last_synced_at' => $lastSyncedAt,
            'state' => 'pending',
            'attempt_count' => 0,
            'next_attempt_at' => null,
            'last_error' => null,
        ]);
    }

    public function test_new_revision_preserves_an_active_claim_and_unresolved_provider_operation(): void
    {
        $this->travelTo('2030-01-01 10:00:00 UTC');
        $sync = AppointmentCalendarSync::factory()->create();
        $claimedAuditId = $sync->desired_audit_id;
        $sync->update([
            'state' => AppointmentCalendarSyncState::Syncing,
            'claim_token' => '96ebb272-34ab-4b19-a457-4a38339f8744',
            'claimed_until' => now()->addMinutes(5),
            'claimed_audit_id' => $claimedAuditId,
            'attempt_count' => 2,
            'representation_state' => CalendarRepresentationState::Present,
            'calendar_id' => 'fake-calendar@example.test',
            'event_id' => 'f71a0123',
            'etag' => '"provider-version"',
            'in_flight_operation' => [
                'operation_id' => 'attempt-42',
                'type' => 'update_event',
                'calendar_id' => 'fake-calendar@example.test',
                'event_id' => 'f71a0123',
                'audit_id' => $claimedAuditId,
                'expected_etag' => '"provider-version"',
                'started_at' => now()->timestamp,
                'deadline_at' => now()->addSeconds(30)->timestamp,
            ],
        ]);
        $previous = $sync->refresh()->getAttributes();
        $desired = AppointmentAudit::factory()->for($sync->appointment)->create();

        $this->register($desired);

        $this->assertSame(array_replace($previous, [
            'desired_audit_id' => $desired->id,
            'attempt_count' => 0,
        ]), $sync->fresh()->getAttributes());
    }

    private function register(AppointmentAudit $audit): void
    {
        DB::transaction(function () use ($audit): void {
            Appointment::query()->lockForUpdate()->findOrFail($audit->appointment_id);
            app(RecordAppointmentCalendarSync::class)->handle($audit);
        });
    }
}
