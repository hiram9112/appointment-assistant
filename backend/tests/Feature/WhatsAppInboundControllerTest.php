<?php

namespace Tests\Feature;

use App\Application\Conversation\AiTurnCoordinator;
use App\Application\Conversation\AiTurnState;
use App\Application\Conversation\ConversationAgent;
use App\Application\Conversation\ConversationTurnProcessor;
use App\Application\Conversation\ReconcileConversationTurns;
use App\Application\WhatsApp\WhatsAppDeliveryReady;
use App\Application\WhatsApp\WhatsAppDeliveryState;
use App\Jobs\ProcessConversationTurn;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiTurn;
use App\Models\Business;
use App\Models\ChannelIdentity;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\WhatsAppInboundEvent;
use App\Models\WhatsAppMessageDelivery;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RedisException;
use Tests\TestCase;

class WhatsAppInboundControllerTest extends TestCase
{
    use DatabaseMigrations;

    private const Endpoint = '/api/integrations/whatsapp/inbound';

    private const Token = 'inbound-test-token';

    private const PhoneNumberId = '00123456789012345';

    private const SenderId = 'US.13491208655302741918';

    private const SenderPhone = '0012025550100';

    protected function setUp(): void
    {
        parent::setUp();

        config(['whatsapp.inbound_token' => self::Token, 'whatsapp.business_phone_number_map' => []]);
    }

    #[DataProvider('invalidCredentials')]
    public function test_returns_401_without_valid_configured_bearer_credentials(mixed $configured, array $headers): void
    {
        $this->associateBusiness();
        Queue::fake();
        config(['whatsapp.inbound_token' => $configured]);

        $this->postJson(self::Endpoint, $this->payload(), $headers)
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer');
        $this->assertNothingAccepted();
    }

    public static function invalidCredentials(): array
    {
        return [
            'missing header' => [self::Token, []],
            'wrong token' => [self::Token, ['Authorization' => 'Bearer incorrect']],
            'wrong scheme' => [self::Token, ['Authorization' => 'Basic '.self::Token]],
            'embedded credentials' => [self::Token, ['Authorization' => 'Basic other, Bearer '.self::Token]],
            'unconfigured token' => [null, ['Authorization' => 'Bearer '.self::Token]],
            'empty token' => ['', ['Authorization' => 'Bearer ']],
            'non-string token' => [12345, ['Authorization' => 'Bearer 12345']],
        ];
    }

    #[DataProvider('invalidPayloads')]
    public function test_returns_422_without_accepting_invalid_payloads(array $overrides, string $field): void
    {
        $this->associateBusiness();
        Queue::fake();

        $this->send($overrides)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertNothingAccepted();
    }

    public static function invalidPayloads(): array
    {
        return [
            'phone number ID required' => [['phone_number_id' => ''], 'phone_number_id'],
            'phone number ID string' => [['phone_number_id' => 12345], 'phone_number_id'],
            'sender ID required even with phone' => [['sender_id' => null, 'sender_phone' => self::SenderPhone], 'sender_id'],
            'sender ID length' => [['sender_id' => str_repeat('x', 256)], 'sender_id'],
            'sender phone null' => [['sender_phone' => null], 'sender_phone'],
            'sender phone string' => [['sender_phone' => 12025550100], 'sender_phone'],
            'sender phone blank' => [['sender_phone' => ''], 'sender_phone'],
            'sender phone digits only' => [['sender_phone' => self::SenderPhone."\n"], 'sender_phone'],
            'sender phone length' => [['sender_phone' => str_repeat('1', 16)], 'sender_phone'],
            'message ID required' => [['message_id' => null], 'message_id'],
            'message ID string' => [['message_id' => 123], 'message_id'],
            'type required' => [['message_type' => null], 'message_type'],
            'unrecognized type' => [['message_type' => 'unrecognized'], 'message_type'],
            'text required' => [['content' => null], 'content'],
            'blank text' => [['content' => " \t\n "], 'content'],
            'text string' => [['content' => ['Hello']], 'content'],
            'text length' => [['content' => str_repeat('é', 4097)], 'content'],
            'unpersistable text' => [['content' => "Hello\x00there"], 'content'],
        ];
    }

