<?php

namespace App\Http\Middleware;

use App\Domain\Admin\Admin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Ends the session of an admin who was disabled while signed in (§9.1, T-04). */
class LogoutDisabledAdmins
{
    public function handle(Request $request, Closure $next): Response
    {
        $admin = Auth::guard('web')->user();
        if ($admin instanceof Admin && ! $admin->isActive()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['message' => 'Unauthenticated.'], 401)
                : redirect()->route('login');
        }

        return $next($request);
    }
}
