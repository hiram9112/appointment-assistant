<?php

namespace Tests\Feature;

use App\Application\Conversation\ConversationHandler;
use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ConversationConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('races')]
    public function test_concurrent_deliveries_are_serialized(bool $existing, bool $duplicate, bool $viaWebhook = false): void
    {
        $default = DB::getDefaultConnection();
        config(['database.connections.conversation_race' => config("database.connections.$default")]);
        DB::setDefaultConnection('conversation_race');
        $business = Business::factory()->create();
        if ($existing) {
            (new ConversationHandler)->inbound($business, 'web', 'sender', 'initial', 'initial');
        }
        DB::setDefaultConnection($default);

        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $pid = Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
            fwrite(STDOUT, "pid:$pid\n");
            if ($argv[3] === 'first') {
                App\Models\ConversationMessage::creating(function (): void {
                    fwrite(STDOUT, "locked\n");
                    if (trim(fgets(STDIN)) !== 'commit') { throw new RuntimeException('Barrier failed'); }
                });
            }
            try {
                if ($argv[4] === 'webhook') {
                    $queue = Illuminate\Support\Facades\Queue::fake([App\Jobs\ProcessConversationTurn::class]);
                    $request = Illuminate\Http\Request::create('/api/integrations/whatsapp/inbound', 'POST', server: [
                        'CONTENT_TYPE' => 'application/json',
                        'HTTP_AUTHORIZATION' => 'Bearer test-webhook-token',
                    ], content: json_encode([
                        'phone_number_id' => '123456789012345',
                        'sender_id' => 'sender',
                        'message_id' => $argv[2],
                        'message_type' => 'text',
                        'content' => 'same',
                    ], JSON_THROW_ON_ERROR));
                    $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
                    $status = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['status'] ?? 'error';
                    $jobs = $queue->pushed(App\Jobs\ProcessConversationTurn::class)->count();
                    fwrite(STDOUT, "{$response->getStatusCode()}:$status:$jobs\n");
                    exit;
                }
                $business = App\Models\Business::findOrFail($argv[1]);
                $message = (new App\Application\Conversation\ConversationHandler)->inbound($business, 'web', 'sender', $argv[2], 'same');
                fwrite(STDOUT, "message:$message->id\n");
            } catch (Throwable $e) {
                fwrite(STDERR, get_class($e).': '.$e->getMessage());
                exit(1);
            }
            PHP;
        $workers = [];
        try {
            $environment = array_merge(getenv(), [
                'APP_ENV' => 'testing',
                'N8N_TO_LARAVEL_TOKEN' => 'test-webhook-token',
                'WHATSAPP_BUSINESS_PHONE_NUMBER_MAP' => json_encode(['123456789012345' => $business->id], JSON_THROW_ON_ERROR),
            ]);
            foreach (['first', 'second'] as $index => $name) {
                $id = $index === 0 || $duplicate ? 'first' : 'second';
                $command = [PHP_BINARY, '-r', $code, (string) $business->id, $id, $name, $viaWebhook ? 'webhook' : 'direct'];
                $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path(), $environment);
                $this->assertIsResource($process);
                $workers[] = [$process, $pipes];
                stream_set_timeout($pipes[1], 15);
                $line = fgets($pipes[1]);
                $this->assertMatchesRegularExpression('/^pid:\d+\n$/', $line ?: '');
                $pids[] = (int) substr($line, 4);
                if ($index === 0) {
                    $this->assertSame("locked\n", fgets($pipes[1]));
                }
            }
            $deadline = microtime(true) + 10;
            do {
                $blocked = (int) DB::connection('conversation_race')->selectOne('select case when ? = any(pg_blocking_pids(?)) then 1 else 0 end as blocked', [$pids[0], $pids[1]])->blocked === 1;
                if (! $blocked) {
                    usleep(10000);
                }
            } while (! $blocked && microtime(true) < $deadline);
            $this->assertTrue($blocked, 'Second delivery did not wait for the participant lock.');
            fwrite($workers[0][1][0], "commit\n");
            $results = [];
            foreach ($workers as $index => [$process, $pipes]) {
                $results[] = fgets($pipes[1]);
                fclose($pipes[0]);
                fclose($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[2]);
                $exit = proc_close($process);
                unset($workers[$index]);
                $this->assertSame(0, $exit, $error);
            }
            $db = DB::connection('conversation_race');
            $conversations = $db->table('conversations')->where('business_id', $business->id)->pluck('id');
            $this->assertCount(1, $conversations);
            $messages = $db->table('conversation_messages')->whereIn('conversation_id', $conversations)->pluck('id');
            $this->assertCount(($existing ? 1 : 0) + ($duplicate ? 1 : 2), $messages);
            if ($viaWebhook) {
                $this->assertSame(["202:accepted:1\n", "200:duplicate:0\n"], $results);
                $this->assertSame(1, $db->table('ai_turns')->whereIn('inbound_message_id', $messages)->count());
                $this->assertSame(1, $db->table('whatsapp_inbound_events')->whereIn('inbound_message_id', $messages)->count());
            } else {
                foreach ($results as $line) {
                    $this->assertMatchesRegularExpression('/^message:\d+\n$/', $line ?: '');
                }
                $this->assertSame($duplicate, $results[0] === $results[1]);
            }
        } finally {
            foreach ($workers as [$process, $pipes]) {
                proc_terminate($process);
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_close($process);
            }
            $db = DB::connection('conversation_race');
            $ids = $db->table('conversations')->where('business_id', $business->id)->pluck('id');
            if ($viaWebhook) {
                $messages = $db->table('conversation_messages')->whereIn('conversation_id', $ids)->pluck('id');
                $db->table('whatsapp_inbound_events')->whereIn('inbound_message_id', $messages)->delete();
                $db->table('ai_turns')->whereIn('inbound_message_id', $messages)->delete();
            }
            $db->table('conversation_messages')->whereIn('conversation_id', $ids)->delete();
            $db->table('conversations')->whereIn('id', $ids)->delete();
            $db->table('businesses')->where('id', $business->id)->delete();
            DB::purge('conversation_race');
        }
    }

    public static function races(): array
    {
        return [
            'first distinct' => [false, false],
            'existing distinct' => [true, false],
            'duplicates' => [false, true],
            'WhatsApp webhook duplicates' => [false, true, true],
        ];
    }
}
