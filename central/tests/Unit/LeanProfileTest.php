<?php

namespace Tests\Unit;

use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;

/**
 * Guards the lean cPanel profile of ADR-001/002/003 and the §10.4 variable list.
 */
class LeanProfileTest extends TestCase
{
    private const ROOT = __DIR__.'/../..';

    /** Every variable from ARCHITECTURE.md §10.4. */
    private const REQUIRED_ENV = [
        'APP_KEY', 'APP_URL', 'APP_ENV', 'APP_DEBUG',
        'DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
        'SESSION_DRIVER', 'CACHE_STORE', 'QUEUE_CONNECTION',
        'WAGW_META_GRAPH_VERSION', 'WAGW_META_ACCESS_TOKEN', 'WAGW_META_APP_SECRET', 'WAGW_META_VERIFY_TOKEN',
        'WAGW_META_WABA_ID', 'WAGW_META_MESSAGING_LIMIT', 'WAGW_RUNNER_BUDGET_SECONDS', 'WAGW_POLL_INTERVAL_MS',
        'WAGW_MEDIA_MAX_BYTES', 'WAGW_ALERT_EMAIL', 'MAIL_MAILER', 'MAIL_FROM_ADDRESS',
        'WAGW_BACKUP_PASSPHRASE', 'WAGW_OFFSITE_DRIVER', 'WAGW_OFFSITE_TARGET', 'WAGW_OFFSITE_CREDENTIAL',
    ];

    private function envExample(): array
    {
        return Dotenv::parse((string) file_get_contents(self::ROOT.'/.env.example'));
    }

    public function test_env_example_lists_every_documented_variable(): void
    {
        $env = $this->envExample();
        foreach (self::REQUIRED_ENV as $key) {
            $this->assertArrayHasKey($key, $env, "$key missing from .env.example");
        }
    }

    public function test_env_example_uses_database_drivers_and_no_queue_workers(): void
    {
        $env = $this->envExample();
        $this->assertSame('database', $env['SESSION_DRIVER']);
        $this->assertSame('database', $env['CACHE_STORE']);
        $this->assertSame('sync', $env['QUEUE_CONNECTION']);
        $this->assertSame('false', $env['APP_DEBUG']);
        $this->assertSame('', $env['APP_KEY'], 'no real key may be committed');
        foreach (array_keys($env) as $key) {
            $this->assertStringStartsNotWith('REDIS_', $key, 'Redis is not available on the cPanel host');
        }
    }

    public function test_no_redis_or_realtime_packages_are_installed(): void
    {
        $lock = json_decode((string) file_get_contents(self::ROOT.'/composer.lock'), true);
        $names = array_column(array_merge($lock['packages'], $lock['packages-dev']), 'name');
        foreach (['predis/predis', 'laravel/horizon', 'laravel/reverb', 'laravel/octane', 'pusher/pusher-php-server'] as $banned) {
            $this->assertNotContains($banned, $names, "$banned must not be installed (ADR-001)");
        }
    }

    public function test_composer_pins_the_host_php_platform(): void
    {
        $composer = json_decode((string) file_get_contents(self::ROOT.'/composer.json'), true);
        $this->assertSame('8.3.0', $composer['config']['platform']['php']);
    }

    public function test_config_defaults_match_the_lean_profile(): void
    {
        $this->assertStringContainsString("env('QUEUE_CONNECTION', 'sync')", (string) file_get_contents(self::ROOT.'/config/queue.php'));
        $this->assertStringContainsString("env('CACHE_STORE', 'database')", (string) file_get_contents(self::ROOT.'/config/cache.php'));
        $logging = (string) file_get_contents(self::ROOT.'/config/logging.php');
        $this->assertStringContainsString("env('LOG_CHANNEL', 'daily')", $logging);
        $this->assertSame(2, substr_count($logging, 'RedactingTap::class'), 'single and daily channels must redact');
    }
}
