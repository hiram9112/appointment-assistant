<?php

namespace Tests\Feature;

use App\Application\Conversation\AiTurnState;
use App\Application\Conversation\ConversationAgent;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Application\WhatsApp\WhatsAppTransport;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiTurn;
use App\Models\Appointment;
use App\Models\AppointmentProposal;
use App\Models\Business;
use App\Models\ChannelIdentity;
use App\Models\Professional;
use App\Models\Service;
use App\Models\WhatsAppMessageDelivery;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Responses\Data\ToolCall;
use Tests\Fixtures\CustomerReminder;
use Tests\Fixtures\FakeWhatsAppTransport;
use Tests\TestCase;

class WhatsAppRuntimeTest extends TestCase
{
    use DatabaseMigrations;

    private const Webhook = 'https://n8n.example.test/whatsapp/send';

    public function test_sub_minute_recovery_uses_the_delivery_worker_and_preserves_a_confirmed_operation_after_transport_loss(): void
    {
        $this->travelTo('2030-01-01 12:00:00 UTC');
        $business = Business::factory()->create();
        $identity = ChannelIdentity::factory()->create(['external_id' => 'US.SENDER']);
        $appointment = Appointment::factory()->for($identity->customer)
            ->for(Service::factory()->for($business))->for(Professional::factory()->for($business))->create([
                'status' => 'confirmed', 'starts_at' => '2030-02-01 10:00 UTC', 'ends_at' => '2030-02-01 11:00 UTC',
            ]);
        config([
            'cache.default' => 'array',
            'database.redis.options.prefix' => 'whatsapp-runtime-test-'.Str::uuid().':',
            'queue.default' => 'redis',
            'queue.connections.redis.queue' => 'default',
            'whatsapp.inbound_token' => 'test-inbound-token',
            'whatsapp.outbound_url' => self::Webhook,
            'whatsapp.outbound_token' => 'test-outbound-token',
            'whatsapp.business_phone_number_map' => ['100' => $business->id],
            'whatsapp.delivery.max_attempts' => 3,
            'whatsapp.delivery.retry_delays_seconds' => [30, 120],
            'whatsapp.delivery.uncertainty_seconds' => 180,
        ]);
        /** @var RedisQueue $redis */
        $redis = Queue::connection('redis');
        ConversationAgent::fake([
            new ToolCall('prepare', 'PrepareCancelAppointmentTool', ['appointment_id' => $appointment->id]),
            '¿Confirmas la cancelación?',
            new ToolCall('confirm', 'ConfirmAppointmentProposalTool', ['decision' => 'confirm']),
            'Tu cita ha sido cancelada.',
        ])->preventStrayPrompts();
        Http::preventStrayRequests();
        Http::fake([self::Webhook => Http::sequence()
            ->push(['status' => 'accepted', 'provider_message_id' => 'wamid.request'])
            ->push(['status' => 'rejected', 'provider_error_code' => '130429'])
            ->pushFailedConnection()]);

        try {
            $this->postInbound('cancel', 'Cancela mi cita.')->assertAccepted();
            $this->workQueue('default');
            $request = WhatsAppMessageDelivery::sole();
            $this->assertSame(WhatsAppDeliveryState::Pending, $request->state);
            $this->assertSame(1, $redis->pendingSize('whatsapp-delivery'));
            Http::assertNothingSent();

            $this->workQueue('whatsapp-delivery');
            $this->assertSame(WhatsAppDeliveryState::Accepted, $request->refresh()->state);
            $this->assertSame('confirmed', $appointment->refresh()->status);
            $this->withToken('test-inbound-token')->postJson('/api/integrations/whatsapp/status', [
                'phone_number_id' => '100',
                'attempt_id' => $request->attempt_id,
                'provider_message_id' => 'wamid.request',
                'status' => 'delivered',
            ])->assertNoContent();
            $this->assertSame(WhatsAppDeliveryState::Delivered, $request->refresh()->state);

            $this->postInbound('confirm', 'Sí, cancélala.')->assertAccepted();
            $this->workQueue('default');
            $proposal = AppointmentProposal::sole();
            $storedResult = $proposal->result;
            $this->assertSame('cancelled', $storedResult['outcome']);
            $resultDelivery = WhatsAppMessageDelivery::query()->where('ai_turn_id', $proposal->confirming_turn_id)->sole();

            $this->workQueue('whatsapp-delivery');
            $this->assertSame(WhatsAppDeliveryState::Failed, $resultDelivery->refresh()->state);
            $this->assertSame('12:00:30', $resultDelivery->next_attempt_at->format('H:i:s'));
            $firstResultAttempt = $resultDelivery->attempt_id;
            $this->postInbound('follow-up', '¿Qué horarios tienen?')->assertAccepted();
            $this->workQueue('default');
            $followUp = AiTurn::query()->whereRelation('inboundMessage', 'content', '¿Qué horarios tienen?')->sole();
            $this->assertSame(0, $followUp->attempt_count);

            $this->runSchedulerForOneMinute();
            $this->assertSame(1, $redis->pendingSize('whatsapp-delivery'));
            $this->assertSame(0, $redis->pendingSize('default'));
            $this->workQueue('whatsapp-delivery');
            $this->assertSame(WhatsAppDeliveryState::Uncertain, $resultDelivery->refresh()->state);
            $this->assertNotSame($firstResultAttempt, $resultDelivery->attempt_id);

            $this->travelTo($resultDelivery->uncertain_until);
            $this->runScheduleTick();
            $this->assertSame('uncertainty_expired', $resultDelivery->refresh()->terminal_reason);
            $this->assertNotNull($resultDelivery->terminal_handled_at);
            $this->assertNotNull($followUp->inboundMessage->conversation->interrupted_at);
            $this->assertSame(AiTurnState::ClosedWithoutResponse, $followUp->refresh()->state);

            $this->postInbound('confirm', 'Sí, cancélala.')->assertOk()->assertExactJson(['status' => 'duplicate']);
            Queue::push(new SendWhatsAppMessage($resultDelivery->id));
            $this->workQueue('default');
            $this->workQueue('whatsapp-delivery');

            $this->assertSame(2, $resultDelivery->refresh()->attempt_count);
            $this->assertSame(WhatsAppDeliveryState::Uncertain, $resultDelivery->state);
            $this->assertSame('cancelled', $appointment->refresh()->status);
            $this->assertSame($storedResult, $proposal->refresh()->result);
            $this->assertDatabaseCount('appointment_audits', 1);
            $this->assertDatabaseCount('ai_turns', 3);
            $this->assertSame(2, WhatsAppMessageDelivery::query()->reactive()->count());
            $this->assertDatabaseHas('whatsapp_message_deliveries', [
                'source' => 'professional', 'appointment_audit_id' => $appointment->audits()->sole()->id,
                'terminal_reason' => 'missing_recipient', 'attempt_count' => 0,
            ]);
            $this->assertDatabaseCount('failed_jobs', 0);
            ConversationAgent::assertPromptedTimes(2);
            Http::assertSentCount(3);
            Http::assertSent(fn (Request $request): bool => $request['attempt_id'] === $resultDelivery->attempt_id
                && $request['recipient_id'] === 'US.SENDER'
                && $request['recipient_phone'] === '12025550100');
        } finally {
            $redis->clear('default');
            $redis->clear('whatsapp-delivery');
        }
    }

