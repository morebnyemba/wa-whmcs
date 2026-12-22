<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Logging\RedactSensitiveData;
use App\Support\ConnectionInfo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Local login and logout (§8.1, §9.1, ADR-009 option 3).
 * Throttled 5/min per IP+email, locked for 15 min after 10 failures per email, every attempt audited,
 * session regenerated on login and invalidated on logout.
 */
class LoginController extends Controller
{
    public const MAX_ATTEMPTS_PER_MINUTE = 5;

    public const LOCKOUT_AFTER_FAILURES = 10;

    public const LOCKOUT_SECONDS = 900;

    public function __construct(private readonly ConnectionInfo $connection) {}

    public function show(Request $request): View
    {
        return view('auth.login', ['ip' => $request->ip()]);
    }

    /** The visitor's own network name; fetched after the page so a slow DNS answer never delays sign-in. */
    public function network(Request $request): JsonResponse
    {
        return response()->json(['network' => $this->connection->network($request->ip())])
            ->header('Cache-Control', 'no-store');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:190'],
            'password' => ['required', 'string', 'max:1024'],
        ]);
        $email = mb_strtolower(trim($credentials['email']));
        $throttleKey = 'login:'.sha1($email.'|'.$request->ip());
        $lockKey = 'login-lock:'.sha1($email);
        $maskedEmail = RedactSensitiveData::maskString($email); // §14: no unmasked emails in audit/logs
        $network = array_filter(['network' => $this->connection->knownNetwork($request->ip())]);

        if (RateLimiter::tooManyAttempts($lockKey, self::LOCKOUT_AFTER_FAILURES)) {
            Audit::record('login_locked', meta: ['email' => $maskedEmail, 'reason' => 'lockout'] + $network);
            $this->fail(__('Too many failed sign-ins. Try again in :minutes minutes.', [
                'minutes' => (int) ceil(RateLimiter::availableIn($lockKey) / 60),
            ]), 429);
        }
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS_PER_MINUTE)) {
            Audit::record('login_locked', meta: ['email' => $maskedEmail, 'reason' => 'throttle'] + $network);
            $this->fail(__('Too many sign-in attempts. Try again in :seconds seconds.', [
                'seconds' => RateLimiter::availableIn($throttleKey),
            ]), 429);
        }
        RateLimiter::hit($throttleKey, 60);

        /** @var Admin|null $admin */
        $admin = Admin::query()->where('email', $email)->first();
        if ($admin !== null && $admin->password_hash !== null) {
            $passwordOk = Hash::check($credentials['password'], $admin->password_hash);
        } else {
            Hash::check($credentials['password'], self::dummyHash()); // same cost for unknown or SSO-only emails
            $passwordOk = false;
        }

        if (! $admin || ! $passwordOk || ! $admin->isActive()) {
            RateLimiter::hit($lockKey, self::LOCKOUT_SECONDS);
            $reason = match (true) {
                $admin === null => 'unknown_email',
                $admin->password_hash === null => 'no_password', // SSO-only account
                ! $passwordOk => 'bad_password',
                default => 'disabled',
            };
            Audit::record('login_failed', $admin, ['email' => $maskedEmail, 'reason' => $reason] + $network, admin: $admin);
            $this->fail(__('These credentials do not match an active account.'));
        }

        if (Hash::needsRehash($admin->password_hash)) {
            $admin->forceFill(['password_hash' => $credentials['password']]);
        }
        $admin->forceFill(['last_login_at' => now()])->save();

        Auth::guard('web')->login($admin);
        $request->session()->regenerate();
        RateLimiter::clear($throttleKey);
        RateLimiter::clear($lockKey);

        Audit::record('login', $admin, $network, admin: $admin);

        return redirect()->intended('/');
    }

    public function logout(Request $request): RedirectResponse
    {
        $admin = Auth::guard('web')->user();
        if ($admin instanceof Admin) {
            Audit::record('logout', $admin, admin: $admin);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    /** @return never */
    private function fail(string $message, int $status = 422): void
    {
        throw ValidationException::withMessages(['email' => $message])->status($status);
    }

    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make('wagw-timing-equaliser');
    }
}
