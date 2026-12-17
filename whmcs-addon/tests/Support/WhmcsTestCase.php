<?php

declare(strict_types=1);

namespace Wagw\Tests\Support;

use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\TestCase;

/**
 * Fresh in-memory SQLite "WHMCS database" per test, plus a fake HTTP transport (no network).
 */
abstract class WhmcsTestCase extends TestCase
{
    public const INSTALLATION_ID = '01JF0000000000000000000000';

    public const SECRET = 'abababababababababababababababababababababababababababababababab';

    /** @var list<array{method:string, url:string, headers:list<string>, body:string, connect_timeout:int, timeout:int}> */
    protected array $requests = [];

    /** @var list<array{status:int, body:string, headers?:array<string,string>, error?:?string}> */
    protected array $responses = [];

    protected function setUp(): void
    {
        parent::setUp();
        $capsule = new Manager();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $this->requests = [];
        $this->responses = [];
    }

    /** @return array<string, string> */
    protected function validVars(array $overrides = []): array
    {
        return array_merge([
            'central_url' => 'https://messages.example.com',
            'installation_id' => self::INSTALLATION_ID,
            'signing_secret' => self::SECRET,
            'sso_secret' => '',
            'capture_enabled' => 'on',
            'whatsapp_number_field_id' => '',
            'whatsapp_consent_field_id' => '',
            'payment_failed_templates' => '',
            'domain_reminder_templates' => '',
            'dispatch_batch_size' => '50',
            'modulelink' => 'addonmodules.php?module=wagw',
            'version' => '0.1.0',
        ], $overrides);
    }

    /** Queue a JSON response for the fake transport. */
    protected function queueJson(int $status, array $json, array $headers = []): void
    {
        $this->responses[] = ['status' => $status, 'body' => json_encode($json), 'headers' => $headers];
    }

    protected function queueNetworkError(string $error): void
    {
        $this->responses[] = ['status' => 0, 'body' => '', 'error' => $error];
    }

    protected function transport(): callable
    {
        return function (string $method, string $url, array $headers, string $body, int $connectTimeout, int $timeout): array {
            $this->requests[] = [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => $body,
                'connect_timeout' => $connectTimeout,
                'timeout' => $timeout,
            ];
            if ($this->responses === []) {
                return ['status' => 0, 'body' => '', 'error' => 'no fake response queued'];
            }

            return array_shift($this->responses);
        };
    }

    /** @return array<string, string> */
    protected static function headerMap(array $headers): array
    {
        $map = [];
        foreach ($headers as $line) {
            [$k, $v] = explode(':', $line, 2);
            $map[$k] = trim($v);
        }

        return $map;
    }
}
