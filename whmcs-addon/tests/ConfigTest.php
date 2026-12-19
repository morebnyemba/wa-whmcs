<?php

declare(strict_types=1);

namespace Wagw\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Wagw\Tests\Support\WhmcsTestCase;
use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\Wagw\Config;

require_once __DIR__.'/../modules/addons/wagw/wagw.php';
require_once __DIR__.'/Support/decrypt_stub.php';

final class ConfigTest extends WhmcsTestCase
{
    public function test_valid_configuration_has_no_errors(): void
    {
        $config = Config::fromArray($this->validVars(['central_url' => 'https://messages.example.com/']));

        $this->assertSame([], $config->errors());
        $this->assertTrue($config->isValid());
        $this->assertSame('https://messages.example.com', $config->centralUrl());
        $this->assertTrue($config->captureEnabled());
        $this->assertSame(50, $config->dispatchBatchSize());
    }

    /** @return array<string, array{array<string,string>, string}> */
    public static function invalidConfigs(): array
    {
        return [
            'missing url' => [['central_url' => ''], 'Central URL is required.'],
            'http url' => [['central_url' => 'http://messages.example.com'], 'Central URL must use https://.'],
            'not a url' => [['central_url' => 'messages.example.com'], 'Central URL is not a valid URL.'],
            'url with path' => [['central_url' => 'https://example.com/wagw'], 'without a path'],
            'url with query' => [['central_url' => 'https://example.com/?a=1'], 'query string'],
            'url with credentials' => [['central_url' => 'https://u:p@example.com'], 'credentials'],
            'missing installation' => [['installation_id' => ''], 'Installation ID is required.'],
            'bad installation' => [['installation_id' => '42'], '26-character'],
            'missing secret' => [['signing_secret' => ''], 'Signing secret is required.'],
            'short secret' => [['signing_secret' => str_repeat('a', 63)], '64-character'],
            'long secret' => [['signing_secret' => str_repeat('a', 65)], '64-character'],
            'non-hex secret' => [['signing_secret' => str_repeat('z', 64)], '64-character'],
            'short sso secret' => [['sso_secret' => 'abc'], 'SSO secret'],
            'bad field id' => [['whatsapp_number_field_id' => 'abc'], 'WhatsApp number field ID'],
            'batch too large' => [['dispatch_batch_size' => '51'], 'between 1 and 50'],
            'batch zero' => [['dispatch_batch_size' => '0'], 'between 1 and 50'],
        ];
    }

    /** @param array<string, string> $override */
    #[DataProvider('invalidConfigs')]
    public function test_invalid_configuration_is_reported(array $override, string $expected): void
    {
        $errors = Config::fromArray($this->validVars($override))->errors();

        $this->assertCount(1, $errors, implode(' | ', $errors));
        $this->assertStringContainsString($expected, $errors[0]);
    }

    public function test_optional_values_are_parsed(): void
    {
        $config = Config::fromArray($this->validVars([
            'capture_enabled' => '',
            'whatsapp_number_field_id' => '12',
            'payment_failed_templates' => "Credit Card Payment Failed\r\n, Invoice Payment Failed,,",
            'dispatch_batch_size' => '',
        ]));

        $this->assertFalse($config->captureEnabled());
        $this->assertSame(12, $config->whatsappNumberFieldId());
        $this->assertNull($config->whatsappConsentFieldId());
        $this->assertSame(['Credit Card Payment Failed', 'Invoice Payment Failed'], $config->paymentFailedTemplates());
        $this->assertSame(50, $config->dispatchBatchSize());
    }

    public function test_pasted_secrets_and_ids_are_normalised_to_what_central_signs_with(): void
    {
        $config = Config::fromArray($this->validVars([
            'installation_id' => strtolower(self::INSTALLATION_ID),
            'signing_secret' => strtoupper(self::SECRET),
            'sso_secret' => strtoupper(str_repeat('cd', 32)),
        ]));

        $this->assertTrue($config->isValid());
        $this->assertSame(self::INSTALLATION_ID, $config->installationId());
        $this->assertSame(self::SECRET, $config->signingSecret());
        $this->assertSame(str_repeat('cd', 32), $config->ssoSecret());
    }

    public function test_load_reads_tbladdonmodules(): void
    {
        // Secrets stored as typed, as on the production WHMCS: decrypt() must not turn them into noise.
        $this->storeSettings($this->validVars());
        Capsule::table('tbladdonmodules')->insert(['module' => 'other', 'setting' => 'central_url', 'value' => 'http://x']);

        $config = Config::load();

        $this->assertTrue($config->isValid(), implode(' ', $config->errors()));
        $this->assertSame(self::INSTALLATION_ID, $config->installationId());
        $this->assertSame(self::SECRET, $config->signingSecret());
    }

    public function test_load_decrypts_secrets_that_whmcs_stored_encrypted(): void
    {
        $this->storeSettings($this->validVars([
            'signing_secret' => 'enc:'.base64_encode(self::SECRET),
            'sso_secret' => 'enc:'.base64_encode(str_repeat('cd', 32)),
        ]));

        $config = Config::load();

        $this->assertTrue($config->isValid(), implode(' ', $config->errors()));
        $this->assertSame(self::SECRET, $config->signingSecret());
        $this->assertSame(str_repeat('cd', 32), $config->ssoSecret());
    }

    public function test_load_reports_a_secret_it_cannot_read_instead_of_using_noise(): void
    {
        $this->storeSettings($this->validVars(['signing_secret' => 'not-a-secret']));

        $this->assertContains('Signing secret must be the 64-character hex secret shown once in the central app.', Config::load()->errors());
    }

    /** @param array<string, string> $vars */
    private function storeSettings(array $vars): void
    {
        Capsule::schema()->create('tbladdonmodules', function ($t): void {
            $t->string('module');
            $t->string('setting');
            $t->text('value');
        });
        foreach ($vars as $setting => $value) {
            Capsule::table('tbladdonmodules')->insert(['module' => 'wagw', 'setting' => $setting, 'value' => $value]);
        }
    }

    public function test_wagw_config_credits_slyker_tech_web_services(): void
    {
        $config = wagw_config();

        self::assertStringContainsString('Slyker Tech Web Services', $config['author']);
        self::assertStringContainsString('https://slykertech.net', $config['author']);
        self::assertStringContainsString('Developed by', $config['description']);
        self::assertStringContainsString('id="wagw-credit"', (string) file_get_contents(dirname(__DIR__).'/modules/addons/wagw/templates/admin.tpl'));
    }

    public function test_wagw_config_declares_every_field_with_password_types_for_secrets(): void
    {
        $config = wagw_config();

        $this->assertSame(Config::ADDON_VERSION, $config['version']);
        $this->assertSame(Config::FIELDS, array_keys($config['fields']));
        $this->assertSame('password', $config['fields']['signing_secret']['Type']);
        $this->assertSame('password', $config['fields']['sso_secret']['Type']);
        $this->assertSame('yesno', $config['fields']['capture_enabled']['Type']);
        foreach ($config['fields'] as $field) {
            $this->assertContains($field['Type'], ['text', 'password', 'yesno', 'textarea', 'dropdown', 'radio']);
            $this->assertArrayHasKey('FriendlyName', $field);
        }
    }
}
