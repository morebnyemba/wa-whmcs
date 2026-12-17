<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * POST /ui/sidebar: collapse or expand the dashboard sidebar. The choice is kept in an encrypted cookie for a
 * year and the layout reads it server-side, so it works on every page without JavaScript (the settings pages
 * deliberately load none). Returns to the page the admin was on.
 */
class SidebarController extends Controller
{
    public const COOKIE = 'wagw_sidebar';

    public function __invoke(Request $request): RedirectResponse
    {
        $collapse = $request->input('state', $request->cookie(self::COOKIE) === 'collapsed' ? 'expanded' : 'collapsed') === 'collapsed';

        return redirect()->back(fallback: route('inbox'))
            ->withCookie(Cookie::make(self::COOKIE, $collapse ? 'collapsed' : 'expanded', 60 * 24 * 365, '/', null, null, true, false, 'lax'));
    }

    public static function collapsed(Request $request): bool
    {
        return $request->cookie(self::COOKIE) === 'collapsed';
    }
}
