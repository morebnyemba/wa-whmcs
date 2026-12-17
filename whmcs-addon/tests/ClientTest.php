<?php

declare(strict_types=1);

namespace Wagw\Tests;

use InvalidArgumentException;
use Wagw\Tests\Support\WhmcsTestCase;
use WHMCS\Module\Addon\Wagw\Dispatch\Client;
use WHMCS\Module\Addon\Wagw\Dispatch\Response;

final class ClientTest extends WhmcsTestCase
{
    private const NONCE = '0123456789abcdef0123456789abcdef';

    /** Vectors produced by central App\Domain\Integrations\HmacSigner::sign() with the same inputs. */
    public function test_signature_matches_central_hmac_signer_vectors(): void
    {
        $this->assertSame(
            '5a7969ca680a7469fce255bd69696bdcb3229e3b0ba8d26ecfa497a74f32e156',
            Client::sign(self::SECRET, '1700000000', self::NONCE, 'post', '/api/v1/events', '{"events":[]}'),
        );
        $this->assertSame(
            '024499c111be077d518dc314962e9d5d67695fe66c96d358ec912eb7562fedfe',
            Client::sign(self::SECRET, '1700000000', self::NONCE, 'GET', '/api/v1/status', ''),
        );
        $this->assertSame(
            "1700000000\n".self::NONCE."\nGET\n/api/v1/status\n".hash('sha256', ''),
            Client::canonical('1700000000', self::NONCE, 'get', 'api/v1/status?x=1', ''),
        );
    }

    public function test_requests_are_signed_with_timeouts_and_the_exact_body(): void
    {
        $client = new Client('https://messages.example.com/', self::INSTALLATION_ID, self::SECRET, $this->transport(), static fn (): int => 1700000000);
        $this->queueJson(200, ['ok' => true, 'server_time' => 1700000000]);

        $response = $client->heartbeat('0.1.0', 7);

        $this->assertTrue($response->ok());
        $req = $this->requests[0];
        $this->assertSame('POST', $req['method']);
        $this->assertSame('https://messages.example.com/api/v1/heartbeat', $req['url']);
        $this->assertSame(5, $req['connect_timeout']);
        $this->assertSame(15, $req['timeout']);
        $this->assertSame('{"addon_version":"0.1.0","outbox_backlog":7}', $req['body']);

        $h = self::headerMap($req['headers']);
        $this->assertSame(self::INSTALLATION_ID, $h['X-WAGW-Installation']);
        $this->assertSame('1700000000', $h['X-WAGW-Timestamp']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $h['X-WAGW-Nonce']);
        $this->assertSame(Client::sign(self::SECRET, '1700000000', $h['X-WAGW-Nonce'], 'POST', '/api/v1/heartbeat', $req['body']), $h['X-WAGW-Signature']);
        $this->assertSame('application/json', $h['Content-Type']);
    }

    public function test_each_request_uses_a_fresh_nonce(): void
    {
        $client = new Client('https://messages.example.com', self::INSTALLATION_ID, self::SECRET, $this->transport());
        $this->queueJson(200, ['ok' => true]);
        $this->queueJson(200, ['ok' => true]);

        $client->status();
        $client->stats();

        $n1 = self::headerMap($this->requests[0]['headers'])['X-WAGW-Nonce'];
        $n2 = self::headerMap($this->requests[1]['headers'])['X-WAGW-Nonce'];
        $this->assertNotSame($n1, $n2);
        $this->assertSame('', $this->requests[0]['body']);
        $this->assertSame('https://messages.example.com/api/v1/stats', $this->requests[1]['url']);
    }

    public function test_plain_http_central_url_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Client('http://messages.example.com', self::INSTALLATION_ID, self::SECRET, $this->transport());
    }

    public function test_response_error_classification(): void
    {
        $net = new Response(0, '', [], 'Could not resolve host');
        $this->assertSame('network_error', $net->errorCode());
        $this->assertTrue($net->isRetryable());

        $central = new Response(401, '{"error":{"code":"invalid_signature","message":"bad","request_id":"01ABC"}}');
        $this->assertSame('invalid_signature', $central->errorCode());
        $this->assertSame('01ABC', $central->requestId());
        $this->assertFalse($central->isRetryable());

        $throttled = new Response(429, '{"error":{"code":"throttled","message":"slow down"}}', ['retry-after' => '30']);
        $this->assertTrue($throttled->isRetryable());
        $this->assertSame(30, $throttled->retryAfterSeconds());

        $this->assertSame('http_502', (new Response(502, '<html>bad gateway</html>'))->errorCode());
        $this->assertSame('invalid_response', (new Response(200, 'not json'))->errorCode());
        $this->assertNull((new Response(200, '{"ok":true}'))->errorCode());
    }

    public function test_a_hosting_challenge_page_is_recognised_and_explained(): void
    {
        $page = new Response(200, '<!DOCTYPE html><html><head><title>One moment, please...</title></head><body>verifying</body></html>');
        $this->assertFalse($page->ok());
        $this->assertSame('invalid_response', $page->errorCode());
        $this->assertSame('One moment, please...', $page->interceptedBy());
        $this->assertStringContainsString('answered instead of the central app', (string) $page->errorMessage());
        $this->assertStringContainsString('/api/v1/', (string) $page->errorMessage());

        $explained = \WHMCS\Module\Addon\Wagw\Admin\AdminPage::explainError($page);
        $this->assertSame("Blocked by the dashboard's hosting", $explained['title']);
        $this->assertStringContainsString('One moment, please...', $explained['detail']);

        $this->assertNull((new Response(200, '{"ok":true}'))->interceptedBy());
        $this->assertNull((new Response(200, 'not json'))->interceptedBy());
        $this->assertSame('central error', (new Response(401, '{"error":{"code":"x","message":"central error"}}'))->errorMessage());
    }
}
