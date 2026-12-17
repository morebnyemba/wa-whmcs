<?php

namespace Tests\Feature;

use App\Domain\WhatsApp\CloudApiGateway;
use App\Domain\WhatsApp\ErrorClassifier;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\GatewayException;
use App\Domain\WhatsApp\WhatsAppGateway;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\MetaFixtures;
use Tests\TestCase;

class CloudApiGatewayTest extends TestCase
{
    use MetaFixtures;

    private const PHONE_ID = '109876543210987';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    // ---- version pinning -------------------------------------------------------------------

    public function test_graph_version_comes_from_env_config_and_is_in_every_url(): void
    {
        config(['wagw.meta.graph_version' => 'v99.1', 'wagw.meta.access_token' => 'tok', 'wagw.meta.driver' => 'cloud']);
        $this->app->forgetInstance(WhatsAppGateway::class);
        Http::fake(['graph.facebook.com/*' => Http::response($this->metaFixture('send_success'))]);

        $gateway = $this->app->make(WhatsAppGateway::class);
        $this->assertInstanceOf(CloudApiGateway::class, $gateway);
        $this->assertSame('v99.1', $gateway->graphVersion());

        $gateway->sendText(self::PHONE_ID, '+263771234123', 'hi', 'uuid-1');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://graph.facebook.com/v99.1/'.self::PHONE_ID.'/messages');
    }

    public function test_default_version_is_pinned_to_v27(): void
    {
        $this->assertSame('v27.0', CloudApiGateway::fromConfig(new ErrorClassifier)->graphVersion());
    }

