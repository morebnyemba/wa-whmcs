<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Admin\SsoRejected;
use App\Domain\Admin\SsoVerifier;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * POST /sso/whmcs (§6.5, §8.1, ADR-009): the WHMCS addon's auto-submitting form lands here with a signed,
 * 60 s, single-use token in the body. Valid: any current session is dropped, the mapped admin is signed in,
 * the session id is regenerated and the browser goes to /inbox. Anything else: 403 with a link to /login
 * (SsoVerifier audits every outcome). Only POST is routed; the token never appears in a URL.
 */
class SsoController extends Controller
{
    public function __invoke(Request $request, SsoVerifier $verifier): RedirectResponse|Response
    {
        $token = $request->post('token'); // form body only, never the query string

        try {
            $result = $verifier->verify(is_string($token) ? $token : '');
        } catch (SsoRejected) {
            return response()->view('auth.sso-failed', [], 403)
                ->header('Cache-Control', 'no-store');
        }

        // Never carry another admin's session (or a pre-set session id) into the SSO session.
        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
        }
        $request->session()->invalidate();

        $result['admin']->forceFill(['last_login_at' => now()])->save();
        Auth::guard('web')->login($result['admin']);
        $request->session()->regenerate();

        return redirect()->route('inbox');
    }
}
