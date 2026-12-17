<?php

declare(strict_types=1);

namespace Wagw\Tests;

use Wagw\Tests\Support\WhmcsTestCase;
use WHMCS\Module\Addon\Wagw\Admin\AdminPage;
use WHMCS\Module\Addon\Wagw\Outbox\Outbox;

require_once __DIR__.'/../modules/addons/wagw/wagw.php';

final class AdminPageTest extends WhmcsTestCase
{
    private const NOW = 1781600000;

    protected function setUp(): void
    {
        parent::setUp();
        Outbox::ensureSchema();
    }

    private function clock(): callable
    {
        return static fn (): int => self::NOW;
    }

    private function queueStats(array $overrides = []): void
    {
        $this->queueJson(200, array_merge([
            'ok' => true,
            'unread_conversations' => 3,
            'unread_messages' => 9,
            'unmatched_conversations' => 2,
            'unmatched_unread_conversations' => 1,
            'inbox_url' => 'https://messages.example.com/inbox',
            'server_time' => self::NOW,
        ], $overrides));
    }

    private function queueStatus(int $skew, bool $warning = false, string $name = 'Main WHMCS'): void
    {
        $this->queueJson(200, [
            'ok' => true,
            'api_version' => 'v1',
            'installation' => ['public_id' => self::INSTALLATION_ID, 'name' => $name, 'status' => 'active'],
            'server_time' => self::NOW - $skew,
            'server_time_iso' => gmdate('Y-m-d\TH:i:s\Z', self::NOW - $skew),
            'client_time' => self::NOW,
            'clock_skew_seconds' => $skew,
            'clock_skew_max_seconds' => 300,
            'clock_skew_warning' => $warning,
        ]);
    }

    public function test_test_connection_shows_installation_name_and_clock_skew(): void
    {
        $this->queueStatus(4);
        $this->queueStats();

        $html = AdminPage::render($this->validVars(), ['action' => 'test'], $this->transport(), $this->clock());

        $this->assertSame('https://messages.example.com/api/v1/status', $this->requests[0]['url']);
        $this->assertStringContainsString('Connection OK', $html);
        $this->assertStringContainsString('<strong id="wagw-installation-name">Main WHMCS</strong>', $html);
        $this->assertStringContainsString('<span id="wagw-clock-skew">4 s</span>', $html);
        $this->assertStringContainsString('alert-success', $html);
        $this->assertSame('Connection test: ok', Outbox::logPage()['rows'][0]['message']);
    }

    public function test_large_skew_is_a_warning(): void
    {
        $this->queueStatus(-120, true);
        $this->queueStats();

        $view = AdminPage::build($this->validVars(), ['action' => 'test'], $this->transport(), $this->clock());

        $this->assertTrue($view['test']['ok']);
        $this->assertSame(-120, $view['test']['clock_skew_seconds']);
        $this->assertStringContainsString('120 s (WHMCS behind)', $view['test']['detail']);
        $this->assertStringContainsString('Check NTP', $view['test']['detail']);
        $this->assertStringContainsString('alert-warning', AdminPage::renderTemplate($view));
    }

    public function test_stale_timestamp_error_reports_the_skew(): void
    {
        $this->queueJson(401, ['error' => ['code' => 'stale_timestamp', 'message' => 'Timestamp outside the allowed window.', 'request_id' => '01REQ', 'server_time' => self::NOW - 400]]);
        $this->queueStats();

        $view = AdminPage::build($this->validVars(), ['action' => 'test'], $this->transport(), $this->clock());

        $this->assertFalse($view['test']['ok']);
        $this->assertSame('Clock skew too large', $view['test']['title']);
        $this->assertSame(400, $view['test']['clock_skew_seconds']);
        $this->assertStringContainsString('400 s (WHMCS ahead)', $view['test']['detail']);
        $this->assertStringContainsString('01REQ', $view['test']['detail']);
    }