    public function test_returns_422_when_required_fields_are_only_present_in_the_query_string(): void
    {
        $this->associateBusiness();
        Queue::fake();

        $this->call('POST', self::Endpoint.'?'.http_build_query($this->payload()), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.self::Token,
        ], content: '{}')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone_number_id', 'sender_id', 'message_id', 'message_type']);
        $this->assertNothingAccepted();
    }

    #[TestWith(['text'])]
    #[TestWith(['reaction'])]
    #[TestWith(['system'])]
    #[TestWith(['irrelevant'])]
    #[TestWith(['image'])]
    public function test_returns_422_for_unknown_or_invalid_business_associations(string $messageType): void
    {
        $business = $this->associateBusiness();
        config(['whatsapp.business_phone_number_map' => [
            self::PhoneNumberId => $business->id,
            'wrong-type' => (string) $business->id,
            'missing-business' => $business->id + 1,
        ]]);
        Queue::fake();

        foreach (['unknown', '123456789012345', 'wrong-type', 'missing-business'] as $phoneNumberId) {
            $this->send(['phone_number_id' => $phoneNumberId, 'message_type' => $messageType])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('phone_number_id');
        }
        $this->assertNothingAccepted();
    }

    public function test_unsupported_user_messages_receive_one_durable_reply_without_ai_or_conversation_history(): void
    {
        $business = $this->associateBusiness();
        Queue::fake();
        Event::fake([WhatsAppDeliveryReady::class]);
        ConversationAgent::fake()->preventStrayPrompts();
        $message = ['message_type' => 'image', 'content' => null, 'sender_phone' => self::SenderPhone];

        $this->send($message)->assertAccepted()->assertExactJson(['status' => 'accepted']);
        $this->travel(12)->hours();
        $this->send($message)->assertOk()->assertExactJson(['status' => 'duplicate']);

        $delivery = WhatsAppMessageDelivery::sole();
        $this->assertSame(WhatsAppDeliveryState::Pending, $delivery->state);
        $this->assertSame('Por el momento, solo puedo atender consultas mediante mensajes de texto. Por favor, escríbeme tu consulta.', $delivery->content);
        $this->assertNull($delivery->assistant_message_id);
        $this->assertNull($delivery->ai_turn_id);
        $this->assertDatabaseHas('whatsapp_inbound_events', [
            'id' => $delivery->inbound_event_id, 'business_id' => $business->id, 'inbound_message_id' => null,
            'phone_number_id' => self::PhoneNumberId, 'sender_id' => self::SenderId,
            'sender_phone' => self::SenderPhone, 'message_id' => 'wamid.test', 'message_type' => 'image',
        ]);
        $this->assertDatabaseCount('whatsapp_inbound_events', 1);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('conversation_messages', 0);
        $this->assertDatabaseCount('ai_turns', 0);
        Event::assertDispatchedOnce(WhatsAppDeliveryReady::class);
        Queue::assertNothingPushed();
        ConversationAgent::assertNeverPrompted();
    }

    #[TestWith(['text', 'image'])]
    #[TestWith(['image', 'text'])]
    #[TestWith(['image', 'audio'])]
    public function test_returns_409_if_an_accepted_identifier_is_reused_with_another_type(string $firstType, string $secondType): void
    {
        $this->associateBusiness();
        Queue::fake();
        $this->send(['message_type' => $firstType])->assertAccepted();

        $this->send(['message_type' => $secondType])->assertConflict();

        $this->assertSame($firstType, WhatsAppInboundEvent::sole()->message_type);
        $this->assertDatabaseCount('ai_turns', $firstType === 'text' ? 1 : 0);
        $this->assertDatabaseCount('whatsapp_message_deliveries', $firstType === 'text' ? 0 : 1);
    }

    public function test_preserves_duplicate_detection_and_order_for_text_accepted_before_the_ledger(): void
    {
        $business = $this->associateBusiness();
        Queue::fake();
        $legacy = app(AiTurnCoordinator::class)->inbound($business, 'whatsapp', self::SenderId, 'wamid.test', $this->payload()['content']);
        $this->send(['message_type' => 'image'])->assertConflict();
        $this->send(['message_id' => 'wamid.more-recent', 'message_type' => 'image'])->assertAccepted();

        $this->send()->assertOk()->assertExactJson(['status' => 'duplicate']);

        $legacyEvent = WhatsAppInboundEvent::query()->orderBy('id')->firstOrFail();
        $this->assertSame($legacy->inbound_message_id, $legacyEvent->id);
        $this->assertSame('wamid.test', $legacyEvent->message_id);
        $this->assertDatabaseCount('ai_turns', 1);
        Queue::assertPushedOnce(ProcessConversationTurn::class);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_returns_503_for_completed_replay_without_a_delivery_even_if_routing_exists(bool $hasRouting): void
    {
        $business = $this->associateBusiness();
        Queue::fake();
        $this->send()->assertAccepted();
        $turns = app(AiTurnCoordinator::class);
        $response = $turns->complete($business, $turns->claimNext($business, 'whatsapp', self::SenderId), 'Una respuesta previa.');
        DB::table('whatsapp_message_deliveries')->delete();
        if (! $hasRouting) {
            DB::table('whatsapp_inbound_events')->delete();
        }
        Event::fake([WhatsAppDeliveryReady::class]);

        $this->send()->assertServiceUnavailable()
            ->assertExactJson(['message' => 'WhatsApp inbound message acceptance failed.']);

        $turn = AiTurn::sole();
        $this->assertSame(AiTurnState::Completed, $turn->state);
        $this->assertSame($response->id, $turn->assistant_message_id);
        $this->assertDatabaseCount('conversation_messages', 2);
        $this->assertDatabaseCount('whatsapp_inbound_events', (int) $hasRouting);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
        Queue::assertPushedOnce(ProcessConversationTurn::class);
        Event::assertNotDispatched(WhatsAppDeliveryReady::class);
    }

    public function test_returns_503_and_rolls_back_unsupported_acceptance_if_the_reply_insert_fails(): void
    {
        $this->associateBusiness();
        Queue::fake();
        Event::fake([WhatsAppDeliveryReady::class]);
        $failInsert = true;
        WhatsAppMessageDelivery::creating(function (WhatsAppMessageDelivery $delivery) use (&$failInsert): void {
            if ($failInsert) {
                $delivery->content = null;
            }
        });

        try {
            $this->send(['message_type' => 'image'])->assertServiceUnavailable();
        } finally {
            $failInsert = false;
        }

        $this->assertNothingAccepted();
        Event::assertNotDispatched(WhatsAppDeliveryReady::class);
        $this->send(['message_type' => 'image'])->assertAccepted();
        $this->assertDatabaseCount('whatsapp_message_deliveries', 1);
    }

    public function test_returns_202_when_the_after_commit_delivery_handoff_fails(): void
    {
        $this->associateBusiness();
        Log::spy();
        $queue = $this->mock(QueueContract::class);
        Queue::shouldReceive('connection')->with(null)->once()->andReturn($queue);
        $queue->shouldReceive('push')->once()->andReturnUsing(function (SendWhatsAppMessage $job, string $data, string $queue): never {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame(WhatsAppMessageDelivery::sole()->id, $job->deliveryId);
            $this->assertSame('whatsapp-delivery', $queue);

            throw new RedisException('Connection refused');
        });

        $this->send(['message_type' => 'image'])->assertAccepted()->assertExactJson(['status' => 'accepted']);

        $delivery = WhatsAppMessageDelivery::sole();
        $this->assertSame(WhatsAppDeliveryState::Pending, $delivery->state);
        $this->assertSame(0, $delivery->attempt_count);
        Log::shouldHaveReceived('warning')->once()->with('WhatsApp delivery readiness could not be dispatched.', [
            'delivery_id' => $delivery->id, 'exception_class' => RedisException::class,
        ]);
        $this->send(['message_type' => 'image'])->assertOk()->assertExactJson(['status' => 'duplicate']);
    }

    #[TestWith(['reaction'])]
    #[TestWith(['system'])]
    #[TestWith(['irrelevant'])]
    public function test_returns_204_for_ignored_events_without_accepting_work(string $messageType): void
    {
        $this->associateBusiness();
        Queue::fake();

        $this->send(['message_type' => $messageType, 'content' => null])->assertNoContent();

        $this->assertNothingAccepted();
    }

    public function test_returns_422_for_delivery_status_events_on_the_inbound_message_endpoint(): void
    {
        $this->associateBusiness();
        Queue::fake();

        $this->send(['message_type' => 'status', 'status' => 'delivered', 'content' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['message_type' => 'The selected message type is invalid.']);

        $this->assertNothingAccepted();
    }

    public function test_returns_202_and_queues_durable_text_with_exact_opaque_ids_and_content(): void
    {
        $otherBusiness = Business::factory()->create();
        $business = $this->associateBusiness();
        Queue::fake([ProcessConversationTurn::class]);
        ConversationAgent::fake()->preventStrayPrompts();
        $sender = ' '.self::SenderId.' ';
        $content = "  ¿Hay citas mañana?\r\n ";
        $payload = [
            'sender_id' => $sender,
            'message_id' => ' wamid.test ',
            'content' => $content,
            'business_id' => $otherBusiness->id,
            'channel' => 'web',
            'sender_identity' => 'untrusted',
        ];

        $this->send($payload)->assertAccepted()->assertExactJson(['status' => 'accepted']);
        $this->send([...$payload, 'message_id' => 'wamid.test'])->assertAccepted();

        $conversation = Conversation::sole();
        $this->assertSame($business->id, $conversation->business_id);
        $this->assertSame('whatsapp', $conversation->channel);
        $this->assertSame($sender, $conversation->sender_identity);
        $this->assertSame([$content, $content], $conversation->messages()->pluck('content')->all());
        $this->assertDatabaseCount('ai_turns', 2);
        $this->assertDatabaseHas('ai_turns', ['state' => AiTurnState::Pending->value, 'attempt_count' => 0]);
        Queue::assertPushed(ProcessConversationTurn::class, 2);
        Queue::assertPushed(ProcessConversationTurn::class, ['conversationId' => $conversation->id]);
        ConversationAgent::assertNeverPrompted();
    }

    #[TestWith([null])]
    #[TestWith([self::SenderPhone])]
    public function test_duplicates_across_expiration_do_not_change_routing_or_create_new_work(?string $senderPhone): void
    {
        $this->travelTo('2030-01-01 12:00:00 UTC');
        config(['conversation.inactivity_seconds' => 60]);
        $this->associateBusiness();
        Queue::fake([ProcessConversationTurn::class]);
        $this->send($senderPhone === null ? [] : ['sender_phone' => $senderPhone])->assertAccepted();
        $original = Conversation::sole();

        $this->travel(60)->seconds();
        $this->send()->assertOk()->assertExactJson(['status' => 'duplicate']);
        $this->send(['sender_phone' => '12025550101'])->assertOk()->assertExactJson(['status' => 'duplicate']);
        $this->send(['content' => $this->payload()['content'].' '])->assertConflict();

        $this->assertDatabaseCount('conversations', 1);
        $this->assertDatabaseCount('conversation_messages', 1);
        $this->assertDatabaseCount('ai_turns', 1);
        $this->assertSame($senderPhone, WhatsAppInboundEvent::sole()->sender_phone);
        $this->assertTrue($original->last_activity_at->equalTo($original->fresh()->last_activity_at));
        Queue::assertPushedOnce(ProcessConversationTurn::class);
    }

    #[TestWith([self::SenderPhone])]
    #[TestWith(['12025550102'])]
    public function test_queued_processing_uses_only_the_trusted_sender_to_resolve_customers(string $returningPhone): void
    {
        $this->associateBusiness();
        $identity = ChannelIdentity::factory()->for(Customer::factory()->state(['phone' => self::SenderPhone]))
            ->create(['external_id' => self::SenderId]);
        Queue::fake([ProcessConversationTurn::class]);
        ConversationAgent::fake(['Reply to a returning Customer', 'Reply to a new Contact'])->preventStrayPrompts();
        $unregistered = 'US.20000000000000000000';

        $this->send(['sender_phone' => $returningPhone])->assertAccepted();
        $this->send([
            'sender_id' => $unregistered,
            'sender_phone' => self::SenderPhone,
            'message_id' => 'wamid.contact',
            'customer_id' => $identity->customer_id,
            'phone' => $identity->customer->phone,
            'profile_name' => $identity->customer->first_name,
        ])->assertAccepted();

        $jobs = Queue::pushed(ProcessConversationTurn::class);
        $this->assertCount(2, $jobs);
        foreach ($jobs as $job) {
            $job->handle(app(ConversationTurnProcessor::class));
        }

        $this->assertDatabaseHas('conversations', ['sender_identity' => self::SenderId, 'customer_id' => $identity->customer_id]);
        $this->assertDatabaseHas('conversations', ['sender_identity' => $unregistered, 'customer_id' => null]);
        $this->assertDatabaseCount('customers', 1);
        $this->assertSame(self::SenderPhone, $identity->customer->fresh()->phone);
        $this->assertDatabaseCount('channel_identities', 1);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 2);
        ConversationAgent::assertPromptedTimes(2);
    }

    public function test_returns_503_and_rolls_back_when_turn_persistence_fails(): void
    {
        $this->associateBusiness();
        Queue::fake();
        Log::spy();
        AiTurn::creating(function (AiTurn $turn): void {
            $turn->inbound_message_id = null;
        });

        $this->send()->assertServiceUnavailable()
            ->assertExactJson(['message' => 'WhatsApp inbound message acceptance failed.']);
        $this->assertNothingAccepted();
        Log::shouldHaveReceived('error')->once()->with('WhatsApp inbound message acceptance failed.', [
            'exception_class' => QueryException::class,
        ]);
    }

    public function test_returns_202_on_dispatch_failure_and_leaves_the_turn_for_reconciliation(): void
    {
        $this->associateBusiness();
        Queue::shouldReceive('push')->once()->withArgs(fn (ProcessConversationTurn $job): bool => DB::transactionLevel() === 0
            && $job->conversationId === Conversation::sole()->id)
            ->andThrow(new RedisException('Simulated lost dispatch'));

        $this->send()->assertAccepted()->assertExactJson(['status' => 'accepted']);

        $turn = AiTurn::sole();
        $this->assertSame(AiTurnState::Pending, $turn->state);
        $this->assertSame(0, $turn->attempt_count);
        Queue::fake([ProcessConversationTurn::class]);
        $this->send()->assertOk()->assertExactJson(['status' => 'duplicate']);
        Queue::assertNothingPushed();
        app(ReconcileConversationTurns::class)();
        Queue::assertPushedOnce(ProcessConversationTurn::class);
        Queue::assertPushed(ProcessConversationTurn::class, ['conversationId' => $turn->inboundMessage->conversation_id]);
    }

    private function send(array $overrides = []): TestResponse
    {
        return $this->postJson(self::Endpoint, $this->payload($overrides), ['Authorization' => 'Bearer '.self::Token]);
    }

    private function payload(array $overrides = []): array
    {
        return [
            'phone_number_id' => self::PhoneNumberId,
            'sender_id' => self::SenderId,
            'message_id' => 'wamid.test',
            'message_type' => 'text',
            'content' => '¿Hay citas mañana?',
            ...$overrides,
        ];
    }

    private function associateBusiness(): Business
    {
        $business = Business::factory()->create();
        config(['whatsapp.business_phone_number_map' => [self::PhoneNumberId => $business->id]]);

        return $business;
    }

    private function assertNothingAccepted(): void
    {
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('conversation_messages', 0);
        $this->assertDatabaseCount('ai_turns', 0);
        $this->assertDatabaseCount('whatsapp_inbound_events', 0);
        $this->assertDatabaseCount('whatsapp_message_deliveries', 0);
        Queue::assertNothingPushed();
    }
}
