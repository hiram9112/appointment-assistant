<?php

namespace Tests\Feature;

use App\Application\Appointment\AppointmentCalendarSyncReady;
use App\Application\Appointment\AppointmentCalendarSyncState as State;
use App\Application\Appointment\CalendarSyncOperation as Operation;
use App\Application\Appointment\CalendarSyncOutcome as Outcome;
use App\Application\Appointment\CalendarSyncRequest;
use App\Application\Appointment\CalendarSyncResult;
use App\Application\Appointment\CalendarSyncTransport;
use App\Application\Appointment\RecordAppointmentCalendarSync;
use App\Application\Appointment\SynchronizeAppointmentCalendar;
use App\Jobs\ProcessConversationTurn;
use App\Jobs\SendWhatsAppMessage;
use App\Jobs\SyncAppointmentCalendar;
use App\Models\Appointment;
use App\Models\AppointmentAudit;
use App\Models\AppointmentCalendarSync;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Fixtures\FakeCalendarSyncTransport;
use Tests\TestCase;

class AppointmentCalendarSyncRuntimeTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
    }

    public function test_redis_worker_recovers_lost_dispatch_and_an_interrupted_insert_without_authorizing_the_concurrent_duplicate(): void
    {
        $this->travelTo('2030-01-01 09:00:00 UTC');
        $transport = $this->enableFakeProvider();
        $prefix = 'calendar-runtime-test-'.Str::uuid().':';
        config(['database.redis.options.prefix' => $prefix]);
        /** @var RedisQueue $redis */
        $redis = Queue::connection('redis');
        $appointment = Appointment::factory()->create();
        $appointment->professional->update(['google_calendar_id' => 'fake-calendar@example.test']);
        $audit = AppointmentAudit::factory()->for($appointment)->create();
        $authoritativeState = $appointment->refresh()->getAttributes();

        try {
            DB::transaction(function () use ($audit, $redis): void {
                $this->register($audit);
                $this->assertSame(0, $redis->pendingSize('calendar-sync'));
            });
            $sync = $appointment->calendarSync()->sole();
            $this->assertSame(1, $redis->pendingSize('calendar-sync'));
            $this->assertSame([], $transport->requests);
            $redis->clear('calendar-sync');

            $redis->push(new ProcessConversationTurn(1), queue: 'default');
            $redis->push(new SendWhatsAppMessage(1), queue: 'whatsapp-delivery');
            $this->runScheduleTick();
            $this->assertSame(1, $redis->pendingSize('calendar-sync'));
            $redis->push(new SyncAppointmentCalendar($sync->id), queue: 'calendar-sync');
            $duplicate = null;
            $claimToken = null;
            $transport->after = function () use ($sync, $prefix, &$duplicate, &$claimToken): CalendarSyncResult {
                $claimToken = $sync->fresh()->claim_token;
                $duplicate = $this->workConcurrentDuplicate($prefix);

                throw new RuntimeException('Calendar worker interrupted after the fake provider wrote the event.');
            };
            $this->workCalendarQueue();
            $sync->refresh();
            $this->assertSame(['exit' => 0, 'requests' => 0], $duplicate);
            $this->assertNotNull($claimToken);
            $this->assertSame($claimToken, $sync->claim_token);
            $this->assertSame(State::Syncing, $sync->state);
            $this->assertSame(1, $sync->attempt_count);
            $this->assertSame('insert_event', $sync->in_flight_operation['type']);
            $eventId = $sync->event_id;

            $this->runScheduleTick();
            $this->assertSame(0, $redis->pendingSize('calendar-sync'));
            $this->travelTo($sync->claimed_until);
            $this->runScheduleTick();
            $this->assertSame(1, $redis->pendingSize('calendar-sync'));
            $transport->after = null;
            $this->workCalendarQueue();
            $this->runScheduleTick();

            $sync->refresh();
            $this->assertSame(State::Synced, $sync->state);
            $this->assertSame(2, $sync->attempt_count);
            $this->assertSame($eventId, $sync->event_id);
            $this->assertNull($sync->in_flight_operation);
            $this->assertSame([Operation::InsertEvent, Operation::GetEvent], $transport->operations());
            $this->assertSame(0, $redis->pendingSize('calendar-sync'));
            $this->assertSame(1, $redis->pendingSize('default'));
            $this->assertSame(1, $redis->pendingSize('whatsapp-delivery'));
            $this->assertSame($authoritativeState, $appointment->fresh()->getAttributes());
            $this->assertDatabaseCount('appointment_audits', 1);
            $this->assertDatabaseCount('conversations', 0);
            $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
        } finally {
            foreach (['calendar-sync', 'default', 'whatsapp-delivery'] as $queue) {
                $redis->clear($queue);
            }
        }
    }

    #[TestWith([null, 30], 'local delay')]
    #[TestWith([10, 30], 'shorter provider delay')]
    #[TestWith([90, 90], 'longer provider delay')]
    public function test_durable_retry_delays_and_exhaustion_apply_even_to_duplicate_jobs(?int $providerDelay, int $firstDelay): void
    {
        $this->freezeSecond();
        $transport = $this->enableFakeProvider();
        $sync = $this->record();
        $transport->before = fn (CalendarSyncRequest $request): ?CalendarSyncResult => $request->operation === Operation::InsertEvent
            ? new CalendarSyncResult(Outcome::Retryable, retryAfterSeconds: $providerDelay)
            : null;
        $job = new SyncAppointmentCalendar($sync->id);
        $engine = app(SynchronizeAppointmentCalendar::class);
        Queue::fake();
        Log::spy();

        $job->handle($engine);
        $this->assertSame(now()->timestamp + 30, $sync->refresh()->next_attempt_at->timestamp);
        $this->assertSame($providerDelay === null ? null : now()->timestamp + $providerDelay, $sync->provider_retry_until?->timestamp);
        $this->travel($firstDelay - 1)->seconds();
        $job->handle($engine);
        $this->runScheduleTick();
        Queue::assertNothingPushed();
        $this->assertSame([Operation::InsertEvent], $transport->operations());

        $this->travel(1)->second();
        $this->runScheduleTick();
        Queue::assertPushedOn('calendar-sync', SyncAppointmentCalendar::class, fn (SyncAppointmentCalendar $queued) => $queued->syncId === $sync->id && $queued->connection === 'redis');
        $job->handle($engine);
        $this->assertSame(2, $sync->refresh()->attempt_count);
        $this->assertSame(now()->timestamp + 120, $sync->next_attempt_at->timestamp);

        $this->travelTo($sync->next_attempt_at);
        $job->handle($engine);
        $job->handle($engine);
        $this->runScheduleTick();

        $this->assertSame(3, $sync->refresh()->attempt_count);
        $this->assertSame(State::Failed, $sync->state);
        $this->assertNull($sync->next_attempt_at);
        $this->assertSame(3, count(array_keys($transport->operations(), Operation::InsertEvent, true)));
        Queue::assertCount(1);
        Log::shouldHaveReceived('warning')->with('Calendar synchronization attempt did not converge.', [
            'sync_id' => $sync->id, 'appointment_id' => $sync->appointment_id, 'audit_id' => $sync->desired_audit_id,
            'attempt_count' => 3, 'max_attempts' => 3, 'state' => 'failed', 'next_attempt_at' => null,
            'provider_retry_until' => $sync->provider_retry_until?->toAtomString(),
            'operation_id' => null, 'reason' => 'calendar_mutation_rejected',
        ])->once();
    }

    #[TestWith([180, true], 'revision changes before provider responds')]
    #[TestWith([180, false], 'revision changes after provider responds')]
    #[TestWith([10, false], 'provider delay is shorter than the old local backoff')]
    #[TestWith([null, false], 'local backoff expires with the old revision')]
    public function test_new_revision_keeps_evidence_and_provider_delay_but_resets_local_backoff(?int $providerDelay, bool $registerDuringMutation): void
    {
        $this->freezeSecond();
        $transport = $this->enableFakeProvider();
        $sync = $this->record();
        $oldAuditId = $sync->desired_audit_id;
        $audit = AppointmentAudit::factory()->for($sync->appointment)->create();
        Queue::fake([SyncAppointmentCalendar::class]);
        $operation = null;
        $transport->after = function (CalendarSyncRequest $request) use ($sync, $audit, $providerDelay, $registerDuringMutation, &$operation): CalendarSyncResult {
            $this->assertSame(Operation::InsertEvent, $request->operation);
            $operation = $sync->fresh()->in_flight_operation;
            if ($registerDuringMutation) {
                $this->register($audit);
            }

            return new CalendarSyncResult(Outcome::Uncertain, retryAfterSeconds: $providerDelay);
        };
        $job = new SyncAppointmentCalendar($sync->id);
        $engine = app(SynchronizeAppointmentCalendar::class);

        $job->handle($engine);
        if (! $registerDuringMutation) {
            $this->assertNotNull($sync->fresh()->next_attempt_at);
            $this->register($audit);
        }

        $sync->refresh();
        $this->assertSame(State::Pending, $sync->state);
        $this->assertSame(0, $sync->attempt_count);
        $this->assertNull($sync->next_attempt_at);
        $this->assertSame($oldAuditId, $operation['audit_id']);
        $this->assertSame($operation, $sync->in_flight_operation);
        $this->assertSame($audit->id, $sync->desired_audit_id);
        $eventId = $sync->event_id;
        Queue::assertPushedOnce(SyncAppointmentCalendar::class);

        $transport->after = null;
        if ($providerDelay !== null) {
            $unrelated = $this->record();
            $this->assertSame(now()->timestamp + $providerDelay, $sync->provider_retry_until->timestamp);
            $this->travel($providerDelay - 1)->seconds();
            $job->handle($engine);
            $this->assertSame([Operation::InsertEvent], $transport->operations());
            $this->assertSame($sync->getAttributes(), $sync->fresh()->getAttributes());
            (new SyncAppointmentCalendar($unrelated->id))->handle($engine);
            $this->assertSame(State::Synced, $unrelated->fresh()->state);
            $this->travel(1)->second();
        }
        $job->handle($engine);

        $this->assertSame(State::Synced, $sync->refresh()->state);
        $this->assertSame($sync->desired_audit_id, $sync->last_synced_audit_id);
        $this->assertSame($eventId, $sync->event_id);
        $this->assertSame(1, $sync->attempt_count);
        $this->assertSame([Operation::InsertEvent, Operation::GetEvent, Operation::UpdateEvent], array_map(
            fn (CalendarSyncRequest $request) => $request->operation,
            array_values(array_filter($transport->requests, fn (CalendarSyncRequest $request) => $request->syncId === $sync->id)),
        ));
    }

    #[TestWith([Operation::InsertEvent, Outcome::Conflict])]
    #[TestWith([Operation::GetEvent, Outcome::Missing])]
    public function test_retry_hint_prevents_extra_requests_in_the_same_attempt(Operation $operation, Outcome $outcome): void
    {
        $this->freezeSecond();
        $transport = $this->enableFakeProvider();
        $sync = $this->record();
        $engine = app(SynchronizeAppointmentCalendar::class);
        if ($operation === Operation::GetEvent) {
            $engine->handle($sync->id);
        }
        $transport->before = fn (CalendarSyncRequest $request) => $request->operation === $operation
            ? new CalendarSyncResult($outcome, retryAfterSeconds: 180)
            : null;
        $requestCount = count($transport->requests);

        $engine->handle($sync->id, reconcile: true);

        $this->assertSame([$operation], array_slice($transport->operations(), $requestCount));
        $this->assertSame(State::Pending, $sync->refresh()->state);
        $this->assertSame(now()->timestamp + 180, $sync->provider_retry_until->timestamp);
    }

    #[TestWith([false, true, 270, 300], 'disabled')]
    #[TestWith([true, false, 270, 300], 'no provider transport')]
    #[TestWith([true, true, 240, 300], 'reservation too short')]
    #[TestWith([true, true, 270, 270], 'lease too short')]
    public function test_disabled_or_misconfigured_runtime_leaves_work_untouched(bool $enabled, bool $hasTransport, int $reservation, int $lease): void
    {
        $transport = $hasTransport ? $this->enableFakeProvider() : null;
        config(['calendar_sync.enabled' => $enabled, 'queue.connections.redis.retry_after' => $reservation, 'calendar_sync.claim_seconds' => $lease]);
        $sync = $this->record();
        $before = $sync->getAttributes();
        Queue::fake();

        AppointmentCalendarSyncReady::dispatch($sync->id);
        $this->runScheduleTick();
        (new SyncAppointmentCalendar($sync->id))->handle(app(SynchronizeAppointmentCalendar::class));

        Queue::assertNothingPushed();
        $this->assertSame($before, $sync->fresh()->getAttributes());
        $this->assertSame([], $transport?->requests ?? []);
    }

    public function test_bounded_scan_rotates_past_pending_work_and_discovers_corrected_routing(): void
    {
        $this->freezeSecond();
        $transport = $this->enableFakeProvider();
        config(['calendar_sync.reconciliation_batch_size' => 1]);
        $unrouted = $this->record(routed: false);
        $first = $this->record();
        $second = $this->record();
        $cancelled = $this->record(routed: false);
        $cancelled->appointment->update(['status' => 'cancelled']);
        $delayed = $this->record();
        $delayed->update(['next_attempt_at' => now()->addHour()]);
        $failed = $this->record();
        $failed->update(['state' => State::Failed]);
        Queue::fake([SyncAppointmentCalendar::class]);

        (new SyncAppointmentCalendar($unrouted->id))->handle(app(SynchronizeAppointmentCalendar::class));
        $this->runScheduleTick();
        $this->runScheduleTick();
        $this->runScheduleTick();
        $this->runScheduleTick();
        $unrouted->appointment->professional->update(['google_calendar_id' => 'corrected@example.test']);
        $this->runScheduleTick();

        $this->assertSame([$first->id, $second->id, $cancelled->id, $unrouted->id], Queue::pushed(SyncAppointmentCalendar::class)->pluck('syncId')->all());
        $this->assertSame(0, $unrouted->fresh()->attempt_count);
        $this->assertSame([], $transport->requests);
    }

    private function record(bool $routed = true): AppointmentCalendarSync
    {
        $sync = AppointmentCalendarSync::factory()->create()->refresh();
        if ($routed) {
            $sync->appointment->professional->update(['google_calendar_id' => "{$sync->id}@example.test"]);
        }

        return $sync;
    }

    private function register(AppointmentAudit $audit): void
    {
        DB::transaction(function () use ($audit): void {
            Appointment::query()->lockForUpdate()->findOrFail($audit->appointment_id);
            app(RecordAppointmentCalendarSync::class)->handle($audit);
        });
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

    private function workCalendarQueue(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'redis', '--queue' => 'calendar-sync', '--once' => true, '--timeout' => 240,
        ])->assertSuccessful();
    }

    /** @return array{exit: int, requests: int} */
    private function workConcurrentDuplicate(string $prefix): array
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Illuminate\Support\Carbon::setTestNow($argv[2]);
            config(['calendar_sync.enabled' => true, 'calendar_sync.claim_seconds' => 300,
                'queue.connections.redis.retry_after' => 270, 'database.redis.options.prefix' => $argv[1]]);
            $transport = new Tests\Fixtures\FakeCalendarSyncTransport;
            $app->instance(App\Application\Appointment\CalendarSyncTransport::class, $transport);
            $exit = Illuminate\Support\Facades\Artisan::call('queue:work', [
                'connection' => 'redis', '--queue' => 'calendar-sync', '--once' => true, '--timeout' => 240,
            ]);
            echo json_encode(['exit' => $exit, 'requests' => count($transport->requests)], JSON_THROW_ON_ERROR)."\n";
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $code, $prefix, now()->toAtomString()],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, base_path(), array_merge(getenv(), ['APP_ENV' => 'testing']));
        $this->assertIsResource($process);
        stream_set_timeout($pipes[1], 10);
        try {
            $output = fgets($pipes[1]);
            $this->assertIsString($output, 'The competing Calendar worker did not report its result.');

            return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        } finally {
            fclose($pipes[1]);
            proc_terminate($process);
            proc_close($process);
        }
    }
}
