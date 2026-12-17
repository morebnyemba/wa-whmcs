<?php

namespace App\Http\Controllers\Dashboard;

use App\Domain\Admin\Admin;
use App\Domain\Monitoring\AlertEvaluator;
use App\Domain\Monitoring\HealthSnapshot;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** GET /monitoring (§8.1, §9.3, FR-17): health cards; scoped figures for agents, everything for super admins. */
class MonitoringController extends Controller
{
    public function __invoke(Request $request, HealthSnapshot $health, AlertEvaluator $alerts): View
    {
        /** @var Admin $admin */
        $admin = $request->user();

        $global = $health->build(null);
        $snapshot = $admin->canSeeAllInstallations() ? $global : $health->build($admin);

        return view('monitoring', [
            'snapshot' => $snapshot,
            'alerts' => AlertEvaluator::visibleTo($admin, $alerts->evaluate($global)),
        ]);
    }
}
