<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\Admin;
use App\Domain\Monitoring\DashboardStats;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** GET / : dashboard home with KPI tiles and charts, every figure scoped to the admin's installations. */
class HomeController extends Controller
{
    public function __invoke(Request $request, DashboardStats $stats): View
    {
        /** @var Admin $admin */
        $admin = $request->user();

        return view('dashboard', ['stats' => $stats->build($admin)]);
    }
}
