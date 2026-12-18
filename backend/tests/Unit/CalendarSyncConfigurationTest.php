<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class CalendarSyncConfigurationTest extends TestCase
{
    private const array Defaults = [
        'enabled' => false,
        'outbound_url' => '',
        'outbound_token' => '',
        'max_attempts' => 3,
        'retry_delays_seconds' => [30, 120],
        'reconciliation_batch_size' => 100,
        'claim_seconds' => 300,
    ];

    private const string Webhook = 'https://n8n.example.test/webhook/calendar';

    private const string Token = 'test-calendar-token';

    public function test_calendar_sync_is_disabled_by_default(): void
    {
        $this->assertSame(self::Defaults, $this->loadConfiguration());
    }

    public function test_explicit_opt_in_with_valid_settings_enables_calendar_sync(): void
    {
        $config = $this->loadConfiguration($this->connectionSettings() + [
            'CALENDAR_SYNC_MAX_ATTEMPTS' => '4',
            'CALENDAR_SYNC_RETRY_DELAYS_SECONDS' => '15, 60, 120',
            'CALENDAR_SYNC_RECONCILIATION_BATCH_SIZE' => '50',
            'CALENDAR_SYNC_CLAIM_SECONDS' => '360',
        ]);

        $this->assertSame([
            'enabled' => true,
            'outbound_url' => self::Webhook,
            'outbound_token' => self::Token,
            'max_attempts' => 4,
            'retry_delays_seconds' => [15, 60, 120],
            'reconciliation_batch_size' => 50,
            'claim_seconds' => 360,
        ], $config);
    }

    #[TestWith(['GOOGLE_CALENDAR_SYNC_ENABLED', 'false'])]
    #[TestWith(['GOOGLE_CALENDAR_SYNC_ENABLED', 'yes'])]
    #[TestWith(['N8N_GOOGLE_CALENDAR_SYNC_URL', null])]
    #[TestWith(['N8N_GOOGLE_CALENDAR_SYNC_URL', 'not-a-url'])]
    #[TestWith(['N8N_GOOGLE_CALENDAR_SYNC_URL', 'http://n8n.example.test/calendar'])]
    #[TestWith(['N8N_GOOGLE_CALENDAR_SYNC_URL', 'https://user@n8n.example.test/calendar'])]
    #[TestWith(['N8N_GOOGLE_CALENDAR_SYNC_URL', 'https://n8n.example.test/calendar#fragment'])]
    #[TestWith(['LARAVEL_TO_N8N_CALENDAR_TOKEN', null])]
    #[TestWith(['LARAVEL_TO_N8N_CALENDAR_TOKEN', ''])]
    #[TestWith(['LARAVEL_TO_N8N_CALENDAR_TOKEN', ' token'])]
    public function test_invalid_or_incomplete_connection_settings_keep_sync_disabled(string $key, ?string $value): void
    {
        $config = $this->loadConfiguration([$key => $value] + $this->connectionSettings());

        $this->assertFalse($config['enabled']);
    }

    #[TestWith(['0', '10,0', '-1', 'true'])]
    #[TestWith(['true', '10,,120', 'abc', '300.5'])]
    #[TestWith(['-1', 'abc,120', 'false', ''])]
    public function test_invalid_operational_settings_fall_back_to_defaults(
        string $attempts, string $delays, string $batch, string $claim,
    ): void {
        $config = $this->loadConfiguration([
            'CALENDAR_SYNC_MAX_ATTEMPTS' => $attempts,
            'CALENDAR_SYNC_RETRY_DELAYS_SECONDS' => $delays,
            'CALENDAR_SYNC_RECONCILIATION_BATCH_SIZE' => $batch,
            'CALENDAR_SYNC_CLAIM_SECONDS' => $claim,
        ]);

        $this->assertSame(self::Defaults, $config);
    }

    /**
     * @param  array<string, ?string>  $overrides
     */
    private function loadConfiguration(array $overrides = []): array
    {
        foreach ($overrides + [
            'GOOGLE_CALENDAR_SYNC_ENABLED' => null,
            'N8N_GOOGLE_CALENDAR_SYNC_URL' => null,
            'LARAVEL_TO_N8N_CALENDAR_TOKEN' => null,
            'CALENDAR_SYNC_MAX_ATTEMPTS' => null,
            'CALENDAR_SYNC_RETRY_DELAYS_SECONDS' => null,
            'CALENDAR_SYNC_RECONCILIATION_BATCH_SIZE' => null,
            'CALENDAR_SYNC_CLAIM_SECONDS' => null,
        ] as $key => $value) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($value === null ? $key : $key.'='.$value);
        }

        return require __DIR__.'/../../config/calendar_sync.php';
    }

    private function connectionSettings(): array
    {
        return [
            'GOOGLE_CALENDAR_SYNC_ENABLED' => 'true',
            'N8N_GOOGLE_CALENDAR_SYNC_URL' => self::Webhook,
            'LARAVEL_TO_N8N_CALENDAR_TOKEN' => self::Token,
        ];
    }
}
