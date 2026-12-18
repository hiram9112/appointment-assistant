<?php

namespace Tests\Feature;

use App\Application\Appointment\CalendarSyncOperation as Operation;
use App\Application\Appointment\CalendarSyncOutcome as Outcome;
use App\Application\Appointment\CalendarSyncRequest;
use App\Application\Appointment\CalendarSyncTransport;
use App\Application\Appointment\N8nCalendarSyncTransport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

class N8nCalendarSyncTransportTest extends TestCase
{
    private const Webhook = 'https://n8n.example.test/webhook/appointment-assistant/google-calendar/sync';

    private const OperationId = '00000000-0000-4000-8000-000000000001';

    private const CalendarId = 'synthetic@group.calendar.google.com';

    private const EventId = '1c4123dd491d45a38e9caad52424b717';

    private const Etag = '"before"';

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        config([
            'calendar_sync.enabled' => true,
            'calendar_sync.outbound_url' => self::Webhook,
            'calendar_sync.outbound_token' => 'calendar-machine-token',
        ]);
        Http::preventStrayRequests();
    }

    #[TestWith([Operation::GetEvent, 200])]
    #[TestWith([Operation::InsertEvent, 201])]
    #[TestWith([Operation::UpdateEvent, 200])]
    #[TestWith([Operation::DeleteEvent, 204])]
    #[TestWith([Operation::ProbeCalendar, 200])]
    public function test_bound_transport_sends_one_authenticated_request_and_requires_operation_specific_evidence(Operation $operation, int $status): void
    {
        $request = $this->request($operation);
        $evidence = match ($operation) {
            Operation::DeleteEvent => ['removed_event_id' => self::EventId],
            Operation::ProbeCalendar => ['calendar_accessible' => true],
            default => ['event' => $this->observedEvent()],
        };
        Http::fake([self::Webhook => Http::response($this->reply($operation, $status, 'succeeded') + $evidence)]);
        $options = null;
        Http::globalMiddleware(function (callable $send) use (&$options): callable {
            return function (RequestInterface $sent, array $requestOptions) use ($send, &$options): mixed {
                $options = $requestOptions;

                return $send($sent, $requestOptions);
            };
        });

        $transport = app(CalendarSyncTransport::class);
        $this->assertInstanceOf(N8nCalendarSyncTransport::class, $transport);
        $this->assertTrue($transport->isConfigured());

        $result = $transport->execute($request);

        $this->assertSame(Outcome::Succeeded, $result->outcome);
        $this->assertSame($evidence['event'] ?? null, $result->event);
        $this->assertNull($result->retryAfterSeconds);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $sent) => $sent->url() === self::Webhook
            && $sent->method() === 'POST'
            && $sent->hasHeader('Accept', 'application/json')
            && $sent->hasHeader('Authorization', 'Bearer calendar-machine-token')
            && $sent->data() === [
                'operation_id' => self::OperationId,
                'operation' => $operation->value,
                'sync_id' => '11',
                'audit_id' => '19',
                'calendar_id' => self::CalendarId,
                'event_id' => $request->eventId,
                'expected_etag' => $request->expectedEtag,
                'deadline_at' => $request->deadlineAt,
                'event' => $request->event,
            ]);
        $this->assertEquals(10, $options['connect_timeout']);
        $this->assertEquals(30, $options['timeout']);
        $this->assertFalse($options['allow_redirects']);
    }

    #[TestWith([Operation::GetEvent, 404, 'missing', 'resource_missing', Outcome::Missing])]
    #[TestWith([Operation::DeleteEvent, 410, 'conflict', 'resource_missing', Outcome::Conflict])]
    #[TestWith([Operation::DeleteEvent, 412, 'conflict', 'etag_conflict', Outcome::Conflict])]
    #[TestWith([Operation::InsertEvent, 409, 'conflict', 'identity_conflict', Outcome::Conflict])]
    #[TestWith([Operation::InsertEvent, 403, 'retryable', 'rate_limited', Outcome::Retryable, 120])]
    #[TestWith([Operation::UpdateEvent, 429, 'retryable', 'rate_limited', Outcome::Retryable, 60])]
    #[TestWith([Operation::InsertEvent, 401, 'retryable', 'authentication_refreshed', Outcome::Retryable])]
    #[TestWith([Operation::GetEvent, null, 'rejected', 'authentication_failed', Outcome::Rejected])]
    #[TestWith([Operation::UpdateEvent, 403, 'rejected', 'permission_denied', Outcome::Rejected])]
    #[TestWith([Operation::ProbeCalendar, 200, 'rejected', 'calendar_not_writable', Outcome::Rejected])]
    #[TestWith([Operation::InsertEvent, 503, 'uncertain', 'provider_unverified', Outcome::Uncertain, 5])]
    #[TestWith([Operation::DeleteEvent, null, 'uncertain', 'provider_unverified', Outcome::Uncertain])]
    #[TestWith([Operation::UpdateEvent, null, 'rejected', 'invalid_request', Outcome::Rejected, null, 400])]
    #[TestWith([Operation::InsertEvent, null, 'rejected', 'deadline_elapsed', Outcome::Retryable, null, 408])]
    public function test_validates_normalized_failures_and_preserves_provider_retry_delay(
        Operation $operation,
        ?int $status,
        string $outcome,
        string $reason,
        Outcome $expected,
        ?int $delay = null,
        int $webhookStatus = 200,
    ): void {
        Http::fake([self::Webhook => Http::response($this->reply($operation, $status, $outcome, $reason) + [
            'retry_after_seconds' => $delay,
        ], $webhookStatus)]);

        $result = app(CalendarSyncTransport::class)->execute($this->request($operation));

        $this->assertSame($expected, $result->outcome);
        $this->assertNull($result->event);
        $this->assertSame($delay, $result->retryAfterSeconds);
        Http::assertSentCount(1);
    }

    public function test_treats_contradictory_or_missing_evidence_and_unexpected_http_responses_as_uncertain(): void
    {
        $update = $this->reply(Operation::UpdateEvent, 200, 'succeeded') + ['event' => $this->observedEvent()];
        $delete = $this->reply(Operation::DeleteEvent, 204, 'succeeded') + ['removed_event_id' => self::EventId];
        $probe = $this->reply(Operation::ProbeCalendar, 200, 'succeeded');
        $rateLimit = $this->reply(Operation::UpdateEvent, 403, 'retryable', 'rate_limited');
        $cases = [
            [Operation::UpdateEvent, '<html>gateway</html>', 200],
            [Operation::UpdateEvent, $update, 302],
            [Operation::UpdateEvent, $update, 401],
            [Operation::UpdateEvent, $update, 503],
            [Operation::UpdateEvent, $update, 408],
            [Operation::UpdateEvent, $this->reply(Operation::UpdateEvent, 408, 'rejected', 'deadline_elapsed'), 408],
            [Operation::UpdateEvent, $this->reply(Operation::UpdateEvent, 408, 'uncertain', 'provider_unverified'), 408],
            [Operation::UpdateEvent, $this->reply(Operation::UpdateEvent, null, 'rejected', 'deadline_elapsed'), 200],
            [Operation::UpdateEvent, array_replace($update, ['operation_id' => 'different']), 200],
            [Operation::UpdateEvent, array_replace($update, ['operation' => 'get_event']), 200],
            [Operation::UpdateEvent, array_replace($update, ['provider_status' => '200']), 200],
            [Operation::UpdateEvent, array_replace($update, ['event' => array_replace($this->observedEvent(), ['id' => 'other'])]), 200],
            [Operation::UpdateEvent, array_replace($update, ['event' => array_replace($this->observedEvent(), ['etag' => '*'])]), 200],
            [Operation::UpdateEvent, array_replace($update, ['event' => array_replace($this->observedEvent(), ['etag' => self::Etag])]), 200],
            [Operation::DeleteEvent, array_replace($delete, ['provider_status' => 404]), 200],
            [Operation::DeleteEvent, array_replace($delete, ['provider_status' => 410]), 200],
            [Operation::DeleteEvent, array_replace($delete, ['removed_event_id' => 'other']), 200],
            [Operation::ProbeCalendar, $probe, 200],
            [Operation::ProbeCalendar, $probe + ['calendar_accessible' => 'true'], 200],
            [Operation::UpdateEvent, $rateLimit + ['retry_after_seconds' => '60'], 200],
            [Operation::UpdateEvent, $rateLimit + ['event' => $this->observedEvent()], 200],
            [Operation::UpdateEvent, array_replace($rateLimit, ['provider_status' => 503]), 200],
        ];
        $sequence = Http::fakeSequence(self::Webhook);
        foreach ($cases as [, $response, $status]) {
            $sequence->push($response, $status, ['Location' => self::Webhook]);
        }

        $transport = app(CalendarSyncTransport::class);
        foreach ($cases as $index => [$operation]) {
            $this->assertSame(Outcome::Uncertain, $transport->execute($this->request($operation))->outcome, "Case $index");
        }
        Http::assertSentCount(count($cases));
    }

    public function test_get_preserves_exact_tombstones_and_mutations_still_require_a_live_event(): void
    {
        $minimal = ['id' => self::EventId, 'status' => 'cancelled'];
        $withProperties = $minimal + [
            'kind' => 'calendar#event',
            'extendedProperties' => ['private' => ['owner' => 'appointment-assistant']],
        ];
        $owned = $withProperties + ['organizer' => ['self' => true]];
        $tombstones = [$owned, $minimal, $withProperties, $withProperties + ['organizer' => ['self' => false]]];
        $sequence = Http::fakeSequence(self::Webhook);
        foreach ($tombstones as $event) {
            $sequence->push($this->reply(Operation::GetEvent, 200, 'succeeded') + ['event' => $event]);
        }
        $sequence
            ->push($this->reply(Operation::GetEvent, 200, 'succeeded') + ['event' => array_replace($minimal, ['id' => 'other'])])
            ->push($this->reply(Operation::GetEvent, 200, 'missing', 'event_cancelled'))
            ->push($this->reply(Operation::InsertEvent, 201, 'succeeded') + ['event' => $owned + ['etag' => '"after"']])
            ->push($this->reply(Operation::UpdateEvent, 200, 'succeeded') + ['event' => $owned + ['etag' => '"after"']]);

        $transport = app(CalendarSyncTransport::class);
        foreach ($tombstones as $event) {
            $result = $transport->execute($this->request(Operation::GetEvent));
            $this->assertSame(Outcome::Succeeded, $result->outcome);
            $this->assertSame($event, $result->event);
        }
        foreach ([Operation::GetEvent, Operation::GetEvent, Operation::InsertEvent, Operation::UpdateEvent] as $operation) {
            $this->assertSame(Outcome::Uncertain, $transport->execute($this->request($operation))->outcome);
        }
        Http::assertSentCount(8);
    }

    public function test_connection_failure_is_uncertain_without_retry_and_short_deadlines_cap_timeouts(): void
    {
        $attempts = 0;
        Http::globalMiddleware(function (callable $send) use (&$attempts): callable {
            return function (RequestInterface $request, array $options) use ($send, &$attempts): mixed {
                $attempts++;
                $this->assertEquals(3, $options['connect_timeout']);
                $this->assertEquals(3, $options['timeout']);

                return $send($request, $options);
            };
        });
        Http::fake([self::Webhook => Http::failedConnection()]);

        $transport = app(CalendarSyncTransport::class);
        $this->assertSame(Outcome::Uncertain, $transport->execute($this->request(Operation::DeleteEvent, 3))->outcome);
        $this->assertSame(Outcome::Retryable, $transport->execute($this->request(Operation::DeleteEvent, 0))->outcome);
        $this->assertSame(1, $attempts);
    }

    #[TestWith(['calendar_sync.enabled', false])]
    #[TestWith(['calendar_sync.outbound_url', 'http://n8n.example.test/calendar'])]
    #[TestWith(['calendar_sync.outbound_url', 'https://user@n8n.example.test/calendar'])]
    #[TestWith(['calendar_sync.outbound_url', 'https://n8n.example.test/calendar#fragment'])]
    #[TestWith(['calendar_sync.outbound_token', ''])]
    #[TestWith(['calendar_sync.outbound_token', "invalid\nheader"])]
    public function test_disabled_or_invalid_configuration_never_sends(string $key, mixed $value): void
    {
        config([$key => $value]);
        Http::fake();

        $transport = app(CalendarSyncTransport::class);
        $this->assertSame($key === 'calendar_sync.enabled', $transport->isConfigured());
        $this->assertSame(Outcome::Rejected, $transport->execute($this->request(Operation::InsertEvent))->outcome);
        Http::assertNothingSent();
    }

    private function request(Operation $operation, int $seconds = 30): CalendarSyncRequest
    {
        return new CalendarSyncRequest(
            self::OperationId,
            $operation,
            11,
            19,
            self::CalendarId,
            $operation === Operation::ProbeCalendar ? null : self::EventId,
            in_array($operation, [Operation::UpdateEvent, Operation::DeleteEvent], true) ? self::Etag : null,
            now()->timestamp + $seconds,
            in_array($operation, [Operation::InsertEvent, Operation::UpdateEvent], true) ? ['summary' => 'Consultation — Synthetic Customer'] : null,
        );
    }

    /** @return array{kind: string, id: string, etag: string} */
    private function observedEvent(): array
    {
        return ['kind' => 'calendar#event', 'id' => self::EventId, 'etag' => '"after"'];
    }

    /** @return array{operation_id: string, operation: string, provider_status: int|null, outcome: string, reason: string|null} */
    private function reply(Operation $operation, ?int $status, string $outcome, ?string $reason = null): array
    {
        return [
            'operation_id' => self::OperationId,
            'operation' => $operation->value,
            'provider_status' => $status,
            'outcome' => $outcome,
            'reason' => $reason,
        ];
    }
}
