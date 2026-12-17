<?php

declare(strict_types=1);

namespace Wagw\Tests;

use InvalidArgumentException;
use Wagw\Tests\Support\WhmcsTestCase;
use WHMCS\Module\Addon\Wagw\Admin\AdminPage;
use WHMCS\Module\Addon\Wagw\Config;
use WHMCS\Module\Addon\Wagw\Outbox\Outbox;
use WHMCS\Module\Addon\Wagw\Sso\SsoToken;

require_once __DIR__.'/../modules/addons/wagw/wagw.php';

/** T-20 (FR-16, FR-19, ADR-009): SSO token minting and the auto-submitting Open Inbox launcher. */
final class SsoTokenTest extends WhmcsTestCase
{
    private const SSO_SECRET = 'cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd';

    /** Same vector as central/tests/Feature/SsoTest.php (SsoVerifier). */
    private const VECTOR_TOKEN = 'v1.eyJpc3MiOiIwMUpGMDAwMDAwMDAwMDAwMDAwMDAwMDAwMCIsImFkbSI6NywiaWF0IjoxNzAwMDAwMDAwLCJleHAiOjE3MDAwMDAwNjAsImp0aSI6IjAxMjM0NTY3ODlhYmNkZWYwMTIzNDU2Nzg5YWJjZGVmIn0.6016445c222f3a7d5f57a3d15813a30363bcb3fc7f596b6ed5f9a2d1cc93de94';

    private const NOW = 1700000000;