    public function test_an_unpinned_or_malformed_version_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CloudApiGateway(new ErrorClassifier, 'tok', 'latest');
    }

    public function test_fake_driver_binds_the_fake_gateway(): void
    {
        config(['wagw.meta.driver' => 'fake']);
        $this->app->forgetInstance(WhatsAppGateway::class);

        $this->assertInstanceOf(FakeGateway::class, $this->app->make(WhatsAppGateway::class));
    }

    // ---- timeouts --------------------------------------------------------------------------

    public function test_sends_use_explicit_connect_and_operation_timeouts(): void
    {
        $seen = [];
        Http::fake(function (Request $request, array $options) use (&$seen) {
            $seen = ['connect' => $options['connect_timeout'] ?? null, 'total' => $options['timeout'] ?? null];

            return Http::response($this->metaFixture('send_success'));
        });

        $this->cloudGateway()->sendText(self::PHONE_ID, '263771234123', 'hi', 'uuid-1');

        $this->assertSame(['connect' => 5, 'total' => 20], $seen);
    }

    public function test_media_download_uses_the_longer_media_timeout(): void
    {
        $seen = [];
        Http::fake(function (Request $request, array $options) use (&$seen) {
            $seen = ['connect' => $options['connect_timeout'] ?? null, 'total' => $options['timeout'] ?? null];

            return Http::response('foo');
        });
        $path = tempnam(sys_get_temp_dir(), 'wagw');

        $bytes = $this->cloudGateway()->downloadMedia('https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1', $path, 100);

        $this->assertSame(3, $bytes);
        $this->assertSame(['connect' => 5, 'total' => 60], $seen);
        @unlink($path);
    }

    public function test_timeouts_are_configurable_from_config(): void
    {
        config(['wagw.meta.access_token' => 'tok', 'wagw.meta.timeouts' => ['connect' => 3, 'send' => 12, 'media' => 40]]);
        $seen = [];
        Http::fake(function (Request $request, array $options) use (&$seen) {
            $seen = [$options['connect_timeout'], $options['timeout']];

            return Http::response($this->metaFixture('phone_info'));
        });

        CloudApiGateway::fromConfig(new ErrorClassifier)->phoneInfo(self::PHONE_ID);

        $this->assertSame([3, 12], $seen);
    }

    // ---- sends -----------------------------------------------------------------------------

    public function test_template_send_returns_the_wamid_and_carries_callback_data(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response($this->metaFixture('send_success'))]);
        $components = [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Jane']]]];

        $result = $this->cloudGateway()->sendTemplate(self::PHONE_ID, '+263771234123', 'invoice_paid', 'en_US', $components, 'msg-uuid-42');

        $this->assertTrue($result->isAccepted());
        $this->assertSame('accepted', $result->outcome());
        $this->assertSame('wamid.HBgMMjYzNzcxMjM0MTIzFQIAERgSQzRGQjc3QTlBRTQ1RjJDQjc5AA==', $result->wamid);
        Http::assertSent(function (Request $r) use ($components) {
            return $r->method() === 'POST'
                && $r->hasHeader('Authorization', 'Bearer test-token')
                && $r['messaging_product'] === 'whatsapp'
                && $r['to'] === '263771234123'
                && $r['type'] === 'template'
                && $r['template'] === ['name' => 'invoice_paid', 'language' => ['code' => 'en_US'], 'components' => $components]
                && $r['biz_opaque_callback_data'] === 'msg-uuid-42';
        });
        Http::assertSentCount(1); // never retried by the adapter
    }

    public function test_text_and_media_payloads(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response($this->metaFixture('send_success'))]);
        $gw = $this->cloudGateway();

        $gw->sendText(self::PHONE_ID, '263771234123', 'Hello', 'u1');
        $gw->sendMedia(self::PHONE_ID, '263771234123', 'document', 'media-9', 'u2', 'Invoice', 'inv.pdf');

        Http::assertSent(fn (Request $r) => $r['type'] === 'text' && $r['text'] === ['preview_url' => false, 'body' => 'Hello']);
        Http::assertSent(fn (Request $r) => $r['type'] === 'document'
            && $r['document'] === ['id' => 'media-9', 'caption' => 'Invoice', 'filename' => 'inv.pdf']
            && $r['biz_opaque_callback_data'] === 'u2');
    }

    /** @return array<string, array{0: string, 1: int, 2: string, 3: ?int}> */
    public static function errorFixtures(): array
    {
        return [
            'token expired' => ['error_190_token_expired', 401, ErrorClassifier::CLASS_AUTH, 190],
            'throughput' => ['error_130429_throughput', 400, ErrorClassifier::CLASS_RETRYABLE, 130429],
            're-engagement' => ['error_131047_reengagement', 400, ErrorClassifier::CLASS_TERMINAL, 131047],
            'template missing' => ['error_132001_template_missing', 404, ErrorClassifier::CLASS_TERMINAL, 132001],
            'messaging limit' => ['error_131048_spam_rate_limit', 400, ErrorClassifier::CLASS_MESSAGING_LIMIT, 131048],
            'meta 500' => ['error_500_unknown', 500, ErrorClassifier::CLASS_RETRYABLE, 1],
        ];
    }

    #[DataProvider('errorFixtures')]
    public function test_recorded_error_payloads_are_classified(string $fixture, int $status, string $class, ?int $code): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response($this->metaFixture($fixture), $status)]);

        $result = $this->cloudGateway()->sendTemplate(self::PHONE_ID, '263771234123', 'invoice_paid', 'en_US', [], 'u1');

        $this->assertFalse($result->isAccepted());
        $this->assertNull($result->wamid);
        $this->assertSame($class, $result->error->class);
        $this->assertSame($code, $result->error->code);
        $this->assertSame($status, $result->error->httpStatus);
        $this->assertNotSame('', $result->error->title);
        $this->assertNotNull($result->error->fbtraceId);
    }

    public function test_429_without_body_is_retryable_with_retry_after(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response('', 429, ['Retry-After' => '30'])]);

        $result = $this->cloudGateway()->sendText(self::PHONE_ID, '263771234123', 'x', 'u1');

        $this->assertSame(ErrorClassifier::CLASS_RETRYABLE, $result->error->class);
        $this->assertSame(30, $result->error->retryAfterSeconds);
    }

    public function test_connect_timeout_is_retryable_because_nothing_was_written(): void
    {
        Http::fake(fn (Request $request) => Create::rejectionFor(new ConnectTimeoutException(
            'cURL error 28: Connection timed out after 5001 milliseconds (see https://curl.se/libcurl/c/libcurl-errors.html)',
            $request->toPsrRequest(),
        )));

        $result = $this->cloudGateway()->sendText(self::PHONE_ID, '263771234123', 'x', 'u1');

        $this->assertSame(ErrorClassifier::CLASS_RETRYABLE, $result->error->class);
        $this->assertSame(ErrorClassifier::TRANSPORT_BEFORE_WRITE, $result->error->transport);
    }

    public function test_dns_failure_is_retryable(): void
    {
        Http::fake(fn (Request $request) => Create::rejectionFor(new ConnectException(
            'cURL error 6: Could not resolve host: graph.facebook.com',
            $request->toPsrRequest(),
        )));

        $result = $this->cloudGateway()->sendText(self::PHONE_ID, '263771234123', 'x', 'u1');

        $this->assertSame(ErrorClassifier::CLASS_RETRYABLE, $result->error->class);
        $this->assertSame(ErrorClassifier::TRANSPORT_BEFORE_WRITE, $result->error->transport);
    }

    public function test_operation_timeout_on_a_send_is_unknown_outcome(): void
    {
        Http::fake(fn (Request $request) => Create::rejectionFor(new NetworkTimeoutException(
            'cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received',
            $request->toPsrRequest(),
        )));

        $result = $this->cloudGateway()->sendTemplate(self::PHONE_ID, '263771234123', 'invoice_paid', 'en_US', [], 'u1');

        $this->assertSame(ErrorClassifier::CLASS_UNKNOWN_OUTCOME, $result->error->class);
        $this->assertSame(ErrorClassifier::TRANSPORT_AFTER_WRITE, $result->error->transport);
        $this->assertStringContainsString('cURL 28', $result->error->title);
    }

    public function test_operation_timeout_on_a_read_is_retryable(): void
    {
        Http::fake(fn (Request $request) => Create::rejectionFor(new NetworkTimeoutException(
            'cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received',
            $request->toPsrRequest(),
        )));

        try {
            $this->cloudGateway()->listTemplates('1234567890');
            $this->fail('Expected GatewayException');
        } catch (GatewayException $e) {
            $this->assertSame(ErrorClassifier::CLASS_RETRYABLE, $e->error->class);
            $this->assertSame(ErrorClassifier::TRANSPORT_AFTER_WRITE, $e->error->transport);
        }
    }

    public function test_2xx_without_a_wamid_is_unknown_outcome(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp'])]);

        $result = $this->cloudGateway()->sendText(self::PHONE_ID, '263771234123', 'x', 'u1');

        $this->assertSame(ErrorClassifier::CLASS_UNKNOWN_OUTCOME, $result->error->class);
    }

    public function test_missing_token_is_an_auth_error_without_a_network_call(): void
    {
        Http::fake();

        $result = $this->cloudGateway(null)->sendText(self::PHONE_ID, '263771234123', 'x', 'u1');

        $this->assertSame(ErrorClassifier::CLASS_AUTH, $result->error->class);
        Http::assertNothingSent();
    }

    // ---- reads -----------------------------------------------------------------------------

    public function test_list_templates_follows_paging_cursors(): void
    {
        Http::fake(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return Http::response($this->metaFixture(($q['after'] ?? null) === 'QVFIUmFmdGVy' ? 'templates_page2' : 'templates_page1'));
        });

        $templates = $this->cloudGateway()->listTemplates('1234567890');

        $this->assertSame(['invoice_paid', 'service_suspended', 'hello_world', 'legacy_promo'], array_column($templates, 'name'));
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://graph.facebook.com/v27.0/1234567890/message_templates')
            && str_contains($r->url(), 'fields='));
    }

    public function test_phone_info_and_phone_numbers(): void
    {
        Http::fake([
            'graph.facebook.com/v27.0/1234567890/phone_numbers*' => Http::response($this->metaFixture('phone_numbers')),
            'graph.facebook.com/v27.0/'.self::PHONE_ID.'*' => Http::response($this->metaFixture('phone_info')),
        ]);
        $gw = $this->cloudGateway();

        $this->assertSame('GREEN', $gw->phoneInfo(self::PHONE_ID)['quality_rating']);
        $this->assertSame(self::PHONE_ID, $gw->listPhoneNumbers('1234567890')[0]['id']);
    }

    public function test_read_errors_throw_a_classified_gateway_exception(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response($this->metaFixture('error_190_token_expired'), 401)]);

        try {
            $this->cloudGateway()->listPhoneNumbers('1234567890');
            $this->fail('Expected GatewayException');
        } catch (GatewayException $e) {
            $this->assertTrue($e->error->isAuth());
            $this->assertSame(190, $e->error->code);
            $this->assertStringNotContainsString('test-token', $e->getMessage());
        }
    }

    public function test_media_metadata_and_download(): void
    {
        Http::fake([
            'graph.facebook.com/v27.0/987654321' => Http::response($this->metaFixture('media_info')),
            'lookaside.fbsbx.com/*' => Http::response('foo', 200, ['Content-Type' => 'image/jpeg']),
        ]);
        $gw = $this->cloudGateway();
        $path = tempnam(sys_get_temp_dir(), 'wagw');

        $info = $gw->getMedia('987654321');
        $bytes = $gw->downloadMedia($info['url'], $path, 1000);

        $this->assertSame('image/jpeg', $info['mime_type']);
        $this->assertSame(3, $bytes);
        $this->assertSame($info['sha256'], hash_file('sha256', $path));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://lookaside.fbsbx.com/') && $r->hasHeader('Authorization', 'Bearer test-token'));
        @unlink($path);
    }

    public function test_media_download_refuses_non_meta_hosts_and_oversized_files(): void
    {
        Http::fake(['lookaside.fbsbx.com/*' => Http::response(str_repeat('x', 50))]);
        $gw = $this->cloudGateway();
        $path = tempnam(sys_get_temp_dir(), 'wagw');

        try {
            $gw->downloadMedia('https://evil.example.test/x', $path, 1000);
            $this->fail('Expected GatewayException');
        } catch (GatewayException $e) {
            $this->assertTrue($e->error->isTerminal());
        }

        try {
            $gw->downloadMedia('https://lookaside.fbsbx.com/x', $path, 10);
            $this->fail('Expected GatewayException');
        } catch (GatewayException $e) {
            $this->assertTrue($e->error->isTerminal());
            $this->assertFileDoesNotExist($path);
        }
    }

    public function test_media_upload_posts_multipart_to_the_phone_number(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'uploaded-1'])]);
        $path = tempnam(sys_get_temp_dir(), 'wagw');
        file_put_contents($path, 'pdfdata');

        $id = $this->cloudGateway()->uploadMedia(self::PHONE_ID, $path, 'application/pdf');

        $this->assertSame('uploaded-1', $id);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://graph.facebook.com/v27.0/'.self::PHONE_ID.'/media' && $r->isMultipart());
        @unlink($path);
    }

    // ---- transfer failures after response headers arrived (review T-11) --------------------

    public function test_body_timeout_after_an_error_status_on_a_send_returns_a_result_instead_of_throwing(): void
    {
        Http::fake(fn (Request $request) => Create::rejectionFor(new ResponseTimeoutException(
            'cURL error 28: Operation timed out after 20001 milliseconds',
            $request->toPsrRequest(),
            new PsrResponse(503, ['Retry-After' => '7']),
        )));

        $result = $this->cloudGateway()->sendText(self::PHONE_ID, '263771234123', 'x', 'u1');

        $this->assertFalse($result->isAccepted());
        $this->assertSame(ErrorClassifier::CLASS_RETRYABLE, $result->error->class);
        $this->assertSame(503, $result->error->httpStatus);
        $this->assertSame(7, $result->error->retryAfterSeconds);
    }

    public function test_body_timeout_after_a_2xx_status_on_a_send_is_unknown_outcome(): void
    {
        Http::fake(fn (Request $request) => Create::rejectionFor(new ResponseTimeoutException(
            'cURL error 28: Operation timed out after 20001 milliseconds',
            $request->toPsrRequest(),
            new PsrResponse(200),
        )));

        $result = $this->cloudGateway()->sendText(self::PHONE_ID, '263771234123', 'x', 'u1');

        $this->assertSame(ErrorClassifier::CLASS_UNKNOWN_OUTCOME, $result->error->class);
        $this->assertSame(ErrorClassifier::TRANSPORT_AFTER_WRITE, $result->error->transport);
    }

    public function test_body_timeout_after_an_error_status_on_a_read_throws_a_gateway_exception(): void
    {
        Http::fake(fn (Request $request) => Create::rejectionFor(new ResponseTimeoutException(
            'cURL error 28: Operation timed out',
            $request->toPsrRequest(),
            new PsrResponse(500),
        )));

        try {
            $this->cloudGateway()->phoneInfo(self::PHONE_ID);
            $this->fail('Expected GatewayException');
        } catch (GatewayException $e) {
            $this->assertSame(ErrorClassifier::CLASS_RETRYABLE, $e->error->class);
            $this->assertSame(500, $e->error->httpStatus);
        }
    }

    public function test_media_download_aborted_by_the_size_guard_is_terminal(): void
    {
        Http::fake(function (Request $request, array $options) {
            try {
                ($options['progress'])(5000, 5000, 0, 0); // what cURL reports for a 5 KB body
            } catch (RuntimeException $e) {
                return Create::rejectionFor(new GuzzleRequestException(
                    'The transfer was aborted by the progress callback', $request->toPsrRequest(), 0, $e,
                ));
            }

            return Http::response('small');
        });
        $path = tempnam(sys_get_temp_dir(), 'wagw');

        try {
            $this->cloudGateway()->downloadMedia('https://lookaside.fbsbx.com/x', $path, 100);
            $this->fail('Expected GatewayException');
        } catch (GatewayException $e) {
            $this->assertTrue($e->error->isTerminal());
            $this->assertFileDoesNotExist($path);
        }
    }
}