    /** @return array<string, array{int, string, string}> */
    public static function errorCases(): array
    {
        return [
            'bad secret' => [401, 'invalid_signature', 'Signature rejected'],
            'unknown id' => [401, 'unknown_installation', 'Unknown installation ID'],
            'disabled' => [403, 'installation_disabled', 'Installation disabled'],
            'throttled' => [429, 'throttled', 'Rate limited'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('errorCases')]
    public function test_central_errors_are_explained(int $status, string $code, string $title): void
    {
        $this->queueJson($status, ['error' => ['code' => $code, 'message' => 'x', 'request_id' => '01REQ']]);
        $this->queueStats();

        $html = AdminPage::render($this->validVars(), ['action' => 'test'], $this->transport(), $this->clock());

        $this->assertStringContainsString('alert-danger" id="wagw-test-result"', $html);
        $this->assertStringContainsString($title, $html);
        $this->assertSame('warning', Outbox::logPage()['rows'][0]['level']);
    }

    public function test_network_failure_is_a_clear_error(): void
    {
        $this->queueNetworkError('Could not resolve host: messages.example.com');
        $this->queueNetworkError('Could not resolve host: messages.example.com');

        $view = AdminPage::build($this->validVars(), ['action' => 'test'], $this->transport(), $this->clock());

        $this->assertSame('Could not reach the central app', $view['test']['title']);
        $this->assertStringContainsString('Could not resolve host', $view['test']['detail']);
        $this->assertFalse($view['stats']['ok']);
        $this->assertSame('network_error', $view['stats']['error']);
    }

    public function test_a_2xx_answer_that_is_not_central_is_a_clear_error(): void
    {
        $this->queueJson(200, ['hello' => 'world']);
        $this->queueStats();

        $view = AdminPage::build($this->validVars(), ['action' => 'test'], $this->transport(), $this->clock());

        $this->assertFalse($view['test']['ok']);
        $this->assertSame('invalid_response', $view['test']['code']);
        $this->assertSame('Unexpected response', $view['test']['title']);
        $this->assertStringContainsString('Check the Central URL', $view['test']['detail']);
    }

    public function test_invalid_configuration_blocks_the_test_and_makes_no_request(): void
    {
        $html = AdminPage::render($this->validVars(['central_url' => 'http://insecure.example.com']), ['action' => 'test'], $this->transport(), $this->clock());

        $this->assertSame([], $this->requests);
        $this->assertStringContainsString('Fix the configuration first', $html);
        $this->assertStringContainsString('Central URL must use https://.', $html);
        $this->assertStringContainsString('id="wagw-config-errors"', $html);
    }

    public function test_unread_count_and_open_inbox_are_shown(): void
    {
        $this->queueStats();

        $html = AdminPage::render($this->validVars(), [], $this->transport(), $this->clock());

        $this->assertCount(1, $this->requests);
        $this->assertSame('https://messages.example.com/api/v1/stats', $this->requests[0]['url']);
        $this->assertStringContainsString('id="wagw-unread-count">3</span>', $html);
        $this->assertStringContainsString('(9 messages)', $html);
        $this->assertStringContainsString('2 unmatched conversations', $html);
        $this->assertStringContainsString('id="wagw-open-inbox" href="https://messages.example.com/inbox"', $html);
    }

    public function test_inbox_url_on_another_host_falls_back_to_the_configured_central(): void
    {
        $this->queueStats(['inbox_url' => 'https://evil.example.net/inbox']);

        $view = AdminPage::build($this->validVars(), [], $this->transport(), $this->clock());

        $this->assertSame('https://messages.example.com/inbox', $view['stats']['inbox_url']);
    }

    public function test_log_viewer_is_paginated(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            Outbox::log('info', "entry {$i}");
        }
        $this->queueStats();
        $this->queueStats();

        $page1 = AdminPage::render($this->validVars(), [], $this->transport(), $this->clock());
        $page2 = AdminPage::render($this->validVars(), ['page' => '2'], $this->transport(), $this->clock());

        $this->assertStringContainsString('Page 1 of 2', $page1);
        $this->assertStringContainsString('addonmodules.php?module=wagw&amp;page=2', $page1);
        $this->assertStringContainsString('<td>entry 30</td>', $page1);
        $this->assertStringNotContainsString('<td>entry 5</td>', $page1);
        $this->assertStringContainsString('Page 2 of 2', $page2);
        $this->assertStringContainsString('<td>entry 5</td>', $page2);
        $this->assertStringContainsString('&laquo; Newer', $page2);
    }

    public function test_output_is_escaped_and_never_contains_the_secret(): void
    {
        $this->queueStatus(0, false, '<script>alert(1)</script>');
        $this->queueStats();
        Outbox::log('info', '<b>tag</b>');

        $html = AdminPage::render($this->validVars(), ['action' => 'test'], $this->transport(), $this->clock());

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;tag&lt;/b&gt;', $html);
        $this->assertStringNotContainsString(self::SECRET, $html);
    }

    public function test_outbox_figures_flag_stale_pending_events(): void
    {
        Outbox::record('old', 'invoice.created', [], new \DateTimeImmutable('-2 days', new \DateTimeZone('UTC')));
        Outbox::record('new', 'invoice.created', []);
        $this->queueStats();

        $html = AdminPage::render($this->validVars(), [], $this->transport(), $this->clock());

        $this->assertStringContainsString('id="wagw-outbox-pending">2</strong>', $html);
        $this->assertStringContainsString('1 events pending for more than 24 hours', $html);
    }

    public function test_wagw_output_echoes_the_page_and_shows_missing_tables(): void
    {
        $_GET = [];
        \WHMCS\Database\Capsule::schema()->drop('mod_wagw_outbox');

        ob_start();
        wagw_output($this->validVars(['signing_secret' => '']));   // invalid config: no HTTP request is made
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('Signing secret is required.', $html);
        $this->assertStringContainsString('The addon tables are missing', $html);
    }
}
