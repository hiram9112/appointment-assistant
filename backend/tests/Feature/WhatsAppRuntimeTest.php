<?php

namespace Tests\Feature;

use App\Application\Appointment\CreateAppointment;
use App\Application\Appointment\RescheduleAppointment;
use App\Application\Conversation\AiTurnState;
use App\Application\Conversation\ConversationAgent;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Application\WhatsApp\WhatsAppTransport;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiTurn;
use App\Models\Appointment;
use App\Models\AppointmentProposal;
use App\Models\Business;
use App\Models\BusinessOperatingHour;
use App\Models\ChannelIdentity;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\ProfessionalAvailabilityInterval;
use App\Models\Service;
use App\Models\WhatsAppMessageDelivery;
use DateTimeImmutable;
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

    public function test_rescheduling_blocks_a_queued_reminder_and_the_runtime_recovers_and_delivers_its_replacement_once(): void
    {
        $this->travelTo('2030-01-01 12:00:00 UTC');
        $business = Business::factory()->create([
            'customer_reminders_enabled' => true, 'customer_reminder_minutes' => 14,
        ]);
        $customer = Customer::factory()->has(ChannelIdentity::factory(), 'channelIdentities')->create([
            'phone' => '+34612345678',
        ]);
        $service = Service::factory()->for($business)->create();
        $professional = Professional::factory()->for($business)->create();
        $professional->services()->attach($service);
        BusinessOperatingHour::factory()->for($business)->create([
            'weekday' => 'tuesday', 'opens_at' => '08:00', 'closes_at' => '20:00',
        ]);
        ProfessionalAvailabilityInterval::factory()->for($professional)->create([
            'weekday' => 'tuesday', 'starts_at' => '08:00', 'ends_at' => '20:00',
        ]);
        config([
            'cache.default' => 'array',
            'database.redis.options.prefix' => 'whatsapp-runtime-test-'.Str::uuid().':',
            'queue.default' => 'redis',
            'queue.connections.redis.queue' => 'default',
            'whatsapp.inbound_token' => 'test-inbound-token',
            'whatsapp.business_phone_number_map' => ['100' => $business->id],
            'whatsapp.professional_notifications.enabled' => false,
            'whatsapp.professional_notifications.senders' => [],
            'whatsapp.customer_reminders.enabled' => true,
        ]);
        Http::preventStrayRequests();
        $transport = new FakeWhatsAppTransport;
        $this->app->instance(WhatsAppTransport::class, $transport);
        /** @var RedisQueue $redis */
        $redis = Queue::connection('redis');

        try {
            $appointment = app(CreateAppointment::class)->handle(
                $business, $customer->id, $service->id, $professional->id,
                new DateTimeImmutable('2030-01-01 12:15:00 UTC'), 'system', 'scheduler', 'internal',
            );
            $this->assertInstanceOf(Appointment::class, $appointment);
            $reminders = WhatsAppMessageDelivery::query()
                ->where('source', WhatsAppMessageDelivery::CustomerReminderSource)
                ->whereRelation('appointmentAudit', 'appointment_id', $appointment->id);
            $original = (clone $reminders)->sole();
            $this->assertSame('2030-01-01 12:01:00', $original->scheduled_at->utc()->toDateTimeString());

            $this->runScheduleTick();
            $this->assertSame(0, $redis->pendingSize('whatsapp-delivery'));

            $this->travelTo($original->scheduled_at);
            $this->runScheduleTick();
            $this->assertSame(1, $redis->pendingSize('whatsapp-delivery'));

            $rescheduled = app(RescheduleAppointment::class)->handle(
                $business, $customer->id, $appointment->id,
                new DateTimeImmutable('2030-01-01 12:45:00 UTC'), null, 'system', 'scheduler', 'internal',
            );
            $this->assertInstanceOf(Appointment::class, $rescheduled);
            $this->assertSame('appointment_rescheduled', $original->refresh()->terminal_reason);
            $replacement = $reminders->where('appointment_audit_id', $rescheduled->audits()->where('action', 'rescheduled')->sole()->id)->sole();
            $this->assertSame('2030-01-01 12:31:00', $replacement->scheduled_at->utc()->toDateTimeString());

            $this->workQueue('whatsapp-delivery');
            $this->assertSame([], $transport->sent);
            $this->assertSame(0, $original->refresh()->attempt_count);

            $this->travelTo($replacement->scheduled_at);
            $this->runScheduleTick();
            $this->assertSame(1, $redis->pendingSize('whatsapp-delivery'));
            $redis->clear('whatsapp-delivery');

            $this->travel(30)->seconds();
            $this->runScheduleTick();
            $this->assertSame(1, $redis->pendingSize('whatsapp-delivery'));
            Queue::push(new SendWhatsAppMessage($replacement->id));
            $this->workQueue('whatsapp-delivery');

            $this->assertCount(1, $transport->sent);
            $this->assertSame($replacement->id, $transport->sent[0]->id);
            $this->assertSame(1, $replacement->refresh()->attempt_count);
            $this->assertSame(WhatsAppDeliveryState::Accepted, $replacement->state);
            $this->assertNull($replacement->delivered_at);

            $this->withToken('test-inbound-token')->postJson('/api/integrations/whatsapp/status', [
                'phone_number_id' => '100',
                'attempt_id' => $transport->sent[0]->attempt_id,
                'provider_message_id' => 'wamid.fake.'.$replacement->id,
                'status' => 'delivered',
            ])->assertNoContent();
            $this->assertSame(WhatsAppDeliveryState::Delivered, $replacement->refresh()->state);
            $this->assertNotNull($replacement->delivered_at);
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