    public function test_scheduler_discovers_due_reminder_and_the_existing_redis_worker_sends_it_once(): void
    {
        $this->travelTo('2030-01-01 12:00:00 UTC');
        $reminder = CustomerReminder::schedule(Business::factory()->create(), startsInMinutes: 11);
        config([
            'cache.default' => 'array',
            'database.redis.options.prefix' => 'whatsapp-runtime-test-'.Str::uuid().':',
            'queue.default' => 'redis',
            'queue.connections.redis.queue' => 'default',
            'whatsapp.customer_reminders.enabled' => true,
        ]);
        $transport = new FakeWhatsAppTransport;
        $this->app->instance(WhatsAppTransport::class, $transport);
        /** @var RedisQueue $redis */
        $redis = Queue::connection('redis');

        try {
            $this->runScheduleTick();
            $this->assertSame(0, $redis->pendingSize('whatsapp-delivery'));

            $this->travelTo($reminder->scheduled_at);
            $this->runScheduleTick();
            $this->assertSame(1, $redis->pendingSize('whatsapp-delivery'));
            $redis->clear('whatsapp-delivery');

            $this->travel(30)->seconds();
            $this->runScheduleTick();
            $this->assertSame(1, $redis->pendingSize('whatsapp-delivery'));
            Queue::push(new SendWhatsAppMessage($reminder->id));
            $this->workQueue('whatsapp-delivery');

            $this->assertCount(1, $transport->sent);
            $this->assertSame(1, $reminder->refresh()->attempt_count);
            $this->assertSame(WhatsAppDeliveryState::Accepted, $reminder->state);
            $this->assertDatabaseCount('failed_jobs', 0);
        } finally {
            $redis->clear('default');
            $redis->clear('whatsapp-delivery');
        }
    }

    private function postInbound(string $id, string $text): TestResponse
    {
        return $this->withToken('test-inbound-token')->postJson('/api/integrations/whatsapp/inbound', [
            'phone_number_id' => '100', 'sender_id' => 'US.SENDER', 'sender_phone' => '12025550100',
            'message_id' => $id, 'message_type' => 'text', 'content' => $text,
        ]);
    }

    private function workQueue(string $queue): void
    {
        $this->artisan('queue:work', ['connection' => 'redis', '--queue' => $queue, '--stop-when-empty' => true, '--sleep' => 0])
            ->assertSuccessful();
    }

    private function runSchedulerForOneMinute(): void
    {
        $ticks = [];
        Event::listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event) use (&$ticks): void {
            $ticks[$event->task->description][] = now()->format('H:i:s');
        });

        Sleep::fake(syncWithCarbon: true);
        try {
            $this->artisan('schedule:run')->assertSuccessful();
        } finally {
            Sleep::fake(false);
        }

        $this->assertSame(['12:00:00', '12:00:30'], $ticks['whatsapp:delivery:reconcile'] ?? []);
        $this->assertSame(['12:00:00'], $ticks['conversation:reconcile'] ?? []);
    }
}
