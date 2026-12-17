<?php

namespace Tests\Feature;

use App\Domain\WhatsApp\CloudApiGateway;
use App\Domain\WhatsApp\ErrorClassifier;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Real Meta calls against the Meta test number (§15 "Contract / sandbox", weekly in CI).
 * Run: WAGW_CONTRACT_TESTS=1 php artisan test --group=contract
 * Needs: WAGW_META_ACCESS_TOKEN, WAGW_META_WABA_ID, WAGW_CONTRACT_PHONE_NUMBER_ID, WAGW_CONTRACT_RECIPIENT
 * Optional: WAGW_CONTRACT_TEMPLATE (default hello_world), WAGW_CONTRACT_TEMPLATE_LANGUAGE (default en_US).
 * Skipped unless all are set, so the normal suite never touches the network.
 */
#[Group('contract')]
class CloudApiGatewayContractTest extends TestCase
{
    private CloudApiGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $missing = array_filter(
            ['WAGW_CONTRACT_TESTS', 'WAGW_META_ACCESS_TOKEN', 'WAGW_META_WABA_ID', 'WAGW_CONTRACT_PHONE_NUMBER_ID', 'WAGW_CONTRACT_RECIPIENT'],
            fn ($name) => in_array(self::env($name), [null, '', '0'], true),
        );
        if ($missing !== []) {
            $this->markTestSkipped('Contract tests need: '.implode(', ', $missing));
        }

        config(['wagw.meta.access_token' => self::env('WAGW_META_ACCESS_TOKEN')]);
        $this->gateway = CloudApiGateway::fromConfig(new ErrorClassifier);
    }

    public function test_token_lists_phone_numbers_including_the_test_number(): void
    {
        $ids = array_column($this->gateway->listPhoneNumbers((string) self::env('WAGW_META_WABA_ID')), 'id');

        $this->assertContains(self::env('WAGW_CONTRACT_PHONE_NUMBER_ID'), $ids);
    }

    public function test_phone_info(): void
    {
        $info = $this->gateway->phoneInfo((string) self::env('WAGW_CONTRACT_PHONE_NUMBER_ID'));

        $this->assertArrayHasKey('display_phone_number', $info);
    }

    public function test_template_list_has_the_contract_template(): void
    {
        $names = array_column($this->gateway->listTemplates((string) self::env('WAGW_META_WABA_ID')), 'name');

        $this->assertContains(self::env('WAGW_CONTRACT_TEMPLATE') ?: 'hello_world', $names);
    }

    public function test_send_template_to_the_test_recipient_returns_a_wamid(): void
    {
        $result = $this->gateway->sendTemplate(
            (string) self::env('WAGW_CONTRACT_PHONE_NUMBER_ID'),
            (string) self::env('WAGW_CONTRACT_RECIPIENT'),
            self::env('WAGW_CONTRACT_TEMPLATE') ?: 'hello_world',
            self::env('WAGW_CONTRACT_TEMPLATE_LANGUAGE') ?: 'en_US',
            [],
            (string) Str::uuid(),
        );

        $this->assertTrue($result->isAccepted(), 'Send failed: '.json_encode($result->error?->toArray()));
        $this->assertStringStartsWith('wamid.', (string) $result->wamid);
    }

    public function test_bad_token_is_classified_as_auth(): void
    {
        $bad = new CloudApiGateway(new ErrorClassifier, 'invalid-token', (string) config('wagw.meta.graph_version'));

        $result = $bad->sendText((string) self::env('WAGW_CONTRACT_PHONE_NUMBER_ID'), (string) self::env('WAGW_CONTRACT_RECIPIENT'), 'x', (string) Str::uuid());

        $this->assertSame(ErrorClassifier::CLASS_AUTH, $result->error?->class);
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        if ($value === false) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;
        }

        return $value === null ? null : (string) $value;
    }
}
