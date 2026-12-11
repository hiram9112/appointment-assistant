<?php

namespace Tests\Feature;

use App\Application\Appointment\AppendAppointmentAudit;
use App\Application\Appointment\RecordProfessionalNotifications;
use App\Application\Conversation\AiTurnClaim;
use App\Application\Conversation\AiTurnCoordinator;
use App\Application\Conversation\AiTurnFailure;
use App\Application\Conversation\AiTurnFailureReason;
use App\Application\Conversation\AiTurnOutcome;
use App\Application\Conversation\AiTurnState;
use App\Application\Conversation\AppointmentProposalOperation;
use App\Application\Conversation\AppointmentProposalPayload;
use App\Application\Conversation\AppointmentProposalPresentation;
use App\Application\Conversation\AppointmentProposals;
use App\Application\Conversation\AppointmentProposalState;
use App\Application\Conversation\ConfirmAppointmentProposal;
use App\Application\Conversation\ConversationAgent;
use App\Application\Conversation\PrepareAppointmentProposal;
use App\Application\WhatsApp\ReconcileWhatsAppDeliveries;
use App\Application\WhatsApp\SendWhatsAppDelivery;
use App\Application\WhatsApp\WhatsAppChannelSuspension;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Application\WhatsApp\WhatsAppTransport;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiTurn;
use App\Models\Appointment;
use App\Models\AppointmentProposal;
use App\Models\Business;
use App\Models\ChannelIdentity;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\Service;
use App\Models\WhatsAppInboundEvent;
use App\Models\WhatsAppMessageDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\CustomerReminder;
use Tests\Fixtures\FakeWhatsAppTransport;
use Tests\Fixtures\WhatsAppText;
use Tests\TestCase;

class AiTurnConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private Business $business;

    /** @var array<int, array{process: resource, pipes: array<int, resource>, pid: int}> */
    private array $workers = [];

    private int $nextWorker = 0;

    private ?string $redisQueue = null;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2030-01-01 12:00:00 UTC');
        $this->business = Business::factory()->create();
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            proc_terminate($worker['process']);
            foreach ($worker['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($worker['process']);
        }
        if ($this->redisQueue !== null) {
            /** @var RedisQueue $redis */
            $redis = Queue::connection('redis');
            $redis->clear($this->redisQueue);
        }
        parent::tearDown();
    }

    #[DataProvider('deliveries')]
    public function test_concurrent_registration_and_processing_preserve_idempotency_and_fifo(bool $duplicate, string $processing): void
    {
        $first = $this->start('inbound', ['message' => '1'], 'insert');
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start('inbound', ['message' => $duplicate ? '1' : '2']);
        $this->assertBlocked($first, $second);
        $this->release($first);
        $firstResult = $this->finish($first);
        $secondResult = $this->finish($second);
        $this->assertSame($duplicate, $firstResult['id'] === $secondResult['id']);
        $this->assertDatabaseCount('ai_turns', $duplicate ? 1 : 2);

        $worker = $this->start($processing, [], 'generate');
        $this->assertSame("generating\n", $this->line($worker));
        $otherDelivery = $this->start('inbound', ['message' => '3']);
        $this->assertSame('turn', $this->finish($otherDelivery)['kind']);
        $competing = $this->start($processing);
        $this->assertSame(['kind' => 'outcome', 'name' => 'Busy'], $this->finish($competing));
        $this->release($worker);
        $this->assertSame('message', $this->finish($worker)['kind']);
        $this->assertSame(AiTurnState::Completed, AiTurn::findOrFail($firstResult['id'])->state);

        $next = app(AiTurnCoordinator::class)->claimNext($this->business, 'web', 'sender');
        $expected = $duplicate ? AiTurn::query()->orderByDesc('inbound_message_id')->firstOrFail()->id : $secondResult['id'];
        $this->assertSame($expected, $next->turnId);
        $this->assertSame(1, ConversationMessage::query()->where('role', 'assistant')->count());
    }

    public static function deliveries(): array
    {
        return [
            'duplicate through coordinator' => [true, 'process'],
            'distinct through coordinator' => [false, 'process'],
            'duplicate through SDK agent' => [true, 'sdk_process'],
            'distinct through SDK agent' => [false, 'sdk_process'],
        ];
    }

    #[TestWith(['text', 'text', 'Duplicate'])]
    #[TestWith(['image', 'image', 'Duplicate'])]
    #[TestWith(['text', 'image', 'ConflictingMessage'])]
    #[TestWith(['image', 'text', 'ConflictingMessage'])]
    public function test_concurrent_whatsapp_reuse_has_one_acceptance(string $firstType, string $secondType, string $expected): void
    {
        $first = $this->start('whatsapp_inbound', ['message' => 'wamid.same', 'type' => $firstType], 'whatsapp_event');
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start('whatsapp_inbound', ['message' => 'wamid.same', 'type' => $secondType]);
        $this->assertBlocked($first, $second);

        $this->release($first);

        $this->assertSame(['kind' => 'outcome', 'name' => 'Accepted'], $this->finish($first));
        $this->assertSame(['kind' => 'outcome', 'name' => $expected], $this->finish($second));
        $this->assertSame($firstType, WhatsAppInboundEvent::sole()->message_type);
        $this->assertDatabaseCount('ai_turns', $firstType === 'text' ? 1 : 0);
        $this->assertDatabaseCount('whatsapp_message_deliveries', $firstType === 'text' ? 0 : 1);
    }

    #[TestWith([WhatsAppMessageDelivery::ReactiveSource])]
    #[TestWith([WhatsAppMessageDelivery::ProfessionalSource])]
    #[TestWith([WhatsAppMessageDelivery::CustomerReminderSource])]
    public function test_concurrent_whatsapp_jobs_authorize_only_one_send(string $source): void
    {
        $delivery = match ($source) {
            WhatsAppMessageDelivery::ProfessionalSource => $this->professionalDelivery(),
            WhatsAppMessageDelivery::CustomerReminderSource => CustomerReminder::schedule($this->business),
            default => $this->reactiveDeliveryForConcurrentSend(),
        };
        $data = ['delivery' => $delivery->id, 'reminder' => $source === WhatsAppMessageDelivery::CustomerReminderSource];
        $first = $this->start('whatsapp_send', $data, 'delivery_claim');
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start('whatsapp_send', $data);
        $this->assertBlocked($first, $second);
        $this->assertSame('pending', $delivery->refresh()->state->value);
        $this->assertSame(0, $delivery->attempt_count);

        $this->release($first);
        $this->assertSame("sending\n", $this->line($first));
        $this->assertSame(['requests' => 0], $this->finish($second));
        $this->assertSame('sending', $delivery->refresh()->state->value);
        $this->assertSame(1, $delivery->attempt_count);
        $attemptId = $delivery->attempt_id;

        $this->release($first);
        $this->assertSame(['requests' => 1], $this->finish($first));
        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $delivery->id, 'state' => 'accepted', 'attempt_id' => $attemptId, 'attempt_count' => 1,
            'provider_message_id' => 'wamid.concurrent-result',
        ]);
    }

    public function test_professional_send_result_is_ignored_after_reconciliation_expires_its_claim(): void
    {
        $delivery = $this->professionalDelivery();
        $worker = $this->start('whatsapp_send', ['delivery' => $delivery->id], 'during_delivery_send');
        $this->assertSame("sending\n", $this->line($worker));
        $expires = $delivery->refresh()->claimed_until;

        $recovery = $this->start('whatsapp_reconcile', time: $expires->toAtomString());
        $this->assertSame(['queued' => 0], $this->finish($recovery));
        $this->release($worker);
        $this->assertSame(['requests' => 1], $this->finish($worker));
        $duplicate = $this->start('whatsapp_send', ['delivery' => $delivery->id], time: $expires->addSecond()->toAtomString());
        $this->assertSame(['requests' => 0], $this->finish($duplicate));

        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $delivery->id, 'state' => 'uncertain', 'attempt_count' => 1, 'attempt_id' => $delivery->attempt_id,
            'claimed_until' => null, 'provider_message_id' => null, 'accepted_at' => null,
        ]);
        $this->assertTrue($delivery->refresh()->uncertain_until->equalTo($expires->addSeconds(180)));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_conversational_cancellation_winning_the_appointment_lock_fences_reminder_claim_or_final_authorization(bool $afterClaim): void
    {
        [$claim, , $appointment] = $this->confirmation();
        $reminder = CustomerReminder::schedule($this->business, $appointment, leadMinutes: (int) now()->diffInMinutes($appointment->starts_at));
        $sendData = ['delivery' => $reminder->id, 'reminder' => true];
        $due = $reminder->scheduled_at->toAtomString();

        if ($afterClaim) {
            $send = $this->start('whatsapp_send', $sendData, 'after_delivery_claim', $due);
            $this->assertSame("claimed\n", $this->line($send));
        }

        $cancel = $this->start('confirm_proposal', $this->claimData($claim), 'execution');
        $this->assertSame("locked\n", $this->line($cancel));
        if ($afterClaim) {
            $this->release($send);
        } else {
            $send = $this->start('whatsapp_send', $sendData, time: $due);
        }
        $this->assertBlocked($cancel, $send);

        $this->release($cancel);

        $this->assertSame('completed', $this->finish($cancel)['status']);
        $this->assertSame(['requests' => 0], $this->finish($send));
        $this->assertSame('appointment_cancelled', $reminder->refresh()->terminal_reason);
        $this->assertSame($afterClaim ? 1 : 0, $reminder->attempt_count);
    }

    public function test_reminder_work_yields_to_an_exclusive_sender_lock_without_consuming_an_attempt(): void
    {
        $reminder = CustomerReminder::schedule($this->business);
        $this->finish($this->start('whatsapp_inbound', ['message' => 'wamid.suspending', 'type' => 'image']));
        $reactive = WhatsAppMessageDelivery::query()->reactive()->sole();
        $suspend = $this->start('whatsapp_send', ['delivery' => $reactive->id, 'error_code' => '131031'], 'terminal');
        $this->assertSame("locked\n", $this->line($suspend));
        $send = $this->start('whatsapp_send', ['delivery' => $reminder->id, 'reminder' => true]);

        $this->assertSame(['requests' => 0], $this->finish($send));
        $this->assertSame(0, $reminder->refresh()->attempt_count);
        $this->assertNull($reminder->terminal_at);

        $this->release($suspend);
        $this->assertSame(['requests' => 1], $this->finish($suspend));
        $this->assertDatabaseHas('whatsapp_channel_suspensions', ['phone_number_id' => '100', 'delivery_id' => $reactive->id]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_reminder_recovers_when_sender_lock_is_busy_after_claim_commit(bool $isRetry): void
    {
        config(['whatsapp.customer_reminders.enabled' => true]);
        $reminder = CustomerReminder::schedule($this->business);
        $job = new SendWhatsAppMessage($reminder->id);
        if ($isRetry) {
            $rejection = new FakeWhatsAppTransport(fn () => [
                'state' => WhatsAppDeliveryState::Failed, 'provider_error_code' => '130429',
            ]);
            $this->app->instance(WhatsAppTransport::class, $rejection);
            $job->handle(app(SendWhatsAppDelivery::class));
            $this->assertCount(1, $rejection->sent);
            $this->travelTo($reminder->refresh()->next_attempt_at);
        }
        $transport = new FakeWhatsAppTransport;
        $this->app->instance(WhatsAppTransport::class, $transport);
        Queue::fake([SendWhatsAppMessage::class]);

        $send = $this->start('whatsapp_send', ['delivery' => $reminder->id, 'reminder' => true], 'after_delivery_claim', now()->toAtomString());
        $this->assertSame("claimed\n", $this->line($send));
        $abandonedAttempt = $reminder->refresh()->attempt_id;
        $claimExpiry = $reminder->claimed_until;
        $this->assertNotNull($abandonedAttempt);
        $this->assertSame($isRetry ? 2 : 1, $reminder->attempt_count);

        DB::transaction(function () use ($reminder, $send): void {
            DB::select("select pg_advisory_xact_lock(hashtext('whatsapp_channel_suspension'), hashtext(?))", [$reminder->phone_number_id]);
            $this->release($send);
            $this->assertSame(['requests' => 0], $this->finish($send));
        });

        $this->travel(30)->seconds();
        $reconcile = app(ReconcileWhatsAppDeliveries::class);
        $reconcile();
        $recovered = Queue::pushed(SendWhatsAppMessage::class);
        $this->travelTo($claimExpiry);
        $reconcile();
        $this->travelTo($claimExpiry->addSeconds(180));
        $reconcile();

        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $reminder->id, 'state' => 'pending', 'attempt_count' => $isRetry ? 1 : 0,
            'attempt_id' => null, 'claimed_until' => null, 'uncertain_until' => null, 'terminal_at' => null,
        ]);
        $this->assertCount(1, $recovered);
        $this->assertSame($reminder->id, $recovered->sole()->deliveryId);
        $recovered->sole()->handle(app(SendWhatsAppDelivery::class));

        $this->assertCount(1, $transport->sent);
        $this->assertSame(WhatsAppDeliveryState::Accepted, $reminder->refresh()->state);
        $this->assertSame($isRetry ? 2 : 1, $reminder->attempt_count);
        $this->assertNotSame($abandonedAttempt, $reminder->attempt_id);
    }

    public function test_reminder_recovers_after_a_suspension_committed_between_claim_and_authorization_is_resumed(): void
    {
        config(['whatsapp.customer_reminders.enabled' => true]);
        $reminder = CustomerReminder::schedule($this->business);
        $send = $this->start('whatsapp_send', ['delivery' => $reminder->id, 'reminder' => true], 'after_delivery_claim');
        $this->assertSame("claimed\n", $this->line($send));
        $abandonedAttempt = $reminder->refresh()->attempt_id;
        $claimExpiry = $reminder->claimed_until;

        $this->finish($this->start('whatsapp_inbound', ['message' => 'wamid.suspending', 'type' => 'image']));
        $reactive = WhatsAppMessageDelivery::query()->reactive()->sole();
        $suspend = $this->start('whatsapp_send', ['delivery' => $reactive->id, 'error_code' => '131031']);
        $this->assertSame(['requests' => 1], $this->finish($suspend));
        $this->assertDatabaseHas('whatsapp_channel_suspensions', ['phone_number_id' => '100', 'delivery_id' => $reactive->id]);

        $this->release($send);
        $this->assertSame(['requests' => 0], $this->finish($send));
        $transport = new FakeWhatsAppTransport;
        $this->app->instance(WhatsAppTransport::class, $transport);
        Queue::fake([SendWhatsAppMessage::class]);
        $reconcile = app(ReconcileWhatsAppDeliveries::class);
        $this->travelTo($claimExpiry);
        $reconcile();
        $this->travelTo($claimExpiry->addSeconds(180));
        $reconcile();

        Queue::assertNothingPushed();
        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $reminder->id, 'state' => 'pending', 'attempt_count' => 0,
            'attempt_id' => null, 'claimed_until' => null, 'uncertain_until' => null, 'terminal_at' => null,
        ]);
        $this->assertTrue(app(WhatsAppChannelSuspension::class)->resume($reminder->phone_number_id));
        $reconcile();
        $recovered = Queue::pushed(SendWhatsAppMessage::class)->sole();
        $this->assertSame($reminder->id, $recovered->deliveryId);
        $recovered->handle(app(SendWhatsAppDelivery::class));

        $this->assertCount(1, $transport->sent);
        $this->assertSame(WhatsAppDeliveryState::Accepted, $reminder->refresh()->state);
        $this->assertSame(1, $reminder->attempt_count);
        $this->assertNotSame($abandonedAttempt, $reminder->attempt_id);
    }

    public function test_reminder_provider_evidence_does_not_wait_on_the_appointment_lock(): void
    {
        $reminder = CustomerReminder::schedule($this->business);
        $send = $this->start('whatsapp_send', ['delivery' => $reminder->id, 'reminder' => true], 'during_delivery_send');
        $this->assertSame("sending\n", $this->line($send));

        DB::transaction(function () use ($reminder): void {
            $reminder->appointmentAudit->appointment()->lockForUpdate()->firstOrFail();
            $status = $this->start('whatsapp_status', [
                'phone_number_id' => '100', 'attempt_id' => $reminder->refresh()->attempt_id,
                'provider_message_id' => 'wamid.concurrent-result', 'status' => 'delivered',
            ]);
            $this->assertSame(['rejection' => null], $this->finish($status));
        });
        $this->release($send);

        $this->assertSame(['requests' => 1], $this->finish($send));
        $this->assertSame('delivered', $reminder->refresh()->state->value);
    }

    #[TestWith(['after_delivery_claim', 'claimed', 0])]
    #[TestWith(['during_delivery_send', 'sending', 1])]
    public function test_whatsapp_interruption_fences_a_committed_claim_before_or_during_the_send(
        string $barrier, string $signal, int $requests,
    ): void {
        $turns = app(AiTurnCoordinator::class);
        $turn = WhatsAppText::accept($this->business, 'sender', 'wamid.first', 'Hola');
        $claim = $turns->claimNext($this->business, 'whatsapp', 'sender');
        $turns->complete($this->business, $claim, '¿En qué puedo ayudar?');
        $first = WhatsAppMessageDelivery::sole();
        $this->assertSame(['requests' => 1], $this->finish($this->start('whatsapp_send', ['delivery' => $first->id])));
        $first->refresh();

        $this->finish($this->start('whatsapp_inbound', ['message' => 'wamid.dependent', 'type' => 'image']));
        $dependent = WhatsAppMessageDelivery::query()->whereKeyNot($first->id)->sole();
        $worker = $this->start('whatsapp_send', ['delivery' => $dependent->id, 'provider_message_id' => 'wamid.dependent-result'], $barrier);
        $this->assertSame("$signal\n", $this->line($worker));
        $this->assertSame('sending', $dependent->refresh()->state->value);
        $attemptId = $dependent->attempt_id;
        $this->assertNotNull($attemptId);

        $interruption = $this->start('whatsapp_status', [
            'phone_number_id' => '100', 'attempt_id' => $first->attempt_id, 'provider_message_id' => $first->provider_message_id,
            'status' => 'failed', 'provider_error_code' => '131026',
        ]);
        $this->assertSame(['rejection' => null], $this->finish($interruption));
        $this->assertNotNull($turn->inboundMessage->conversation->interrupted_at);
        $this->assertNotNull($dependent->refresh()->terminal_handled_at);
        $this->assertNull($dependent->claimed_until);

        $this->release($worker);
        $this->assertSame(['requests' => $requests], $this->finish($worker));
        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $dependent->id, 'state' => 'uncertain', 'terminal_reason' => 'conversation_interrupted',
            'attempt_id' => $attemptId, 'attempt_count' => 1, 'provider_message_id' => null,
        ]);
    }

    public function test_a_committed_whatsapp_claim_does_not_send_after_the_channel_is_suspended(): void
    {
        $this->finish($this->start('whatsapp_inbound', ['message' => 'wamid.waiting', 'type' => 'image']));
        $waiting = WhatsAppMessageDelivery::sole();
        $worker = $this->start('whatsapp_send', ['delivery' => $waiting->id], 'after_delivery_claim');
        $this->assertSame("claimed\n", $this->line($worker));
        $attemptId = $waiting->refresh()->attempt_id;
        $this->assertNotNull($attemptId);

        $this->finish($this->start('whatsapp_inbound', ['message' => 'wamid.other', 'type' => 'image', 'sender' => 'other']));
        $other = WhatsAppMessageDelivery::query()->whereKeyNot($waiting->id)->sole();
        $suspension = $this->start('whatsapp_send', ['delivery' => $other->id, 'error_code' => '131031']);
        $this->assertSame(['requests' => 1], $this->finish($suspension));
        $this->assertDatabaseHas('whatsapp_channel_suspensions', ['phone_number_id' => '100', 'delivery_id' => $other->id]);

        $this->release($worker);
        $this->assertSame(['requests' => 0], $this->finish($worker));
        $this->assertDatabaseHas('whatsapp_message_deliveries', [
            'id' => $waiting->id, 'state' => 'sending', 'terminal_at' => null,
            'attempt_id' => $attemptId, 'attempt_count' => 1, 'provider_message_id' => null,
        ]);
    }

    #[TestWith(['after_delivery_claim', 'claimed'])]
    #[TestWith(['after_delivery_send', 'recording'])]
    #[TestWith(['after_delivery_claim', 'claimed', true])]
    #[TestWith(['after_delivery_send', 'recording', true])]
    public function test_reconciliation_of_an_interrupted_whatsapp_send_does_not_authorize_another_send(string $barrier, string $signal, bool $reminder = false): void
    {
        if ($reminder) {
            $delivery = CustomerReminder::schedule($this->business);
        } else {
            $this->finish($this->start('whatsapp_inbound', ['message' => 'wamid.interrupted-send', 'type' => 'image']));
            $delivery = WhatsAppMessageDelivery::sole();
        }
        $data = ['delivery' => $delivery->id, 'reminder' => $reminder];
        $worker = $this->start('whatsapp_send', $data, $barrier);
        $this->assertSame("$signal\n", $this->line($worker));
        $this->assertSame('sending', $delivery->refresh()->state->value);
        $attemptId = $delivery->attempt_id;
        $expires = $delivery->claimed_until;
        $this->killWorker($worker);

        $before = $this->start('whatsapp_reconcile', time: $expires->subSecond()->toAtomString());
        $this->assertSame(['queued' => 0], $this->finish($before));
        $this->assertSame('sending', $delivery->refresh()->state->value);

        $first = $this->start('whatsapp_reconcile', barrier: 'expire_delivery', time: $expires->toAtomString());
        $this->assertSame("expiring\n", $this->line($first));
        $second = $this->start('whatsapp_reconcile', time: $expires->addSecond()->toAtomString());
        $this->assertBlocked($first, $second);
        $this->release($first);

        $this->assertSame(['queued' => 0], $this->finish($first));
        $this->assertSame(['queued' => 0], $this->finish($second));
        $this->assertSame('uncertain', $delivery->refresh()->state->value);
        $this->assertTrue($delivery->uncertain_until->equalTo($expires->addSeconds(180)));
        $this->assertNull($delivery->claimed_until);
        $this->assertNull($delivery->provider_message_id);
        $this->assertSame($attemptId, $delivery->attempt_id);

        $retry = $this->start('whatsapp_send', $data, time: $expires->addSeconds(180)->toAtomString());
        $this->assertSame(['requests' => 0], $this->finish($retry));
        $this->assertSame(1, $delivery->refresh()->attempt_count);
    }

    public function test_duplicate_jobs_from_concurrent_whatsapp_reconciliation_only_use_one_retry_attempt(): void
    {
        $this->finish($this->start('whatsapp_inbound', ['message' => 'wamid.retry-send', 'type' => 'image']));
        $delivery = WhatsAppMessageDelivery::sole();
        $rejected = $this->start('whatsapp_send', ['delivery' => $delivery->id, 'error_code' => '130429']);
        $this->assertSame(['requests' => 1], $this->finish($rejected));
        $due = $delivery->refresh()->next_attempt_at->toAtomString();

        $firstScan = $this->start('whatsapp_reconcile', barrier: 'dispatched_delivery', time: $due);
        $this->assertSame("dispatched\n", $this->line($firstScan));
        $secondScan = $this->start('whatsapp_reconcile', time: $due);
        $this->assertSame(['queued' => 1], $this->finish($secondScan));
        $this->release($firstScan);
        $this->assertSame(['queued' => 1], $this->finish($firstScan));
        $this->assertSame(1, $delivery->refresh()->attempt_count);

        $firstJob = $this->start('whatsapp_send', ['delivery' => $delivery->id], 'delivery_claim', $due);
        $this->assertSame("locked\n", $this->line($firstJob));
        $secondJob = $this->start('whatsapp_send', ['delivery' => $delivery->id], time: $due);
        $this->assertBlocked($firstJob, $secondJob);
        $this->release($firstJob);
        $this->assertSame("sending\n", $this->line($firstJob));
        $this->assertSame(['requests' => 0], $this->finish($secondJob));
        $this->release($firstJob);
        $this->assertSame(['requests' => 1], $this->finish($firstJob));
        $this->assertSame(2, $delivery->refresh()->attempt_count);
        $this->assertSame('accepted', $delivery->state->value);
    }

    public function test_interleaved_whatsapp_events_keep_inbound_order_even_when_replies_persist_out_of_order(): void
    {
        $first = $this->start('whatsapp_inbound', ['message' => 'wamid.text-1', 'type' => 'text'], 'whatsapp_event');
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start('whatsapp_inbound', ['message' => 'wamid.image-2', 'type' => 'image']);
        $this->assertBlocked($first, $second);
        $other = $this->start('whatsapp_inbound', ['message' => 'wamid.image.other', 'type' => 'image', 'sender' => 'other']);
        $this->assertSame('Accepted', $this->finish($other)['name']);
        $this->release($first);
        $this->assertSame('Accepted', $this->finish($first)['name']);
        $this->assertSame('Accepted', $this->finish($second)['name']);
        $third = $this->start('whatsapp_inbound', ['message' => 'wamid.text-3', 'type' => 'text']);
        $this->assertSame('Accepted', $this->finish($third)['name']);

        $turns = app(AiTurnCoordinator::class);
        $firstClaim = $turns->claimNext($this->business, 'whatsapp', 'sender');
        $firstReply = $turns->complete($this->business, $firstClaim, 'First reply');
        $this->assertSame(AiTurnOutcome::NotDue, $turns->claimNext($this->business, 'whatsapp', 'sender'));
        WhatsAppText::deliverReply($firstReply);
        $this->assertSame(AiTurnOutcome::NotDue, $turns->claimNext($this->business, 'whatsapp', 'sender'));
        $unsupported = WhatsAppMessageDelivery::query()->whereRelation('inboundEvent', 'message_id', 'wamid.image-2')->sole();
        $this->assertSame(['requests' => 1], $this->finish($this->start('whatsapp_send', ['delivery' => $unsupported->id])));
        $lastClaim = $turns->claimNext($this->business, 'whatsapp', 'sender');
        $turns->complete($this->business, $lastClaim, 'Last reply');

        $events = WhatsAppInboundEvent::query()->where('sender_id', 'sender')->orderBy('id')->get();
        $this->assertSame(['wamid.text-1', 'wamid.image-2', 'wamid.text-3'], $events->pluck('message_id')->all());
        $this->assertSame([$firstClaim->inboundMessage->id, null, $lastClaim->inboundMessage->id], $events->pluck('inbound_message_id')->all());
        $this->assertSame(
            [$events[1]->id, $events[0]->id, $events[2]->id],
            WhatsAppMessageDelivery::query()->whereIn('inbound_event_id', $events->modelKeys())->orderBy('id')->pluck('inbound_event_id')->all(),
        );
    }

    public function test_independent_participants_can_claim_while_another_claim_transaction_is_open(): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $coordinator->inbound($this->business, 'web', 'sender', '1', 'hello');
        $other = $coordinator->inbound($this->business, 'web', 'other', '1', 'hello');
        $first = $this->start('claim', [], 'claim');
        $this->assertSame("locked\n", $this->line($first));
        $independent = $this->start('process', ['sender' => 'other']);
        $this->assertSame('message', $this->finish($independent)['kind']);
        $this->assertSame(AiTurnState::Completed, $other->fresh()->state);
        $this->release($first);
        $this->assertSame('claim', $this->finish($first)['kind']);
    }

    #[DataProvider('registrationScopes')]
    public function test_concurrent_customer_registration_reuses_one_identity_and_associates_each_current_conversation(bool $differentBusiness): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        WhatsAppText::accept($this->business, 'sender', '1', 'Register me');
        $claim = $coordinator->claimNext($this->business, 'whatsapp', 'sender');
        $otherBusiness = $differentBusiness ? Business::factory()->create() : $this->business;
        $otherClaim = $claim;
        if ($differentBusiness) {
            WhatsAppText::accept($otherBusiness, 'sender', '1', 'Register me too');
            $otherClaim = $coordinator->claimNext($otherBusiness, 'whatsapp', 'sender');
        }

        $first = $this->start('register_customer', $this->claimData($claim), 'registration');
        $this->assertSame("locked\n", $this->line($first));
        $this->assertDatabaseCount('customers', 0);
        $second = $this->start('register_customer', [...$this->claimData($otherClaim), 'business' => $otherBusiness->id]);
        $this->assertBlocked($first, $second);
        $this->release($first);
        $firstResult = $this->finish($first);
        $secondResult = $this->finish($second);

        $this->assertSame('registered', $firstResult['status']);
        $this->assertSame('already_registered', $secondResult['status']);
        $this->assertSame($firstResult['customer'], $secondResult['customer']);
        $customerId = $firstResult['customer']['id'];
        $this->assertSame($customerId, ChannelIdentity::sole()->customer_id);
        $this->assertSame($customerId, Conversation::findOrFail($claim->inboundMessage->conversation_id)->customer_id);
        $this->assertSame($customerId, Conversation::findOrFail($otherClaim->inboundMessage->conversation_id)->customer_id);
        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseCount('channel_identities', 1);
        $this->assertDatabaseCount('conversations', $differentBusiness ? 2 : 1);
        $this->assertSame(0, ConversationMessage::query()->where('role', 'assistant')->count());
        $this->assertInstanceOf(ConversationMessage::class, $coordinator->complete($this->business, $claim, 'Welcome'));
        if ($differentBusiness) {
            $this->assertInstanceOf(ConversationMessage::class, $coordinator->complete($otherBusiness, $otherClaim, 'Welcome'));
        }
    }

    public static function registrationScopes(): array
    {
        return [
            'same participant serialized by ownership boundary' => [false],
            'same identity across Businesses resolved after PostgreSQL unique conflict' => [true],
        ];
    }

    public function test_stale_attempt_cannot_register_an_unidentified_contact(): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        WhatsAppText::accept($this->business, 'sender', '1', 'Register me');
        $claim = $coordinator->claimNext($this->business, 'whatsapp', 'sender', 60);
        $takeover = $this->start('claim_customer', [], 'claim', '2030-01-01 12:01:00 UTC');
        $this->assertSame("locked\n", $this->line($takeover));
        $stale = $this->start('register_customer', $this->claimData($claim));
        $this->assertBlocked($takeover, $stale);
        $this->release($takeover);
        $new = $this->finish($takeover);
        $this->assertSame(['status' => 'not_authorized', 'reason' => 'StaleAttempt'], $this->finish($stale));
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('channel_identities', 0);
        $this->assertNull(Conversation::sole()->customer_id);
        $recovered = $this->start('register_customer', [
            'turn' => $new['id'], 'token' => $new['token'], 'inbound' => $claim->inboundMessage->id,
        ]);
        $this->assertSame('registered', $this->finish($recovered)['status']);
        $this->assertDatabaseCount('customers', 1);
    }

    #[DataProvider('authorizedActions')]
    public function test_takeover_fences_an_old_attempt_waiting_on_the_participant_lock(string $action): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $coordinator->inbound($this->business, 'web', 'sender', '1', 'hello');
        $old = $coordinator->claimNext($this->business, 'web', 'sender', 60);
        $takeover = $this->start('claim', [], 'claim', '2030-01-01 12:01:00 UTC');
        $this->assertSame("locked\n", $this->line($takeover));
        $stale = $this->start($action, $this->claimData($old), '', '2030-01-01 12:01:00 UTC');
        $this->assertBlocked($takeover, $stale);
        $this->release($takeover);
        $new = $this->finish($takeover);
        $this->assertNotSame($old->token, $new['token']);
        $this->assertSame(2, AiTurn::findOrFail($old->turnId)->attempt_count);
        $this->assertSame(['kind' => 'outcome', 'name' => 'StaleAttempt'], $this->finish($stale));
        $this->assertDatabaseCount('customers', 0);
        $accepted = $this->start('complete', ['turn' => $new['id'], 'token' => $new['token'], 'inbound' => $old->inboundMessage->id]);
        $this->assertSame('message', $this->finish($accepted)['kind']);
        $this->assertSame(1, ConversationMessage::query()->where('role', 'assistant')->count());
    }

    public static function authorizedActions(): array
    {
        return ['response completion' => ['complete'], 'write callback' => ['write'], 'failure recording' => ['fail']];
    }

    public function test_write_callbacks_serialize_for_one_participant_without_blocking_another(): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $coordinator->inbound($this->business, 'web', 'sender', '1', 'hello');
        $claim = $coordinator->claimNext($this->business, 'web', 'sender');
        $coordinator->inbound($this->business, 'web', 'other', '1', 'hello');
        $otherClaim = $coordinator->claimNext($this->business, 'web', 'other');

        $first = $this->start('write', $this->claimData($claim), 'write');
        $this->assertSame("locked\n", $this->line($first));
        $this->assertDatabaseCount('customers', 0);
        $sameParticipant = $this->start('write', $this->claimData($claim));
        $this->assertBlocked($first, $sameParticipant);
        $independent = $this->start('write', $this->claimData($otherClaim));
        $otherResult = $this->finish($independent);
        $this->assertSame('write', $otherResult['kind']);
        $this->assertSame($otherClaim->inboundMessage->conversation_id, $otherResult['conversation']);
        $this->assertNull($otherResult['previous_customer']);
        $this->assertDatabaseCount('customers', 1);
        $this->release($first);
        $firstResult = $this->finish($first);
        $secondResult = $this->finish($sameParticipant);
        $this->assertSame('write', $firstResult['kind']);
        $this->assertSame('write', $secondResult['kind']);
        $this->assertNull($firstResult['previous_customer']);
        $this->assertSame($firstResult['customer'], $secondResult['previous_customer']);
        $this->assertSame($secondResult['customer'], Conversation::findOrFail($claim->inboundMessage->conversation_id)->customer_id);
        $this->assertDatabaseCount('customers', 3);
        $this->assertSame(2, AiTurn::query()->where('state', AiTurnState::Processing)->count());
        $this->assertSame(0, ConversationMessage::query()->where('role', 'assistant')->count());
    }

    public function test_claim_takeover_waits_for_an_already_authorized_write_to_commit(): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $coordinator->inbound($this->business, 'web', 'sender', '1', 'hello');
        $claim = $coordinator->claimNext($this->business, 'web', 'sender', 60);
        $write = $this->start('write', $this->claimData($claim), 'write');
        $this->assertSame("locked\n", $this->line($write));
        $takeover = $this->start('claim', [], '', '2030-01-01 12:01:00 UTC');
        $this->assertBlocked($write, $takeover);
        $this->release($write);
        $this->assertSame('write', $this->finish($write)['kind']);
        $new = $this->finish($takeover);
        $this->assertSame('claim', $new['kind']);
        $this->assertNotSame($claim->token, $new['token']);
        $stale = $this->start('write', $this->claimData($claim));
        $this->assertSame(['kind' => 'outcome', 'name' => 'StaleAttempt'], $this->finish($stale));
        $this->assertDatabaseCount('customers', 1);
    }

    #[DataProvider('replacementOrder')]
    public function test_write_and_conversation_replacement_use_the_same_participant_lock(bool $replacementFirst): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $turn = $coordinator->inbound($this->business, 'web', 'sender', '1', 'hello');
        $claim = $coordinator->claimNext($this->business, 'web', 'sender');
        $time = '2030-01-02 00:00:00 UTC';
        $first = $this->start($replacementFirst ? 'inbound' : 'write', $replacementFirst ? ['message' => '2'] : $this->claimData($claim), $replacementFirst ? 'insert' : 'write', $time);
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start($replacementFirst ? 'write' : 'inbound', $replacementFirst ? $this->claimData($claim) : ['message' => '2'], '', $time);
        $this->assertBlocked($first, $second);
        $this->release($first);
        $firstResult = $this->finish($first);
        $secondResult = $this->finish($second);

        if ($replacementFirst) {
            $this->assertSame('turn', $firstResult['kind']);
            $this->assertSame(['kind' => 'outcome', 'name' => 'Superseded'], $secondResult);
            $this->assertSame(AiTurnState::Superseded, $turn->fresh()->state);
            $this->assertDatabaseCount('customers', 0);
        } else {
            $this->assertSame('write', $firstResult['kind']);
            $this->assertSame('turn', $secondResult['kind']);
            $this->assertDatabaseCount('customers', 1);
            $lateWrite = $this->start('write', $this->claimData($claim), '', $time);
            $this->assertSame(['kind' => 'outcome', 'name' => 'Superseded'], $this->finish($lateWrite));
            $this->assertDatabaseCount('customers', 1);
        }
        $this->assertDatabaseCount('conversations', 2);
        $this->assertSame('2030-01-01 12:00:00', Conversation::findOrFail($claim->inboundMessage->conversation_id)->last_activity_at->format('Y-m-d H:i:s'));
        $this->assertSame(0, ConversationMessage::query()->where('role', 'assistant')->count());
    }

    public function test_concurrent_completions_accept_only_one_assistant_message(): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $coordinator->inbound($this->business, 'web', 'sender', '1', 'hello');
        $claim = $coordinator->claimNext($this->business, 'web', 'sender');
        $first = $this->start('complete', $this->claimData($claim), 'insert');
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start('complete', $this->claimData($claim));
        $this->assertBlocked($first, $second);
        $this->release($first);
        $this->assertSame('message', $this->finish($first)['kind']);
        $this->assertSame(['kind' => 'outcome', 'name' => 'StaleAttempt'], $this->finish($second));
        $this->assertDatabaseCount('conversation_messages', 2);
    }

    #[DataProvider('responseOrder')]
    public function test_late_normal_response_and_fallback_race_to_accept_only_one_reply(bool $fallbackFirst): void
    {
        config(['conversation.processing.max_attempts' => 1]);
        $coordinator = app(AiTurnCoordinator::class);
        $turn = $coordinator->inbound($this->business, 'web', 'sender', '1', 'hello');
        $claim = $coordinator->claimNext($this->business, 'web', 'sender');
        $time = '2030-01-01 12:05:00 UTC';
        $normal = $this->claimData($claim);
        $fallback = ['conversation' => $turn->inboundMessage->conversation_id, 'max_attempts' => 1];
        $first = $this->start($fallbackFirst ? 'queued_process' : 'complete', $fallbackFirst ? $fallback : $normal, 'insert', $time);
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start($fallbackFirst ? 'complete' : 'queued_process', $fallbackFirst ? $normal : $fallback, time: $time);
        $this->assertBlocked($first, $second);
        $this->release($first);
        $firstResult = $this->finish($first);
        $secondResult = $this->finish($second);

        $this->assertSame('job', ($fallbackFirst ? $firstResult : $secondResult)['kind']);
        if ($fallbackFirst) {
            $this->assertSame(['kind' => 'outcome', 'name' => 'StaleAttempt'], $secondResult);
            $this->assertStringContainsString('No pudimos completar tu solicitud', $turn->fresh()->assistantMessage->content);
        } else {
            $this->assertSame('message', $firstResult['kind']);
            $this->assertSame('answer', $turn->fresh()->assistantMessage->content);
        }
        $this->assertSame(AiTurnState::Completed, $turn->refresh()->state);
        $this->assertSame($fallbackFirst, $turn->fallback_used);
        $this->assertSame(1, $turn->attempt_count);
        $this->assertDatabaseCount('conversation_messages', 2);
    }

    public static function responseOrder(): array
    {
        return ['normal response first' => [false], 'fallback first' => [true]];
    }

    #[DataProvider('replacementOrder')]
    public function test_completion_and_replacement_share_s10_lifecycle_synchronization(bool $replacementFirst): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $turn = $coordinator->inbound($this->business, 'web', 'sender', '1', 'hello');
        $claim = $coordinator->claimNext($this->business, 'web', 'sender');
        $completionData = $this->claimData($claim);
        $first = $this->start($replacementFirst ? 'inbound' : 'complete', $replacementFirst ? ['message' => '2'] : $completionData, 'insert', '2030-01-02 00:00:00 UTC');
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start($replacementFirst ? 'complete' : 'inbound', $replacementFirst ? $completionData : ['message' => '2'], '', '2030-01-02 00:00:00 UTC');
        $this->assertBlocked($first, $second);
        $this->release($first);
        $firstResult = $this->finish($first);
        $secondResult = $this->finish($second);
        if ($replacementFirst) {
            $this->assertSame(['kind' => 'outcome', 'name' => 'Superseded'], $secondResult);
            $this->assertSame(AiTurnState::Superseded, $turn->fresh()->state);
            $this->assertSame('2030-01-01 12:00:00', Conversation::findOrFail($claim->inboundMessage->conversation_id)->last_activity_at->format('Y-m-d H:i:s'));
            $this->assertDatabaseCount('conversations', 2);
            $this->assertSame(0, ConversationMessage::query()->where('role', 'assistant')->count());
        } else {
            $this->assertSame('message', $firstResult['kind']);
            $this->assertSame('turn', $secondResult['kind']);
            $this->assertSame(AiTurnState::Completed, $turn->fresh()->state);
            $this->assertDatabaseCount('conversations', 1);
            $this->assertSame(1, ConversationMessage::query()->where('role', 'assistant')->count());
        }
    }

    public static function replacementOrder(): array
    {
        return ['replacement first' => [true], 'completion first' => [false]];
    }

    #[DataProvider('processingPaths')]
    public function test_killed_provider_execution_is_durably_recoverable(string $processing): void
    {
        $turn = app(AiTurnCoordinator::class)->inbound($this->business, 'web', 'sender', '1', 'hello');
        $interrupted = $this->start($processing, [], 'generate');
        $this->assertSame("generating\n", $this->line($interrupted));
        $this->assertSame(AiTurnState::Processing, $turn->fresh()->state);
        $this->assertSame(1, $turn->fresh()->attempt_count);
        proc_terminate($this->workers[$interrupted]['process']);
        foreach ($this->workers[$interrupted]['pipes'] as $pipe) {
            fclose($pipe);
        }
        proc_close($this->workers[$interrupted]['process']);
        unset($this->workers[$interrupted]);
        $recovery = $this->start($processing, [], '', '2030-01-01 12:05:00 UTC');
        $this->assertSame('message', $this->finish($recovery)['kind']);
        $this->assertSame(AiTurnState::Completed, $turn->fresh()->state);
        $this->assertSame(2, $turn->fresh()->attempt_count);
        $this->assertDatabaseCount('conversation_messages', 2);
    }

    public function test_concurrent_last_attempt_takeovers_and_finalization_claims_cannot_exceed_the_budget(): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $turn = $coordinator->inbound($this->business, 'web', 'sender', '1', 'hello');
        $coordinator->claimNext($this->business, 'web', 'sender');
        $this->travel(300)->seconds();
        $coordinator->claimNext($this->business, 'web', 'sender');
        $first = $this->start('claim', [], 'claim', '2030-01-01 12:10:00 UTC');
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start('claim', [], '', '2030-01-01 12:10:00 UTC');
        $this->assertBlocked($first, $second);
        $this->release($first);
        $this->assertSame('claim', $this->finish($first)['kind']);
        $this->assertSame(['kind' => 'outcome', 'name' => 'Busy'], $this->finish($second));
        $this->assertSame(3, $turn->fresh()->attempt_count);
        $this->travelTo(Carbon::parse('2030-01-01 12:15:00 UTC'));
        $this->assertSame(AiTurnOutcome::FailureResolutionPending, $coordinator->claimNext($this->business, 'web', 'sender'));
        $first = $this->start('claim_finalization', [], 'claim', '2030-01-01 12:15:00 UTC');
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start('claim_finalization', [], '', '2030-01-01 12:15:00 UTC');
        $this->assertBlocked($first, $second);
        $this->release($first);
        $this->assertSame('claim', $this->finish($first)['kind']);
        $this->assertSame(['kind' => 'outcome', 'name' => 'Busy'], $this->finish($second));
        $this->assertSame(3, $turn->fresh()->attempt_count);
        $this->assertSame(1, $turn->fresh()->diagnostics['finalization']['claim_count']);
        $this->assertDatabaseCount('conversation_messages', 1);
    }

    public function test_killed_finalizer_is_recovered_without_another_model_attempt_or_duplicate_terminal_disposition(): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $turn = $coordinator->inbound($this->business, 'web', 'sender', '1', 'hello');
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $claim = $coordinator->claimNext($this->business, 'web', 'sender');
            $failed = $coordinator->fail($this->business, $claim);
            if ($failed->next_attempt_at !== null) {
                $this->travelTo($failed->next_attempt_at);
            }
        }
        $time = now()->toAtomString();
        $interrupted = $this->start('finalize', [], 'finalize', $time);
        $this->assertSame("resolving_failure\n", $this->line($interrupted));
        $old = $turn->fresh()->claim_token;
        $this->assertSame(AiTurnState::ResolvingFailure, $turn->fresh()->state);
        proc_terminate($this->workers[$interrupted]['process']);
        foreach ($this->workers[$interrupted]['pipes'] as $pipe) {
            fclose($pipe);
        }
        proc_close($this->workers[$interrupted]['process']);
        unset($this->workers[$interrupted]);
        $this->travel(300)->seconds();
        $current = $coordinator->claimFinalizationNext($this->business, 'web', 'sender');
        $this->assertNotSame($old, $current->token);
        $this->assertSame(3, $turn->fresh()->attempt_count);
        $this->assertSame(AiTurnOutcome::StaleAttempt, $coordinator->complete($this->business,
            new AiTurnClaim($turn->id, $old, $turn->inboundMessage), 'obsolete'));
        $first = $this->start('terminate', $this->claimData($current), 'claim', now()->toAtomString());
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start('terminate', $this->claimData($current), '', now()->toAtomString());
        $this->assertBlocked($first, $second);
        $this->release($first);
        $this->assertSame('turn', $this->finish($first)['kind']);
        $this->assertSame(['kind' => 'outcome', 'name' => 'StaleAttempt'], $this->finish($second));
        $this->assertSame(AiTurnState::ClosedWithoutResponse, $turn->fresh()->state);
        $this->assertNotNull($turn->fresh()->terminal_at);
        $this->assertSame(3, $turn->fresh()->attempt_count);
        $this->assertDatabaseCount('conversation_messages', 1);
    }

    public static function processingPaths(): array
    {
        return ['coordinator' => ['process'], 'SDK agent' => ['sdk_process']];
    }

    #[DataProvider('proposalRetries')]
    public function test_concurrent_proposal_preparation_is_idempotent_and_cannot_change_the_same_turn_payload(bool $different): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $coordinator->inbound($this->business, 'web', 'sender', '1', 'Book');
        $claim = $coordinator->claimNext($this->business, 'web', 'sender');
        $data = [...$this->claimData($claim), ...$this->proposalData()];
        $first = $this->start('prepare_proposal', $data, 'proposal');
        $this->assertSame("locked\n", $this->line($first));
        $this->assertDatabaseCount('appointment_proposals', 0);
        $retry = $data;
        if ($different) {
            $retry['payload']['starts_at'] = '2030-02-01T11:00:00+00:00';
            $retry['presentation']['starts_at'] = '2030-02-01T11:00:00+00:00';
            $retry['presentation']['ends_at'] = '2030-02-01T12:00:00+00:00';
        }
        $second = $this->start('prepare_proposal', $retry);
        $this->assertBlocked($first, $second);
        $this->release($first);
        $result = $this->finish($first);
        $this->assertSame('proposal', $result['kind']);
        $this->assertSame($different ? ['kind' => 'proposal_outcome', 'name' => 'ParametersConflict'] : $result, $this->finish($second));
        $this->assertDatabaseCount('appointment_proposals', 1);
        $this->assertSame($data['payload'], AppointmentProposal::sole()->canonicalPayload()->toArray());
    }

    public static function proposalRetries(): array
    {
        return ['same parameters' => [false], 'different parameters' => [true]];
    }

    public function test_confirmation_request_and_promotion_commit_together_under_overlapping_completions(): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $coordinator->inbound($this->business, 'web', 'sender', '1', 'Book');
        $claim = $coordinator->claimNext($this->business, 'web', 'sender');
        $data = $this->proposalData();
        $proposal = app(AppointmentProposals::class)->prepare($this->business, $claim,
            AppointmentProposalPayload::fromArray(AppointmentProposalOperation::Create, $data['payload']),
            AppointmentProposalPresentation::fromArray($data['presentation']));
        $generated = 'La consulta cuesta 45 €. ¿Confirmas la cita con Laura para el 1 de febrero a las once?';
        $first = $this->start('complete', [...$this->claimData($claim), 'content' => $generated], 'promotion');
        $this->assertSame("locked\n", $this->line($first));
        $this->assertSame(AppointmentProposalState::Prepared, $proposal->fresh()->state);
        $this->assertNull($proposal->fresh()->confirmation_request_message_id);
        $this->assertSame(AiTurnState::Processing, AiTurn::findOrFail($claim->turnId)->state);
        $this->assertDatabaseCount('conversation_messages', 1);
        $second = $this->start('complete', [...$this->claimData($claim), 'content' => '¿Quieres reservar esta otra propuesta?']);
        $this->assertBlocked($first, $second);
        $this->release($first);
        $result = $this->finish($first);
        $this->assertSame('message', $result['kind']);
        $this->assertSame(['kind' => 'outcome', 'name' => 'StaleAttempt'], $this->finish($second));
        $this->assertSame(AppointmentProposalState::Pending, $proposal->fresh()->state);
        $this->assertSame($result['id'], $proposal->fresh()->confirmation_request_message_id);
        $this->assertSame($result['id'], AiTurn::findOrFail($claim->turnId)->assistant_message_id);
        $this->assertSame($generated, ConversationMessage::findOrFail($result['id'])->content);
        $this->assertDatabaseCount('conversation_messages', 2);
        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('appointment_audits', 0);
    }

    public function test_claim_takeover_prevents_stale_generator_from_promoting_prepared_proposal(): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $coordinator->inbound($this->business, 'web', 'sender', '1', 'Book');
        $claim = $coordinator->claimNext($this->business, 'web', 'sender');
        $data = $this->proposalData();
        $proposal = app(AppointmentProposals::class)->prepare($this->business, $claim,
            AppointmentProposalPayload::fromArray(AppointmentProposalOperation::Create, $data['payload']),
            AppointmentProposalPresentation::fromArray($data['presentation']));
        $takeover = $this->start('claim', [], 'claim', '2030-01-01 12:05:00 UTC');
        $this->assertSame("locked\n", $this->line($takeover));
        $stale = $this->start('complete', $this->claimData($claim));
        $this->assertBlocked($takeover, $stale);
        $this->release($takeover);
        $newClaim = $this->finish($takeover);
        $this->assertSame('claim', $newClaim['kind']);
        $this->assertSame(['kind' => 'outcome', 'name' => 'StaleAttempt'], $this->finish($stale));
        $this->assertSame(AppointmentProposalState::Prepared, $proposal->fresh()->state);
        $this->assertNull($proposal->fresh()->confirmation_request_message_id);
        $this->assertDatabaseCount('conversation_messages', 1);
        $current = $this->start('complete', ['turn' => $newClaim['id'], 'token' => $newClaim['token'], 'inbound' => $claim->inboundMessage->id]);
        $this->assertSame('message', $this->finish($current)['kind']);
        $this->assertSame(AppointmentProposalState::Pending, $proposal->fresh()->state);
        $this->assertDatabaseCount('appointment_proposals', 1);
    }

    public function test_replacement_blocks_authorized_lookup_until_only_the_new_proposal_is_active(): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $coordinator->inbound($this->business, 'web', 'sender', '1', 'Book');
        $claim = $coordinator->claimNext($this->business, 'web', 'sender');
        $data = $this->proposalData();
        $proposals = app(AppointmentProposals::class);
        $old = $proposals->prepare($this->business, $claim,
            AppointmentProposalPayload::fromArray(AppointmentProposalOperation::Create, $data['payload']),
            AppointmentProposalPresentation::fromArray($data['presentation']));
        $prompt = $coordinator->complete($this->business, $claim, 'Confirm?');
        $old->update(['state' => 'pending', 'confirmation_request_message_id' => $prompt->id]);
        $coordinator->inbound($this->business, 'web', 'sender', '2', 'Change the Appointment');
        $claim = $coordinator->claimNext($this->business, 'web', 'sender');
        $data = [...$data, ...$this->claimData($claim)];
        $replacement = $this->start('prepare_proposal', $data, 'proposal');
        $this->assertSame("locked\n", $this->line($replacement));
        $this->assertSame(AppointmentProposalState::Pending, $old->fresh()->state);
        $lookup = $this->start('active_proposal', $data);
        $this->assertBlocked($replacement, $lookup);
        $this->release($replacement);
        $new = $this->finish($replacement);
        $this->assertSame($new, $this->finish($lookup));
        $this->assertNotSame($old->id, $new['id']);
        $this->assertSame(AppointmentProposalState::Rejected, $old->fresh()->state);
        $this->assertDatabaseCount('appointment_proposals', 2);
        $this->assertSame(1, AppointmentProposal::query()->whereIn('state', ['prepared', 'pending'])->count());
    }

    #[DataProvider('proposalRetries')]
    public function test_postgresql_uniqueness_fences_concurrent_inserts_without_application_locking(bool $differentTurn): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        $firstTurn = $coordinator->inbound($this->business, 'web', 'sender', '1', 'Book');
        $secondTurn = $coordinator->inbound($this->business, 'web', 'sender', '2', 'Another choice');
        $data = [...$this->proposalData(), 'conversation' => $firstTurn->inboundMessage->conversation_id, 'turn' => $firstTurn->id];
        $first = $this->start('insert_proposal', $data, 'proposal');
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start('insert_proposal', [...$data, 'turn' => $differentTurn ? $secondTurn->id : $firstTurn->id]);
        $this->assertBlocked($first, $second);
        $this->release($first);
        $this->assertSame('proposal', $this->finish($first)['kind']);
        $this->assertSame(['kind' => 'sqlstate', 'code' => '23505'], $this->finish($second));
        $this->assertDatabaseCount('appointment_proposals', 1);
    }

    /** @return array{payload: array, presentation: array} */
    private function proposalData(): array
    {
        $service = Service::factory()->for($this->business)->create();
        $professional = Professional::factory()->for($this->business)->create(['display_name' => 'Dra. Laura']);
        $start = CarbonImmutable::parse('2030-02-01 10:00:00 UTC');

        return [
            'payload' => AppointmentProposalPayload::create($service->id, $professional->id, $start)->toArray(),
            'presentation' => (new AppointmentProposalPresentation($service->name, $professional->display_name, $start, $start->addHour(), $this->business->timezone))->toArray(),
        ];
    }

    public function test_concurrent_confirmations_of_the_same_claim_return_one_committed_result_and_audit(): void
    {
        [$claim, $proposal, $appointment] = $this->confirmation();
        $first = $this->start('confirm_proposal', $this->claimData($claim), 'execution');
        $this->assertSame("locked\n", $this->line($first));
        $this->assertSame('confirmed', $appointment->fresh()->status);
        $this->assertNull($proposal->fresh()->result);
        $second = $this->start('confirm_proposal', $this->claimData($claim));
        $this->assertBlocked($first, $second);
        $this->release($first);
        $result = $this->finish($first);
        $this->assertSame($result, $this->finish($second));
        $this->assertSame('cancelled', $result['outcome']);
        $this->assertSame($result, $proposal->fresh()->result);
        $this->assertSame('cancelled', $appointment->fresh()->status);
        $this->assertDatabaseCount('appointment_audits', 1);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_terminal_failure_serializes_with_an_authorized_appointment_write(bool $writeFirst): void
    {
        $coordinator = app(AiTurnCoordinator::class);
        WhatsAppText::accept($this->business, 'sender', 'informational', 'Hola');
        $claim = $coordinator->claimNext($this->business, 'whatsapp', 'sender');
        $coordinator->complete($this->business, $claim, '¿En qué puedo ayudar?');
        $delivery = WhatsAppMessageDelivery::sole();
        $this->assertSame(['requests' => 1], $this->finish($this->start('whatsapp_send', ['delivery' => $delivery->id])));
        $delivery->refresh();
        [$confirming, $proposal, $appointment] = $this->confirmation();
        $event = [
            'phone_number_id' => '100', 'attempt_id' => $delivery->attempt_id, 'provider_message_id' => $delivery->provider_message_id,
            'status' => 'failed', 'provider_error_code' => '131026',
        ];

        if ($writeFirst) {
            $first = $write = $this->start('confirm_proposal', $this->claimData($confirming), 'execution');
            $this->assertSame("locked\n", $this->line($first));
            $second = $failure = $this->start('whatsapp_status', $event);
        } else {
            $first = $failure = $this->start('whatsapp_status', $event, 'terminal');
            $this->assertSame("locked\n", $this->line($first));
            $second = $write = $this->start('confirm_proposal', $this->claimData($confirming));
        }
        $this->assertBlocked($first, $second);
        $this->release($first);
        $result = $this->finish($write);
        $this->assertSame(['rejection' => null], $this->finish($failure));

        $this->assertSame($writeFirst ? 'completed' : 'not_authorized', $result['status']);
        $this->assertSame($writeFirst ? 'cancelled' : 'confirmed', $appointment->refresh()->status);
        $this->assertSame($writeFirst ? $result : null, $proposal->refresh()->result);
        $this->assertDatabaseCount('appointment_audits', (int) $writeFirst);
        $this->assertSame(AiTurnState::ClosedWithoutResponse, AiTurn::findOrFail($confirming->turnId)->state);
        $this->assertNotNull($delivery->refresh()->terminal_handled_at);
        $this->assertSame(AiTurnOutcome::StaleAttempt, $coordinator->complete($this->business, $confirming, 'Stale reply'));
    }

    public function test_identity_reassignment_cannot_transfer_ownership_through_registration_waiting_on_execution(): void
    {
        [$claim, $proposal, $appointment] = $this->confirmation();
        $customerId = $appointment->customer_id;
        $first = $this->start('confirm_proposal', $this->claimData($claim), 'execution');
        $this->assertSame("locked\n", $this->line($first));
        $other = Customer::factory()->create();
        ChannelIdentity::query()->where('external_id', 'sender')->update(['customer_id' => $other->id]);
        $registration = $this->start('register_customer', $this->claimData($claim));
        $this->assertBlocked($first, $registration);
        $this->release($first);

        $result = $this->finish($first);
        $this->assertSame('completed', $result['status']);
        $this->assertSame($customerId, $result['customer_id']);
        $this->assertSame(['status' => 'identification_failed'], $this->finish($registration));
        $this->assertSame($customerId, $proposal->conversation->fresh()->customer_id);
        $this->assertSame($customerId, $appointment->fresh()->customer_id);
        $this->assertSame($result, $proposal->fresh()->result);
        $this->assertDatabaseCount('appointment_audits', 1);
    }

    public function test_claim_takeover_fences_a_confirmation_waiting_on_participant_ownership(): void
    {
        [$claim, $proposal] = $this->confirmation();
        $takeover = $this->start('claim_customer', [], 'claim', '2030-01-01 12:05:00 UTC');
        $this->assertSame("locked\n", $this->line($takeover));
        $stale = $this->start('confirm_proposal', $this->claimData($claim));
        $this->assertBlocked($takeover, $stale);
        $this->release($takeover);
        $new = $this->finish($takeover);
        $this->assertSame(['status' => 'not_authorized', 'reason' => 'StaleAttempt'], $this->finish($stale));
        $this->assertSame(AppointmentProposalState::Pending, $proposal->fresh()->state);
        $this->assertDatabaseCount('appointment_audits', 0);
        $current = $this->start('confirm_proposal', [
            'turn' => $new['id'], 'token' => $new['token'], 'inbound' => $claim->inboundMessage->id,
        ]);
        $this->assertSame('cancelled', $this->finish($current)['outcome']);
        $this->assertDatabaseCount('appointment_audits', 1);
    }

    public function test_already_authorized_confirmation_commits_before_takeover_and_is_recovered_without_reexecution(): void
    {
        [$claim, $proposal] = $this->confirmation();
        $first = $this->start('confirm_proposal', $this->claimData($claim), 'execution');
        $this->assertSame("locked\n", $this->line($first));
        $takeover = $this->start('claim_customer', [], '', '2030-01-01 12:05:00 UTC');
        $this->assertBlocked($first, $takeover);
        $this->release($first);
        $result = $this->finish($first);
        $new = $this->finish($takeover);
        $retry = $this->start('confirm_proposal', [
            'turn' => $new['id'], 'token' => $new['token'], 'inbound' => $claim->inboundMessage->id,
        ]);
        $this->assertSame($result, $this->finish($retry));
        $this->assertSame($result, $proposal->fresh()->result);
        $this->assertDatabaseCount('appointment_audits', 1);
    }

    public function test_scheduler_recovers_a_terminated_worker_without_repeating_its_committed_cancellation(): void
    {
        [$claim, $proposal, $appointment] = $this->confirmation();
        $turns = app(AiTurnCoordinator::class);
        $failed = $turns->fail($this->business, $claim);
        $this->travelTo($failed->next_attempt_at);
        $queueName = $this->useRedisQueue();
        $redis = Queue::connection('redis');
        $this->runScheduleTick();
        $this->assertSame(1, $redis->pendingSize($queueName));

        $worker = $this->start('redis_worker', [
            'queue' => $queueName,
            'confirm_cancellation' => true,
        ], 'generate', now()->toAtomString());
        $this->assertSame("generating\n", $this->line($worker));
        $stored = $proposal->fresh()->result;
        $this->assertSame('cancelled', $stored['outcome']);
        $this->killWorker($worker);
        $this->assertSame(1, $redis->reservedSize($queueName));
        $interrupted = AiTurn::findOrFail($claim->turnId);
        $this->assertSame(AiTurnState::Processing, $interrupted->state);
        $this->assertSame(2, $interrupted->attempt_count);
        $this->assertNull($interrupted->assistant_message_id);

        $this->travelTo($interrupted->claimed_until->copy()->subSecond());
        $this->runScheduleTick();
        $this->assertSame(0, $redis->pendingSize($queueName));
        $this->travel(1)->second();
        $this->runScheduleTick();
        $this->travel(1)->minute();
        $this->runScheduleTick();
        $this->assertSame(2, $redis->pendingSize($queueName));
        ConversationAgent::fake(function () use ($interrupted, $stored, $queueName): string {
            $current = $interrupted->fresh();
            $competitor = $this->start('redis_worker', ['queue' => $queueName], time: now()->toAtomString());
            $this->assertSame(['kind' => 'job'], $this->finish($competitor));
            $this->assertSame($current->claim_token, $interrupted->fresh()->claim_token);
            $retry = new AiTurnClaim($current->id, $current->claim_token, $current->inboundMessage);
            $this->assertSame($stored, app(ConfirmAppointmentProposal::class)->handle($this->business, $retry, true));

            return 'Tu cita fue cancelada.';
        })->preventStrayPrompts();

        $this->artisan('queue:work', ['connection' => 'redis', '--stop-when-empty' => true, '--sleep' => 0])->assertSuccessful();

        $this->assertSame(0, $redis->size($queueName));
        $this->assertSame(AiTurnState::Completed, $interrupted->refresh()->state);
        $this->assertSame(3, $interrupted->attempt_count);
        $this->assertSame(AiTurnFailureReason::ClaimExpired->value, $interrupted->diagnostics['attempts'][2]['failure']['reason']);
        $this->assertSame('Tu cita fue cancelada.', $interrupted->assistantMessage->content);
        $this->assertDatabaseCount('conversation_messages', 4);
        $this->assertSame('cancelled', $appointment->fresh()->status);
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseCount('appointment_audits', 1);
        $this->assertSame($stored, $proposal->fresh()->result);
        ConversationAgent::assertPromptedTimes(1);
    }

    public function test_scheduler_recovers_a_worker_killed_during_atomic_fallback_acceptance(): void
    {
        [$claim, $proposal, $appointment] = $this->confirmation();
        $stored = app(ConfirmAppointmentProposal::class)->handle($this->business, $claim, true);
        $this->assertSame('cancelled', $stored['outcome']);
        $turn = app(AiTurnCoordinator::class)->fail($this->business, $claim, AiTurnFailure::NonRecoverable, AiTurnFailureReason::GenerationFailed);
        $queueName = $this->useRedisQueue();
        $redis = Queue::connection('redis');
        $this->runScheduleTick();
        $worker = $this->start('redis_worker', ['queue' => $queueName], 'after_insert', now()->toAtomString());
        $this->assertSame("locked\n", $this->line($worker));
        $this->assertSame(AiTurnState::ResolvingFailure, $turn->refresh()->state);
        $this->assertDatabaseCount('conversation_messages', 3);
        $this->killWorker($worker);
        $this->assertSame(1, $redis->reservedSize($queueName));
        $this->assertNull($turn->fresh()->assistant_message_id);

        $this->business->update(['timezone' => 'UTC']);
        ConversationAgent::fake([])->preventStrayPrompts();
        $this->travelTo($turn->claimed_until);
        $this->runScheduleTick();
        $this->travel(1)->minute();
        $this->runScheduleTick();
        $this->assertSame(2, $redis->pendingSize($queueName));
        $this->artisan('queue:work', ['connection' => 'redis', '--stop-when-empty' => true, '--sleep' => 0])->assertSuccessful();

        $this->assertSame(0, $redis->size($queueName));
        $this->assertSame(AiTurnState::Completed, $turn->refresh()->state);
        $this->assertTrue($turn->fallback_used);
        $this->assertSame(1, $turn->attempt_count);
        $this->assertSame(2, $turn->diagnostics['finalization']['claim_count']);
        $this->assertSame(AiTurnFailureReason::GenerationFailed, $turn->failure_reason);
        $this->assertSame(AiTurnFailureReason::ClaimExpired->value, $turn->diagnostics['finalization']['last_failure']['reason']);
        $this->assertStringContainsString('Tu cita ha sido cancelada.', $turn->assistantMessage->content);
        $this->assertStringContainsString('01/02/2030 a las 11:00:00', $turn->assistantMessage->content);
        $this->assertSame('cancelled', $appointment->fresh()->status);
        $this->assertSame($stored, $proposal->fresh()->result);
        $this->assertDatabaseCount('conversation_messages', 4);
        $this->assertDatabaseCount('appointment_audits', 1);
        ConversationAgent::assertNeverPrompted();
    }

    public function test_conversation_replacement_fences_a_waiting_confirmation(): void
    {
        [$claim, $proposal, $appointment] = $this->confirmation();
        $replacement = $this->start('inbound_customer', ['message' => 'new'], 'insert', '2030-01-02 12:00:00 UTC');
        $this->assertSame("locked\n", $this->line($replacement));
        $old = $this->start('confirm_proposal', $this->claimData($claim));
        $this->assertBlocked($replacement, $old);
        $this->release($replacement);
        $this->finish($replacement);
        $this->assertSame(['status' => 'not_authorized', 'reason' => 'Superseded'], $this->finish($old));
        $this->assertNull($proposal->fresh()->result);
        $this->assertSame('confirmed', $appointment->fresh()->status);
        $this->assertDatabaseCount('appointment_audits', 0);
    }

    public function test_independent_participant_can_execute_while_another_confirmation_is_uncommitted(): void
    {
        [$claim] = $this->confirmation();
        [$other] = $this->confirmation('other');
        $first = $this->start('confirm_proposal', $this->claimData($claim), 'execution');
        $this->assertSame("locked\n", $this->line($first));
        $independent = $this->start('confirm_proposal', $this->claimData($other));
        $this->assertSame('completed', $this->finish($independent)['status']);
        $this->assertDatabaseCount('appointment_audits', 1);
        $this->release($first);
        $this->assertSame('completed', $this->finish($first)['status']);
        $this->assertDatabaseCount('appointment_audits', 2);
    }

    public function test_real_postgresql_deadlock_rolls_back_one_entire_execution_and_allows_turn_retry(): void
    {
        [$claim, $firstProposal] = $this->confirmation();
        [$other, $otherProposal] = $this->confirmation('other');
        $first = $this->start('confirm_proposal', [...$this->claimData($claim), 'locks' => [912001, 912002]], 'deadlock');
        $this->assertSame("locked\n", $this->line($first));
        $second = $this->start('confirm_proposal', [...$this->claimData($other), 'locks' => [912002, 912001]], 'deadlock');
        $this->assertSame("locked\n", $this->line($second));
        $this->release($first);
        $this->release($second);
        $results = [$this->finish($first), $this->finish($second)];
        $failedIndex = isset($results[0]['technical_error']) ? 0 : 1;
        $this->assertSame(['technical_error' => '40P01'], $results[$failedIndex]);
        $this->assertSame('completed', $results[1 - $failedIndex]['status']);
        $proposal = [$firstProposal, $otherProposal][$failedIndex];
        $this->assertSame(AppointmentProposalState::Pending, $proposal->fresh()->state);
        $this->assertNull($proposal->fresh()->result);
        $this->assertDatabaseCount('appointment_audits', 1);
        $retry = $this->start('confirm_proposal', $this->claimData([$claim, $other][$failedIndex]));
        $this->assertSame('completed', $this->finish($retry)['status']);
        $this->assertDatabaseCount('appointment_audits', 2);
    }

    public function test_real_serializable_snapshot_conflict_leaves_confirmation_retryable_without_a_result(): void
    {
        [$claim, $proposal, $appointment] = $this->confirmation();
        $change = $this->start('change_appointment', [...$this->claimData($claim), 'appointment' => $appointment->id], 'write');
        $this->assertSame("locked\n", $this->line($change));
        $confirmation = $this->start('confirm_proposal', [...$this->claimData($claim), 'serializable' => true]);
        $this->assertBlocked($change, $confirmation);
        $this->release($change);
        $this->assertSame(['kind' => 'changed'], $this->finish($change));
        $this->assertSame(['technical_error' => '40001'], $this->finish($confirmation));
        $this->assertSame(AppointmentProposalState::Pending, $proposal->fresh()->state);
        $this->assertNull($proposal->fresh()->result);
        $this->assertDatabaseCount('appointment_audits', 0);
        $retry = $this->start('confirm_proposal', $this->claimData($claim));
        $this->assertSame('not_eligible', $this->finish($retry)['outcome']);
        $this->assertSame(AppointmentProposalState::Rejected, $proposal->fresh()->state);
        $this->assertDatabaseCount('appointment_audits', 0);
    }

    /** @return array{AiTurnClaim, AppointmentProposal, Appointment} */
    private function confirmation(string $sender = 'sender'): array
    {
        $customer = Customer::factory()->create();
        ChannelIdentity::factory()->for($customer)->create(['external_id' => $sender]);
        $service = Service::factory()->for($this->business)->create();
        $professional = Professional::factory()->for($this->business)->create();
        $appointment = Appointment::factory()->for($customer)->for($service)->for($professional)->create([
            'starts_at' => '2030-02-01 10:00 UTC', 'ends_at' => '2030-02-01 11:00 UTC', 'status' => 'confirmed',
        ]);
        $coordinator = app(AiTurnCoordinator::class);
        WhatsAppText::accept($this->business, $sender, '1', 'Cancelar mi cita');
        $claim = $coordinator->claimNext($this->business, 'whatsapp', $sender);
        $result = app(PrepareAppointmentProposal::class)->handle($this->business, $claim, AppointmentProposalOperation::Cancel, ['appointment_id' => $appointment->id]);
        $this->assertSame('prepared', $result['status']);
        WhatsAppText::deliverReply($coordinator->complete($this->business, $claim, '¿Confirmas la cancelación?'));
        WhatsAppText::accept($this->business, $sender, '2', 'Sí');

        return [
            $coordinator->claimNext($this->business, 'whatsapp', $sender),
            AppointmentProposal::findOrFail($result['proposal_id']), $appointment,
        ];
    }

    /** @return array{turn: int, token: string, inbound: int} */
    private function claimData(AiTurnClaim $claim): array
    {
        return ['turn' => $claim->turnId, 'token' => $claim->token, 'inbound' => $claim->inboundMessage->id];
    }

    private function professionalDelivery(): WhatsAppMessageDelivery
    {
        Queue::fake([SendWhatsAppMessage::class]);
        config([
            'whatsapp.business_phone_number_map' => ['100' => $this->business->id],
            'whatsapp.professional_notifications.senders' => [],
        ]);
        $appointment = Appointment::factory()
            ->for(Service::factory()->for($this->business))
            ->for(Professional::factory()->for($this->business)->state(['notification_phone' => '+12025550180']))
            ->create();
        DB::transaction(function () use ($appointment): void {
            $audit = app(AppendAppointmentAudit::class)->created($appointment, 'system', 'scheduler', 'internal');
            app(RecordProfessionalNotifications::class)->handle($this->business, $audit);
        });

        return WhatsAppMessageDelivery::sole();
    }

    private function reactiveDeliveryForConcurrentSend(): WhatsAppMessageDelivery
    {
        $this->finish($this->start('whatsapp_inbound', ['message' => 'wamid.concurrent-send', 'type' => 'image']));

        return WhatsAppMessageDelivery::sole();
    }

    private function useRedisQueue(): string
    {
        $this->redisQueue = 'conversation-crash-test-'.Str::uuid();
        config(['queue.default' => 'redis', 'queue.connections.redis.queue' => $this->redisQueue]);

        return $this->redisQueue;
    }

    private function killWorker(int $worker): void
    {
        ['process' => $process, 'pipes' => $pipes] = $this->workers[$worker];
        $this->assertTrue(proc_terminate($process, 9));
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
        unset($this->workers[$worker]);
    }

    private function start(string $action, array $data = [], string $barrier = '', string $time = '2030-01-01 12:00:00 UTC'): int
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Illuminate\Support\Carbon::setTestNow($argv[5]);
            $pid = Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
            fwrite(STDOUT, "pid:$pid\n");
            $wait = function (string $label): void {
                fwrite(STDOUT, "$label\n");
                if (trim(fgets(STDIN)) !== 'continue') { throw new RuntimeException('Barrier failed'); }
            };
            $barrier = $argv[4];
            if ($barrier === 'insert') {
                App\Models\ConversationMessage::creating(fn () => $wait('locked'));
            }
            if ($barrier === 'after_insert') {
                App\Models\ConversationMessage::created(fn () => $wait('locked'));
            }
            if ($barrier === 'whatsapp_event') {
                App\Models\WhatsAppInboundEvent::created(fn () => $wait('locked'));
            }
            if ($barrier === 'claim') {
                App\Models\AiTurn::updating(fn () => $wait('locked'));
            }
            if ($barrier === 'registration') {
                App\Models\Conversation::updating(fn () => $wait('locked'));
            }
             if ($barrier === 'proposal') {
                 App\Models\AppointmentProposal::created(fn () => $wait('locked'));
             }
             if ($barrier === 'promotion') {
                  App\Models\AppointmentProposal::updated(fn () => $wait('locked'));
              }
            if ($barrier === 'execution') {
                App\Models\AppointmentAudit::created(fn () => $wait('locked'));
            }
            if ($barrier === 'terminal') {
                App\Models\WhatsAppMessageDelivery::updating(function (App\Models\WhatsAppMessageDelivery $delivery) use ($wait): void {
                    if ($delivery->isDirty('terminal_at')) { $wait('locked'); }
                });
            }
            try {
                $data = json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR);
                $business = App\Models\Business::findOrFail($data['business'] ?? $argv[1]);
                $sender = $data['sender'] ?? 'sender';
                $coordinator = app(App\Application\Conversation\AiTurnCoordinator::class);
                if (isset($data['max_attempts'])) {
                    config(['conversation.processing.max_attempts' => $data['max_attempts']]);
                }
                if ($data['serializable'] ?? false) {
                    Illuminate\Support\Facades\DB::statement('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL SERIALIZABLE');
                }
                if ($barrier === 'deadlock') {
                    App\Models\AppointmentAudit::creating(function () use ($data, $wait): void {
                        Illuminate\Support\Facades\DB::select('select pg_advisory_xact_lock(?)', [$data['locks'][0]]);
                        $wait('locked');
                        Illuminate\Support\Facades\DB::select('select pg_advisory_xact_lock(?)', [$data['locks'][1]]);
                    });
                }
                if (in_array($argv[2], ['sdk_process', 'queued_process', 'redis_worker'], true)) {
                    config(['ai.default' => 'openai', 'ai.providers.openai.models.text.default' => 'test-model']);
                    $app->bind(Laravel\Ai\Contracts\ConversationStore::class, fn () => throw new RuntimeException('Unexpected SDK storage'));
                    $answer = function () use ($barrier, $wait): string {
                        if (Illuminate\Support\Facades\DB::transactionLevel() !== 0) { throw new RuntimeException('Open provider transaction'); }
                        if ($barrier === 'generate') { $wait('generating'); }
                        return 'answer';
                    };
                    App\Application\Conversation\ConversationAgent::fake(($data['confirm_cancellation'] ?? false)
                        ? [new Laravel\Ai\Responses\Data\ToolCall('confirm', 'ConfirmAppointmentProposalTool', ['decision' => 'confirm']), $answer]
                        : $answer
                    )->preventStrayPrompts();
                }
                $result = match ($argv[2]) {
                    'confirm_proposal' => app(App\Application\Conversation\ConfirmAppointmentProposal::class)->handle(
                        $business, new App\Application\Conversation\AiTurnClaim(
                            $data['turn'], $data['token'], App\Models\ConversationMessage::findOrFail($data['inbound'])
                        ), true,
                    ),
                    'change_appointment' => $coordinator->withOwnership($business, new App\Application\Conversation\AiTurnClaim(
                        $data['turn'], $data['token'], App\Models\ConversationMessage::findOrFail($data['inbound'])
                    ), function () use ($data, $wait): array {
                        App\Models\Appointment::findOrFail($data['appointment'])->update(['status' => 'cancelled']);
                        $wait('locked');
                        return ['kind' => 'changed'];
                    }),
                    'prepare_proposal' => app(App\Application\Conversation\AppointmentProposals::class)->prepare(
                        $business, new App\Application\Conversation\AiTurnClaim(
                            $data['turn'], $data['token'], App\Models\ConversationMessage::findOrFail($data['inbound'])
                        ), App\Application\Conversation\AppointmentProposalPayload::fromArray(
                            App\Application\Conversation\AppointmentProposalOperation::Create, $data['payload']
                        ), App\Application\Conversation\AppointmentProposalPresentation::fromArray($data['presentation']),
                    ),
                    'active_proposal' => app(App\Application\Conversation\AppointmentProposals::class)->active(
                        $business, new App\Application\Conversation\AiTurnClaim(
                            $data['turn'], $data['token'], App\Models\ConversationMessage::findOrFail($data['inbound'])
                        ),
                    ),
                    'insert_proposal' => (function () use ($data) {
                        try {
                            return Illuminate\Support\Facades\DB::transaction(fn () => App\Models\AppointmentProposal::query()->create([
                                'conversation_id' => $data['conversation'], 'originating_turn_id' => $data['turn'],
                                'operation' => 'create', 'payload' => $data['payload'], 'presentation' => $data['presentation'],
                            ]));
                        } catch (Illuminate\Database\QueryException $exception) {
                            return ['kind' => 'sqlstate', 'code' => $exception->errorInfo[0]];
                        }
                    })(),
                    'inbound' => $coordinator->inbound($business, 'web', $sender, $data['message'], 'hello'),
                    'inbound_customer' => Tests\Fixtures\WhatsAppText::accept($business, $sender, $data['message'], 'hello'),
                    'whatsapp_inbound' => app(App\Application\WhatsApp\AcceptWhatsAppInboundMessage::class)->handle($business, [
                        'phone_number_id' => '100',
                        'sender_id' => $sender,
                        'message_id' => $data['message'],
                        'message_type' => $data['type'],
                        'content' => 'hello',
                    ]),
                    'whatsapp_status' => ['rejection' => app(App\Application\WhatsApp\RecordWhatsAppDeliveryStatus::class)->handle($data)],
                     'whatsapp_send' => (function () use ($app, $business, $data, $barrier, $wait): array {
                        $webhook = 'https://n8n.example.test/webhook/appointment-assistant/whatsapp/send';
                        config([
                            'whatsapp.outbound_url' => $webhook,
                            'whatsapp.outbound_token' => 'test-token',
                            'whatsapp.professional_notifications.enabled' => true,
                        ]);
                         if (in_array($barrier, ['delivery_claim', 'after_delivery_claim'], true)) {
                             App\Models\WhatsAppMessageDelivery::updating(function (App\Models\WhatsAppMessageDelivery $delivery) use ($barrier, $wait): void {
                                 if ($delivery->state !== App\Application\WhatsApp\WhatsAppDeliveryState::Sending) {
                                     return;
                                 }
                                 if ($barrier === 'after_delivery_claim') {
                                     Illuminate\Support\Facades\DB::afterCommit(fn () => $wait('claimed'));
                                 } else {
                                     $wait('locked');
                                 }
                             });
                         }
                         if ($barrier === 'after_delivery_send') {
                             App\Models\WhatsAppMessageDelivery::updating(function (App\Models\WhatsAppMessageDelivery $delivery) use ($wait): void {
                                 if ($delivery->state === App\Application\WhatsApp\WhatsAppDeliveryState::Accepted) {
                                     $wait('recording');
                                 }
                             });
                         }
                          if ($data['reminder'] ?? false) {
                              config([
                                  'whatsapp.customer_reminders.enabled' => true,
                                  'whatsapp.business_phone_number_map' => ['100' => $business->id],
                                  'whatsapp.professional_notifications.senders' => [],
                              ]);
                              $transport = new Tests\Fixtures\FakeWhatsAppTransport(function () use ($barrier, $wait): array {
                                  if (in_array($barrier, ['delivery_claim', 'during_delivery_send'], true)) {
                                      $wait('sending');
                                  }
                                  return [
                                      'state' => App\Application\WhatsApp\WhatsAppDeliveryState::Accepted,
                                      'provider_message_id' => 'wamid.concurrent-result',
                                  ];
                              });
                              $app->instance(App\Application\WhatsApp\WhatsAppTransport::class, $transport);
                              (new App\Jobs\SendWhatsAppMessage($data['delivery']))->handle(app(App\Application\WhatsApp\SendWhatsAppDelivery::class));
                              return ['requests' => count($transport->sent)];
                          }
                          Illuminate\Support\Facades\Http::preventStrayRequests();
                         Illuminate\Support\Facades\Http::fake([$webhook => function () use ($barrier, $data, $wait): GuzzleHttp\Promise\PromiseInterface {
                            if (Illuminate\Support\Facades\DB::transactionLevel() !== 0) {
                                throw new RuntimeException('Open transport transaction');
                            }
                            if (in_array($barrier, ['delivery_claim', 'during_delivery_send'], true)) {
                                $wait('sending');
                            }

                             return Illuminate\Support\Facades\Http::response(isset($data['error_code']) ? [
                                 'status' => 'rejected', 'provider_error_code' => $data['error_code'],
                             ] : [
                                 'status' => 'accepted', 'provider_message_id' => $data['provider_message_id'] ?? 'wamid.concurrent-result',
                            ]);
                        }]);
                        (new App\Jobs\SendWhatsAppMessage($data['delivery']))->handle(app(App\Application\WhatsApp\SendWhatsAppDelivery::class));

                         return ['requests' => Illuminate\Support\Facades\Http::recorded()->count()];
                     })(),
                     'whatsapp_reconcile' => (function () use ($barrier, $wait): array {
                         config(['whatsapp.outbound_url' => 'https://n8n.example.test/send', 'whatsapp.outbound_token' => 'test-token']);
                         Illuminate\Support\Facades\Queue::fake([App\Jobs\SendWhatsAppMessage::class]);
                         if ($barrier === 'expire_delivery') {
                             App\Models\WhatsAppMessageDelivery::updating(fn () => $wait('expiring'));
                         }
                         if ($barrier === 'dispatched_delivery') {
                             Illuminate\Support\Facades\Event::listen(
                                 App\Application\WhatsApp\WhatsAppDeliveryReady::class, fn () => $wait('dispatched')
                             );
                         }
                         app(App\Application\WhatsApp\ReconcileWhatsAppDeliveries::class)();

                         return ['queued' => Illuminate\Support\Facades\Queue::pushed(App\Jobs\SendWhatsAppMessage::class)->count()];
                     })(),
                    'claim' => $coordinator->claimNext($business, 'web', $sender),
                    'claim_finalization' => $coordinator->claimFinalizationNext($business, 'web', $sender),
                    'finalize' => (function () use ($coordinator, $business, $sender, $wait) {
                        $claim = $coordinator->claimFinalizationNext($business, 'web', $sender);
                        $wait('resolving_failure');
                        return $coordinator->terminate($business, $claim);
                    })(),
                    'claim_customer' => $coordinator->claimNext($business, 'whatsapp', $sender),
                    'register_customer' => (new App\Application\Conversation\RegisterCustomerTool(
                        $business, new App\Application\Conversation\AiTurnClaim(
                            $data['turn'], $data['token'], App\Models\ConversationMessage::findOrFail($data['inbound'])
                        ), $coordinator, new App\Application\Customer\ResolveCustomer,
                        new App\Application\Customer\RegisterCustomer, new App\Application\Conversation\ConversationHandler,
                    ))->handle(new Laravel\Ai\Tools\Request(['first_name' => 'Ana', 'last_name' => 'García'])),
                    'complete' => $coordinator->complete($business, new App\Application\Conversation\AiTurnClaim(
                        $data['turn'], $data['token'], App\Models\ConversationMessage::findOrFail($data['inbound'])
                      ), $data['content'] ?? 'answer'),
                    'fail' => $coordinator->fail($business, new App\Application\Conversation\AiTurnClaim(
                        $data['turn'], $data['token'], App\Models\ConversationMessage::findOrFail($data['inbound'])
                    )),
                    'terminate' => $coordinator->terminate($business, new App\Application\Conversation\AiTurnClaim(
                        $data['turn'], $data['token'], App\Models\ConversationMessage::findOrFail($data['inbound'])
                    )),
                    'write' => $coordinator->withOwnership($business, new App\Application\Conversation\AiTurnClaim(
                        $data['turn'], $data['token'], App\Models\ConversationMessage::findOrFail($data['inbound'])
                    ), function (App\Models\AiTurn $turn, App\Models\Conversation $conversation) use ($barrier, $wait): array {
                        if (Illuminate\Support\Facades\DB::transactionLevel() !== 1) { throw new RuntimeException('Write outside bounded transaction'); }
                        $previousCustomer = $conversation->customer_id;
                        $customer = App\Models\Customer::factory()->create();
                        $conversation->update(['customer_id' => $customer->id]);
                        if ($barrier === 'write') { $wait('locked'); }
                        return ['kind' => 'write', 'turn' => $turn->id, 'conversation' => $conversation->id, 'customer' => $customer->id, 'previous_customer' => $previousCustomer];
                    }),
                    'process' => $coordinator->processNext($business, 'web', $sender, function () use ($barrier, $wait): string {
                        if (Illuminate\Support\Facades\DB::transactionLevel() !== 0) { throw new RuntimeException('Open provider transaction'); }
                        if ($barrier === 'generate') { $wait('generating'); }
                        return 'answer';
                    }),
                    'sdk_process' => app(App\Application\Conversation\ConversationTurnProcessor::class)->processNext($business, 'web', $sender),
                    'queued_process' => (function () use ($data): array {
                        (new App\Jobs\ProcessConversationTurn($data['conversation']))->handle(
                            app(App\Application\Conversation\ConversationTurnProcessor::class),
                        );
                        App\Application\Conversation\ConversationAgent::assertNeverPrompted();
                        return ['kind' => 'job'];
                    })(),
                    'redis_worker' => (function () use ($data): array {
                        config(['queue.default' => 'redis', 'queue.connections.redis.queue' => $data['queue']]);
                        $exit = Illuminate\Support\Facades\Artisan::call('queue:work', [
                            'connection' => 'redis', '--max-jobs' => 1, '--stop-when-empty' => true,
                            '--timeout' => 240, '--tries' => 1, '--sleep' => 0,
                        ]);
                        if ($exit !== 0) { throw new RuntimeException(Illuminate\Support\Facades\Artisan::output()); }
                        App\Application\Conversation\ConversationAgent::assertNeverPrompted();
                        return ['kind' => 'job'];
                    })(),
                };
                if ($argv[2] === 'sdk_process') {
                    if ($result instanceof App\Models\ConversationMessage) {
                        App\Application\Conversation\ConversationAgent::assertPromptedTimes(1);
                        App\Application\Conversation\ConversationAgent::assertPrompted('hello');
                    } else {
                        App\Application\Conversation\ConversationAgent::assertNeverPrompted();
                    }
                }
                $output = match (true) {
                    is_array($result) => $result,
                    is_string($result) => json_decode($result, true, flags: JSON_THROW_ON_ERROR),
                    $result instanceof App\Application\Conversation\AiTurnOutcome => ['kind' => 'outcome', 'name' => $result->name],
                    $result instanceof App\Application\WhatsApp\WhatsAppInboundOutcome => ['kind' => 'outcome', 'name' => $result->name],
                    $result instanceof App\Application\Conversation\AppointmentProposalOutcome => ['kind' => 'proposal_outcome', 'name' => $result->name],
                    $result instanceof App\Models\AppointmentProposal => ['kind' => 'proposal', 'id' => $result->id],
                    $result instanceof App\Application\Conversation\AiTurnClaim => ['kind' => 'claim', 'id' => $result->turnId, 'token' => $result->token],
                    $result instanceof App\Models\AiTurn => ['kind' => 'turn', 'id' => $result->id],
                    $result instanceof App\Models\ConversationMessage => ['kind' => 'message', 'id' => $result->id],
                };
                fwrite(STDOUT, json_encode($output, JSON_THROW_ON_ERROR)."\n");
            } catch (Illuminate\Database\DeadlockException $exception) {
                if (Illuminate\Support\Facades\DB::transactionLevel() !== 0) { throw new RuntimeException('Concurrency rollback left an open transaction'); }
                fwrite(STDOUT, json_encode(['technical_error' => $exception->getPrevious()->errorInfo[0]], JSON_THROW_ON_ERROR)."\n");
            } catch (Illuminate\Database\QueryException $exception) {
                if (($exception->errorInfo[0] ?? null) !== '40001' || Illuminate\Support\Facades\DB::transactionLevel() !== 0) {
                    fwrite(STDERR, get_class($exception).': '.$exception->getMessage());
                    exit(1);
                }
                fwrite(STDOUT, json_encode(['technical_error' => $exception->errorInfo[0]], JSON_THROW_ON_ERROR)."\n");
            } catch (Throwable $exception) {
                fwrite(STDERR, get_class($exception).': '.$exception->getMessage());
                exit(1);
            }
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $code, (string) $this->business->id, $action, json_encode($data, JSON_THROW_ON_ERROR), $barrier, $time], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path(), array_merge(getenv(), ['APP_ENV' => 'testing']));
        $this->assertIsResource($process);
        stream_set_timeout($pipes[1], 15);
        $pidLine = fgets($pipes[1]);
        $this->assertMatchesRegularExpression('/^pid:\d+\n$/', $pidLine ?: '');
        $id = $this->nextWorker++;
        $this->workers[$id] = ['process' => $process, 'pipes' => $pipes, 'pid' => (int) substr($pidLine, 4)];

        return $id;
    }

    private function line(int $worker): string
    {
        return fgets($this->workers[$worker]['pipes'][1]) ?: '';
    }

    private function release(int $worker): void
    {
        fwrite($this->workers[$worker]['pipes'][0], "continue\n");
    }

    private function finish(int $worker): array
    {
        $line = $this->line($worker);
        ['process' => $process, 'pipes' => $pipes] = $this->workers[$worker];
        fclose($pipes[0]);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        unset($this->workers[$worker]);
        $this->assertSame(0, $exit, $error);
        $this->assertNotSame('', $line, 'Worker did not return before the barrier was released.');

        return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertBlocked(int $owner, int $waiter): void
    {
        $deadline = microtime(true) + 10;
        do {
            $blocked = (int) DB::selectOne('select case when ? = any(pg_blocking_pids(?)) then 1 else 0 end as blocked', [$this->workers[$owner]['pid'], $this->workers[$waiter]['pid']])->blocked === 1;
            if (! $blocked) {
                usleep(10000);
            }
        } while (! $blocked && microtime(true) < $deadline);

        $this->assertTrue($blocked, 'Expected participant-scoped lock contention.');
    }
}
