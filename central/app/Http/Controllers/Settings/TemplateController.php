<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use App\Domain\Monitoring\SystemStatus;
use App\Domain\Notifications\NotificationRule;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\TemplateSubmitter;
use App\Domain\Templates\TemplateSync;
use App\Domain\WhatsApp\GatewayException;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use RuntimeException;

/** /settings/templates: synced templates, "sync now", parameter maps with preview (super_admin, §8.1, FR-5). */
class TemplateController extends Controller
{
    public function index(TemplateSubmitter $submitter): View
    {
        $templates = MessageTemplate::query()->orderBy('name')->orderBy('language')->get();
        $rules = NotificationRule::query()->with('installation:id,name')
            ->whereIn('template_id', $templates->pluck('id'))->orderBy('installation_id')->orderBy('event_type')
            ->get()->groupBy('template_id');

        return view('settings.templates', [
            'templates' => $templates,
            'rulesByTemplate' => $rules,
            'lastSync' => SystemStatus::query()->find('templates.last_sync')?->value,
            'libraryMissing' => ($waba = $submitter->wabaId()) !== null ? count($submitter->missing($waba)) : null,
        ]);
    }

    public function sync(Request $request, TemplateSync $sync): RedirectResponse
    {
        try {
            $report = $sync->run();
        } catch (GatewayException $e) {
            return redirect()->route('settings.templates')
                ->withErrors(['sync' => 'Sync failed: '.$e->error->title]);
        }

        Audit::record('templates_synced', null, [
            'created' => $report['created'], 'updated' => $report['updated'],
            'deleted' => $report['deleted'], 'rules_disabled' => $report['rules_disabled'],
        ]);

        return redirect()->route('settings.templates')->with('status', sprintf(
            'Synced: %d new, %d updated, %d deleted, %d rule(s) disabled.',
            $report['created'], $report['updated'], $report['deleted'], $report['rules_disabled'],
        ));
    }

    /** Submits the recommended templates that are not on the WABA yet for Meta's review (ADR-014). */
    public function submit(Request $request, TemplateSubmitter $submitter): RedirectResponse
    {
        /** @var Admin|null $admin */
        $admin = $request->user() instanceof Admin ? $request->user() : null;

        try {
            $report = $submitter->submit($admin);
        } catch (RuntimeException $e) {
            return redirect()->route('settings.templates')->withErrors(['submit' => $e->getMessage()]);
        } catch (GatewayException $e) {
            return redirect()->route('settings.templates')->withErrors(['submit' => 'Could not reach Meta: '.$e->error->title]);
        }

        if ($report['failed'] !== []) {
            $lines = [];
            foreach ($report['failed'] as $name => $reason) {
                $lines[] = "{$name}: {$reason}";
            }

            return redirect()->route('settings.templates')
                ->with('status', $report['submitted'] !== [] ? sprintf('Submitted %d template(s) for review.', count($report['submitted'])) : null)
                ->withErrors(['submit' => 'Meta refused '.count($report['failed']).' template(s): '.implode('; ', $lines)]);
        }

        return redirect()->route('settings.templates')->with('status', $report['submitted'] === []
            ? 'All recommended templates are already in your WhatsApp account. Nothing to submit.'
            : sprintf('Submitted %d template(s) to Meta for review. They show as PENDING until Meta approves them (usually minutes, sometimes up to 24 hours).', count($report['submitted'])));
    }

    public function update(Request $request, MessageTemplate $template, TemplateSync $sync): RedirectResponse
    {
        $data = $request->validate([
            'rule_id' => ['required', 'integer'],
            'param_map' => ['array'],
            'param_map.*' => ['nullable', 'string', 'max:120'],
        ]);

        $rule = NotificationRule::query()->whereKey((int) $data['rule_id'])->firstOrFail();
        /** @var Admin|null $admin */
        $admin = $request->user() instanceof Admin ? $request->user() : null;

        try {
            $sync->saveParamMap($template, $rule, $data['param_map'] ?? [], $admin);
        } catch (InvalidArgumentException $e) {
            return redirect()->route('settings.templates')->withErrors(['param_map' => $e->getMessage()])->withInput();
        }

        return redirect()->route('settings.templates')->with('status', "Saved the parameter map for {$template->name}.");
    }
}
