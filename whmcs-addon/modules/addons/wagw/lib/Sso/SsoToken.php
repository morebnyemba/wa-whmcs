<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Wagw\Sso;

use InvalidArgumentException;
use WHMCS\Module\Addon\Wagw\Config;

/**
 * Mints the single-use dashboard SSO token for the signed-in WHMCS admin (ARCHITECTURE.md §6.5, ADR-009).
 *
 *   token     = "v1." . payload . "." . signature
 *   payload   = base64url(JSON {"iss": installation ID, "adm": WHMCS admin id (int), "iat": int, "exp": iat + 60,
 *               "jti": 32 lowercase hex})          (no padding)
 *   signature = hex(HMAC-SHA256(SSO secret, "v1." . payload))
 *
 * central/app/Domain/Admin/SsoVerifier.php checks the same bytes; a pinned test vector in both test suites
 * keeps them in step. The token is POSTed by an auto-submitting form (AdminPage::ssoLaunch()), never put in
 * a URL. It is signed with the separate SSO secret, not the API signing secret.
 */
final class SsoToken
{
    public const VERSION = 'v1';

    public const TTL_SECONDS = 60;

    public const PATH = '/sso/whmcs';

    public const FIELD = 'token';

    /** @var callable(): int */
    private $clock;

    /** @var callable(): string */
    private $random;

    /**
     * @param callable(): int|null    $clock  unix seconds (tests)
     * @param callable(): string|null $random 32 lowercase hex characters (tests)
     */
    public function __construct(
        private readonly string $installationId,
        private readonly string $secret,
        ?callable $clock = null,
        ?callable $random = null,
    ) {
        if (!preg_match(Config::INSTALLATION_ID_PATTERN, $installationId)) {
            throw new InvalidArgumentException('The installation ID is not valid.');
        }
        if (!preg_match(Config::SECRET_PATTERN, $secret)) {
            throw new InvalidArgumentException('The SSO secret must be 64 hex characters.');
        }
        $this->clock = $clock ?? static fn (): int => time();
        $this->random = $random ?? static fn (): string => bin2hex(random_bytes(16));
    }

    public static function fromConfig(Config $config, ?callable $clock = null, ?callable $random = null): self
    {
        return new self($config->installationId(), $config->ssoSecret(), $clock, $random);
    }

    /** True when the settings allow minting tokens (valid config plus an SSO secret). */
    public static function enabled(Config $config): bool
    {
        return $config->isValid() && $config->ssoSecret() !== '';
    }

    public function mint(int $adminId): string
    {
        if ($adminId < 1) {
            throw new InvalidArgumentException('No WHMCS admin is signed in.');
        }
        $iat = (int) ($this->clock)();
        $jti = strtolower((string) ($this->random)());
        if (!preg_match('/^[0-9a-f]{32}$/', $jti)) {
            throw new InvalidArgumentException('The token ID must be 32 hex characters.');
        }

        return self::encode([
            'iss' => $this->installationId,
            'adm' => $adminId,
            'iat' => $iat,
            'exp' => $iat + self::TTL_SECONDS,
            'jti' => $jti,
        ], strtolower($this->secret));
    }

    /**
     * @param array{iss:string, adm:int, iat:int, exp:int, jti:string} $claims
     */
    public static function encode(array $claims, string $secret): string
    {
        $json = json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $payload = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return self::VERSION.'.'.$payload.'.'.self::sign($secret, $payload);
    }

    public static function sign(string $secret, string $payload): string
    {
        return hash_hmac('sha256', self::VERSION.'.'.$payload, $secret);
    }

    /** Where the launcher form POSTs the token. */
    public static function endpoint(Config $config): string
    {
        return $config->centralUrl().self::PATH;
    }
}