    private const JTI = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Outbox::ensureSchema();
    }

    private function minter(): SsoToken
    {
        return new SsoToken(self::INSTALLATION_ID, self::SSO_SECRET, static fn (): int => self::NOW, static fn (): string => self::JTI);
    }

    /** @return array<string, mixed> */
    private static function claims(string $token): array
    {
        [, $payload] = explode('.', $token);

        return json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
    }

    public function test_mint_matches_the_pinned_central_vector(): void
    {
        $this->assertSame(self::VECTOR_TOKEN, $this->minter()->mint(7));
    }

    public function test_token_has_a_60_second_lifetime_integer_claims_and_a_valid_signature(): void
    {
        $token = $this->minter()->mint(42);
        [$version, $payload, $sig] = explode('.', $token);
        $claims = self::claims($token);

        $this->assertSame('v1', $version);
        $this->assertStringNotContainsString('=', $payload);
        $this->assertSame(['iss', 'adm', 'iat', 'exp', 'jti'], array_keys($claims));
        $this->assertSame(self::INSTALLATION_ID, $claims['iss']);
        $this->assertSame(42, $claims['adm']);
        $this->assertSame(SsoToken::TTL_SECONDS, $claims['exp'] - $claims['iat']);
        $this->assertSame(60, SsoToken::TTL_SECONDS);
        $this->assertSame(hash_hmac('sha256', 'v1.'.$payload, self::SSO_SECRET), $sig);
    }

    public function test_every_mint_gets_a_fresh_random_jti(): void
    {
        $minter = new SsoToken(self::INSTALLATION_ID, self::SSO_SECRET);
        $a = self::claims($minter->mint(1))['jti'];
        $b = self::claims($minter->mint(1))['jti'];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $a);
        $this->assertNotSame($a, $b);
    }

    public function test_signed_with_the_sso_secret_not_the_api_signing_secret(): void
    {
        $config = Config::fromArray($this->validVars(['sso_secret' => self::SSO_SECRET]));
        [, $payload, $sig] = explode('.', SsoToken::fromConfig($config)->mint(3));

        $this->assertSame(hash_hmac('sha256', 'v1.'.$payload, self::SSO_SECRET), $sig);
        $this->assertNotSame(hash_hmac('sha256', 'v1.'.$payload, self::SECRET), $sig);
    }

    public function test_refuses_bad_inputs(): void
    {
        foreach ([
            fn () => new SsoToken('short', self::SSO_SECRET),
            fn () => new SsoToken(self::INSTALLATION_ID, ''),
            fn () => $this->minter()->mint(0),
            fn () => (new SsoToken(self::INSTALLATION_ID, self::SSO_SECRET, null, static fn (): string => 'nothex'))->mint(1),
        ] as $case) {
            try {
                $case();
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_open_inbox_uses_the_sso_launcher_when_an_sso_secret_is_set(): void
    {
        $this->queueJson(200, ['ok' => true, 'unread_conversations' => 1, 'unread_messages' => 1,
            'unmatched_conversations' => 0, 'unmatched_unread_conversations' => 0,
            'inbox_url' => 'https://messages.example.com/inbox']);
        $html = AdminPage::render($this->validVars(['sso_secret' => self::SSO_SECRET]), [], $this->transport());

        $this->assertStringContainsString('id="wagw-open-inbox" href="addonmodules.php?module=wagw&amp;action=sso" target="_blank"', $html);
        $this->assertStringContainsString('data-sso="1"', $html);
        $this->assertStringNotContainsString(self::SSO_SECRET, $html);
    }

    public function test_open_inbox_stays_a_plain_link_without_an_sso_secret(): void
    {
        $this->queueJson(200, ['ok' => true, 'inbox_url' => 'https://messages.example.com/inbox']);
        $html = AdminPage::render($this->validVars(), [], $this->transport());

        $this->assertStringContainsString('id="wagw-open-inbox" href="https://messages.example.com/inbox"', $html);
        $this->assertStringNotContainsString('data-sso', $html);
    }

    public function test_launcher_auto_posts_the_token_in_the_body_to_central(): void
    {
        $html = AdminPage::ssoLaunch($this->validVars(['sso_secret' => self::SSO_SECRET]), 7,
            static fn (): int => self::NOW, static fn (): string => self::JTI);

        $this->assertStringContainsString('<form method="post" action="https://messages.example.com/sso/whmcs" id="wagw-sso-form">', $html);
        $this->assertStringContainsString('<input type="hidden" name="token" value="'.self::VECTOR_TOKEN.'">', $html);
        $this->assertStringContainsString('document.getElementById("wagw-sso-form").submit()', $html);
        $this->assertStringContainsString('<button type="submit"', $html);
        // Token never in a URL, secret never in the page.
        $this->assertStringNotContainsString('?token=', $html);
        $this->assertStringNotContainsString(self::SSO_SECRET, $html);

        $log = Outbox::logPage();
        $this->assertSame('SSO launch', $log['rows'][0]['message']);
        $this->assertStringNotContainsString(self::VECTOR_TOKEN, json_encode($log));
    }

    public function test_launcher_refuses_without_sso_setup_or_signed_in_admin(): void
    {
        $noSso = AdminPage::ssoLaunch($this->validVars(), 7);
        $this->assertStringContainsString('id="wagw-sso-error"', $noSso);
        $this->assertStringNotContainsString('<form', $noSso);

        $invalid = AdminPage::ssoLaunch($this->validVars(['sso_secret' => self::SSO_SECRET, 'signing_secret' => 'x']), 7);
        $this->assertStringNotContainsString('<form', $invalid);

        foreach ([null, 0] as $adminId) {
            $html = AdminPage::ssoLaunch($this->validVars(['sso_secret' => self::SSO_SECRET]), $adminId);
            $this->assertStringContainsString('No signed-in WHMCS admin', $html);
            $this->assertStringNotContainsString('<form', $html);
        }
    }

    public function test_wagw_output_routes_action_sso_to_the_launcher(): void
    {
        $_GET = ['module' => 'wagw', 'action' => 'sso'];
        $_SESSION = ['adminid' => '5'];
        try {
            $this->assertSame(5, wagw_current_admin_id());
            ob_start();
            wagw_output($this->validVars(['sso_secret' => self::SSO_SECRET]));
            $html = (string) ob_get_clean();
        } finally {
            $_GET = [];
            $_SESSION = [];
        }

        $this->assertStringContainsString('id="wagw-sso-form"', $html);
        $token = [];
        preg_match('/name="token" value="([^"]+)"/', $html, $token);
        $this->assertSame(5, self::claims($token[1])['adm']);
    }

    public function test_current_admin_id_is_null_without_a_session(): void
    {
        $_SESSION = [];
        $this->assertNull(wagw_current_admin_id());
        $_SESSION = ['adminid' => 'abc'];
        $this->assertNull(wagw_current_admin_id());
        $_SESSION = [];
    }
}
