<?php

namespace App\Domain\Templates;

use App\Domain\Admin\Admin;
use App\Domain\Audit\Audit;
use App\Domain\WhatsApp\GatewayException;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use RuntimeException;

/**
 * Submits the recommended templates (TemplateLibrary) to Meta for review (ADR-014). Meta stays the source of
 * truth: nothing is written to message_templates here except through TemplateSync, which runs before (to see
 * what already exists) and after (to pull the new templates with Meta's status).
 *
 * - A library template whose name and language already exist on the WABA, in any status, is skipped, so
 *   pressing the button twice never creates duplicates.
 * - Each create is its own network call outside any DB transaction; one failure does not stop the rest.
 */
class TemplateSubmitter
{
    public function __construct(
        private readonly WhatsAppGateway $gateway,
        private readonly TemplateSync $sync,
    ) {}

    /** Sample invoice shown to Meta's reviewers for the PDF-header templates (made-up data). */
    public static function samplePdf(): string
    {
        return resource_path('templates/sample-invoice.pdf');
    }

    /** The WABA the templates go to: the configured one, else the first active number's. */
    public function wabaId(): ?string
    {
        $configured = config('wagw.meta.waba_id');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        $waba = WhatsappNumber::query()->where('status', 'active')->orderBy('id')->value('waba_id');

        return is_string($waba) && $waba !== '' ? $waba : null;
    }

    /**
     * Library templates not yet on the WABA (by name and language), as of the last sync.
     *
     * @return list<array<string, mixed>>
     */
    public function missing(string $wabaId): array
    {
        $existing = MessageTemplate::query()->where('waba_id', $wabaId)->get(['name', 'language'])
            ->map(fn (MessageTemplate $t) => $t->name.'|'.$t->language)->flip();

        return array_values(array_filter(
            TemplateLibrary::all(),
            fn (array $e) => ! $existing->has($e['name'].'|'.$e['language']),
        ));
    }

    /**
     * @return array{waba_id: string, submitted: list<string>, skipped: list<string>, failed: array<string, string>}
     *
     * @throws RuntimeException when no WABA is configured
     * @throws GatewayException when the first sync cannot reach Meta
     */
    public function submit(?Admin $actor = null): array
    {
        $waba = $this->wabaId();
        if ($waba === null) {
            throw new RuntimeException('Set the WhatsApp Business Account ID in Settings > WhatsApp first.');
        }

        $this->sync->run($waba);
        $missing = $this->missing($waba);
        $missingNames = array_map(fn (array $e) => $e['name'], $missing);
        $report = [
            'waba_id' => $waba,
            'submitted' => [],
            'skipped' => array_values(array_diff(array_map(fn (array $e) => $e['name'], TemplateLibrary::all()), $missingNames)),
            'failed' => [],
        ];

        $handle = null;
        foreach ($missing as $entry) {
            try {
                if (TemplateLibrary::hasDocumentHeader($entry)) {
                    // ADR-015: Meta reviews a PDF header against a sample file, uploaded once per submit.
                    $appId = (string) config('wagw.meta.app_id');
                    if ($appId === '') {
                        $report['failed'][$entry['name']] = 'Needs the Meta app ID (Settings > WhatsApp) to upload the sample PDF.';

                        continue;
                    }
                    $handle ??= $this->gateway->uploadSampleHandle($appId, self::samplePdf(), 'application/pdf');
                }
                $this->gateway->createTemplate($waba, TemplateLibrary::toMetaPayload($entry, $handle));
                $report['submitted'][] = $entry['name'];
            } catch (GatewayException $e) {
                $report['failed'][$entry['name']] = $e->error->title;
            }
        }

        if ($report['submitted'] !== []) {
            try {
                $this->sync->run($waba);
            } catch (GatewayException) {
                // The templates were created; the daily sync or a template webhook brings them in.
            }
        }

        Audit::record('templates_submitted', null, [
            'waba_id' => $waba,
            'submitted' => $report['submitted'],
            'skipped' => count($report['skipped']),
            'failed' => array_keys($report['failed']),
        ], admin: $actor);

        return $report;
    }
}
