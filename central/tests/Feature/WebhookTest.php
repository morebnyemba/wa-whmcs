<?php

namespace Tests\Feature;

use App\Domain\Webhooks\InlineAfterAck;
use App\Domain\Webhooks\WebhookEvent;
use App\Http\Middleware\VerifyMetaSignature;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-app-secret';

    private const VERIFY_TOKEN = 'test-verify-token-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        config(['wagw.meta.app_secret' => self::SECRET, 'wagw.meta.verify_token' => self::VERIFY_TOKEN]);
    }

    protected function tearDown(): void
    {
        $this->app->maintenanceMode()->deactivate();
        parent::tearDown();
    }

    // ---- GET handshake -------------------------------------------------------------------------------

    public function test_handshake_echoes_the_challenge_with_the_correct_verify_token(): void
    {
        $response = $this->get('/webhooks/meta?hub.mode=subscribe&hub.verify_token='.self::VERIFY_TOKEN.'&hub.challenge=1158201444');

        $response->assertOk();
        $this->assertSame('1158201444', $response->getContent());
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
    }

    public function test_handshake_is_refused_with_a_wrong_token_wrong_mode_or_unconfigured_token(): void
    {
        $this->get('/webhooks/meta?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=42')
            ->assertForbidden()->assertDontSee('42');
        $this->get('/webhooks/meta?hub.mode=unsubscribe&hub.verify_token='.self::VERIFY_TOKEN.'&hub.challenge=42')
            ->assertForbidden();
        $this->get('/webhooks/meta?hub.mode=subscribe&hub.challenge=42')->assertForbidden();

        config(['wagw.meta.verify_token' => null]);
        $this->get('/webhooks/meta?hub.mode=subscribe&hub.verify_token=&hub.challenge=42')->assertForbidden();
    }

    // ---- POST: signature, size, persistence ---------------------------------------------------------

    public function test_a_signed_delivery_is_stored_and_acknowledged(): void
    {
        $raw = $this->fixture('webhook_inbound_text');

        $this->postRaw($raw)->assertOk()->assertJson(['ok' => true]);

        $event = WebhookEvent::query()->sole();
        $this->assertSame(hash('sha256', $raw), $event->payload_sha256);
        $this->assertSame('200000000000001', $event->phone_number_id);
        $this->assertSame('received', $event->status);
        $this->assertSame(0, $event->attempts);
        $this->assertNotNull($event->next_attempt_at);
        $this->assertNotNull($event->received_at);
        $this->assertSame('wamid.TEST-INBOUND-0001', $event->payload['entry'][0]['changes'][0]['value']['messages'][0]['id']);
    }

    public function test_a_bad_or_missing_signature_returns_401_and_stores_nothing(): void
    {
        $raw = $this->fixture('webhook_status_delivered');

        $this->postRaw($raw, 'sha256='.hash_hmac('sha256', $raw, 'another-secret'))->assertUnauthorized();
        $this->postRaw($raw, hash_hmac('sha256', $raw, self::SECRET))->assertUnauthorized(); // no "sha256=" prefix
        $this->postRaw($raw, '')->assertUnauthorized();

        config(['wagw.meta.app_secret' => '']);
        $this->postRaw($raw, 'sha256='.hash_hmac('sha256', $raw, ''))->assertUnauthorized(); // fails closed

        $this->assertSame(0, WebhookEvent::query()->count());
    }

    public function test_the_signature_is_checked_on_the_raw_bytes_before_any_parsing(): void
    {
        $raw = $this->fixture('webhook_inbound_text');
        // Same JSON, different bytes: a parse-then-reencode check would wrongly accept this.
        $reencoded = json_encode(json_decode($raw, true));
        $this->postRaw($reencoded, $this->sign($raw))->assertUnauthorized();

        // Unparseable body with a bad signature: 401 (signature first), never a 400 from the parser.
        $this->postRaw('{not json', 'sha256='.str_repeat('0', 64))->assertUnauthorized();

        // Correctly signed but not JSON: refused without storing.
        $this->postRaw('{not json')->assertStatus(400);

        // The stored hash is over the exact bytes received.
        $this->postRaw($raw)->assertOk();
        $this->assertSame(hash('sha256', $raw), WebhookEvent::query()->sole()->payload_sha256);
    }

    public function test_bodies_over_one_megabyte_are_refused_with_413(): void
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'pad' => str_repeat('a', VerifyMetaSignature::MAX_BYTES)]);

        $this->postRaw($raw)->assertStatus(413);
        $this->assertSame(0, WebhookEvent::query()->count());

        // Exactly at the cap is still accepted.
        $head = '{"object":"whatsapp_business_account","pad":"';
        $atCap = $head.str_repeat('a', VerifyMetaSignature::MAX_BYTES - strlen($head) - 2).'"}';
        $this->assertSame(VerifyMetaSignature::MAX_BYTES, strlen($atCap));
        $this->postRaw($atCap)->assertOk();
        $this->assertSame(1, WebhookEvent::query()->count());
    }

    public function test_a_declared_content_length_over_one_megabyte_is_refused_before_reading_the_body(): void
    {
        $raw = $this->fixture('webhook_inbound_text');
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_LENGTH' => (string) (VerifyMetaSignature::MAX_BYTES + 1),
            'HTTP_X_HUB_SIGNATURE_256' => $this->sign($raw), // valid signature: the size check must win
        ];

        $this->call('POST', '/webhooks/meta', [], [], [], $server, $raw)
            ->assertStatus(413)->assertJson(['error' => 'payload_too_large']);
        $this->assertSame(0, WebhookEvent::query()->count());
    }

    public function test_duplicate_deliveries_collapse_on_payload_sha256(): void
    {
        $raw = $this->fixture('webhook_status_delivered');

        $this->postRaw($raw)->assertOk();
        $this->postRaw($raw)->assertOk();
        $this->postRaw($this->fixture('webhook_inbound_text'))->assertOk();

        $this->assertSame(2, WebhookEvent::query()->count());
        $this->assertSame(1, WebhookEvent::query()->where('payload_sha256', hash('sha256', $raw))->count());
    }

    public function test_acknowledgement_p95_is_under_250_ms_locally(): void
    {
        $raw = $this->fixture('webhook_inbound_text');
        $this->postRaw($raw)->assertOk(); // warm-up (route, config, first insert)

        $timings = [];
        for ($i = 0; $i < 40; $i++) {
            $body = str_replace('wamid.TEST-INBOUND-0001', 'wamid.TEST-INBOUND-'.$i, $raw);
            $start = hrtime(true);
            $this->postRaw($body)->assertOk();
            $timings[] = (hrtime(true) - $start) / 1e6;
        }
        sort($timings);
        $p95 = $timings[(int) ceil(0.95 * count($timings)) - 1];

        $this->assertLessThan(250, $p95, sprintf('p95 acknowledgement took %.1f ms', $p95));
    }

    // ---- Inline-after-ack -----------------------------------------------------------------------------

    public function test_the_stored_row_is_processed_after_the_response_when_finish_request_is_available(): void
    {
        $spy = $this->bindInline(available: true);

        $response = $this->postRaw($this->fixture('webhook_inbound_text'));

        $response->assertOk();
        $event = WebhookEvent::query()->sole();
        $this->assertSame([$event->id], $spy->processed);
        $this->assertTrue($spy->responseWasReadyFirst, 'processing must run in the terminating phase, after the response');
    }

    public function test_nothing_runs_inline_without_finish_request_or_for_a_duplicate(): void
    {
        $spy = $this->bindInline(available: false);
        $this->postRaw($this->fixture('webhook_inbound_text'))->assertOk();
        $this->assertSame([], $spy->processed);

        $spy = $this->bindInline(available: true);
        $this->postRaw($this->fixture('webhook_inbound_text'))->assertOk(); // duplicate of the row above
        $this->assertSame([], $spy->processed);
        $this->assertSame('received', WebhookEvent::query()->sole()->status); // left for the cron runner
    }

    public function test_an_inline_processing_failure_never_breaks_the_acknowledgement(): void
    {
        $spy = $this->bindInline(available: true);
        $spy->throw = true;

        Log::spy();

        $this->postRaw($this->fixture('webhook_status_delivered'))->assertOk();
        $this->assertSame(1, WebhookEvent::query()->count());

        // The failure is logged without the exception message (it may carry message bodies, §14).
        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []): bool {
            return str_contains($message, 'Inline webhook processing failed')
                && $context['exception'] === RuntimeException::class
                && ! str_contains(json_encode($context), 'processor exploded');
        })->once();
    }

    public function test_a_delivery_that_could_not_be_stored_is_never_acknowledged(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Uses a SQLite RAISE(IGNORE) trigger to simulate a silently ignored insert.');
        }
        // INSERT IGNORE can drop a row for reasons other than a duplicate; the delivery must then fail (Meta retries).
        DB::statement('CREATE TRIGGER t14_drop_webhook BEFORE INSERT ON webhook_events BEGIN SELECT RAISE(IGNORE); END');

        $this->postRaw($this->fixture('webhook_inbound_text'))->assertStatus(500);
        $this->assertSame(0, WebhookEvent::query()->count());
    }

    public function test_without_a_processor_class_inline_run_is_a_no_op(): void
    {
        $this->postRaw($this->fixture('webhook_status_delivered'))->assertOk();
        $inline = new InlineAfterAck($this->app);

        if (! class_exists(InlineAfterAck::PROCESSOR)) {
            $inline->run(WebhookEvent::query()->sole()->id);
            $this->assertSame('received', WebhookEvent::query()->sole()->status);
        } else {
            $this->assertTrue(method_exists(InlineAfterAck::PROCESSOR, 'process'));
        }
    }

    // ---- Maintenance mode, CSRF, session ---------------------------------------------------------------

    public function test_the_webhook_works_during_maintenance_mode(): void
    {
        $this->app->maintenanceMode()->activate([]);

        $this->get('/')->assertStatus(503);
        $this->get('/webhooks/meta?hub.mode=subscribe&hub.verify_token='.self::VERIFY_TOKEN.'&hub.challenge=7')
            ->assertOk()->assertSee('7');
        $this->postRaw($this->fixture('webhook_inbound_text'))->assertOk();
        $this->assertSame(1, WebhookEvent::query()->count());
    }

    public function test_the_webhook_routes_run_without_csrf_session_or_cookies(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        foreach (['webhooks.meta.verify', 'webhooks.meta.receive'] as $name) {
            $middleware = $router->gatherRouteMiddleware(Route::getRoutes()->getByName($name));
            $this->assertNotContains(ValidateCsrfToken::class, $middleware, $name);
            $this->assertNotContains(StartSession::class, $middleware, $name);
        }
        $this->assertContains(VerifyMetaSignature::class,
            $router->gatherRouteMiddleware(Route::getRoutes()->getByName('webhooks.meta.receive')));

        $response = $this->postRaw($this->fixture('webhook_inbound_text'));
        $response->assertOk();
        $this->assertSame([], $response->headers->getCookies());
    }

    // ---- helpers --------------------------------------------------------------------------------------

    private function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__).'/Fixtures/meta/'.$name.'.json');
    }

    private function sign(string $raw): string
    {
        return 'sha256='.hash_hmac('sha256', $raw, self::SECRET);
    }

    private function postRaw(string $raw, ?string $signature = null): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        $signature ??= $this->sign($raw);
        if ($signature !== '') {
            $server['HTTP_X_HUB_SIGNATURE_256'] = $signature;
        }

        return $this->call('POST', '/webhooks/meta', [], [], [], $server, $raw);
    }

    private function bindInline(bool $available): InlineSpy
    {
        $spy = new InlineSpy($this->app, $available);
        $this->app->instance(InlineAfterAck::class, $spy);

        return $spy;
    }
}

/** InlineAfterAck with a controllable finish-request check and a recording processor. */
class InlineSpy extends InlineAfterAck
{
    /** @var list<int> */
    public array $processed = [];

    public bool $throw = false;

    public bool $responseWasReadyFirst = false;

    private bool $scheduled = false;

    public function __construct(Application $app, private readonly bool $finishRequest)
    {
        parent::__construct($app);
    }

    public function available(): bool
    {
        return $this->finishRequest;
    }

    public function schedule(int $webhookEventId): bool
    {
        $this->scheduled = parent::schedule($webhookEventId);

        return $this->scheduled;
    }

    protected function processor(): ?object
    {
        $spy = $this;

        return new class($spy)
        {
            public function __construct(private readonly InlineSpy $spy) {}

            public function process(WebhookEvent $event): void
            {
                $this->spy->record($event);
            }
        };
    }

    public function record(WebhookEvent $event): void
    {
        // Had processing run synchronously inside schedule(), $scheduled would still be false here.
        $this->responseWasReadyFirst = $this->scheduled && WebhookEvent::query()->whereKey($event->id)->exists();
        if ($this->throw) {
            throw new RuntimeException('processor exploded');
        }
        $this->processed[] = (int) $event->id;
    }
}
