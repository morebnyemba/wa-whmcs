<?php

namespace Tests\Feature;

use App\Domain\Notifications\NotificationRule;
use App\Domain\Templates\MessageTemplate;
use App\Domain\Templates\TemplateLibrary;
use App\Domain\Templates\TemplateRenderer;
use App\Domain\Templates\TemplateSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The recommended template library (resources/templates/whatsapp-library.json) must pass Meta's template rules
 * (developers.facebook.com components and template-review pages, read 2026-12-17) and map only to fields the
 * addon really sends for that event, or the planner would skip every send with missing_param.
 */
class TemplateLibraryTest extends TestCase
{
    use RefreshDatabase;

    public function test_there_is_one_template_for_every_notifiable_event(): void
    {
        // ADR-015 PDF variants are extra; every event has exactly one text-only template.
        $text = array_filter(TemplateLibrary::all(), fn (array $t) => ! TemplateLibrary::hasDocumentHeader($t));
        $events = array_column($text, 'event_type');
        sort($events);
        $expected = NotificationRule::notifiableEventTypes();
        sort($expected);

        $this->assertSame($expected, $events);
        $names = array_column(TemplateLibrary::all(), 'name');
        $this->assertSame($names, array_values(array_unique($names)), 'template names are unique');
    }

    public function test_every_template_follows_metas_rules(): void
    {
        foreach (TemplateLibrary::all() as $t) {
            $n = $t['name'];
            $this->assertMatchesRegularExpression('/^[a-z0-9_]{1,512}$/', $n, "$n: lowercase letters, digits and underscores");
            $this->assertSame('UTILITY', $t['category'], $n);
            $this->assertSame('en_US', $t['language'], $n);
            $this->assertLessThanOrEqual(1024, mb_strlen($t['body']), "$n: body at most 1024 characters");
            $this->assertLessThanOrEqual(60, mb_strlen((string) $t['header']), "$n: header at most 60 characters");
            $this->assertLessThanOrEqual(60, mb_strlen($t['footer']), "$n: footer at most 60 characters");
            $this->assertStringNotContainsString('{{', $t['footer'], "$n: footers do not support variables");
            $this->assertStringNotContainsString('{{', (string) $t['header'], "$n: the header is static text");
            if (TemplateLibrary::hasDocumentHeader($t)) {
                $fallback = TemplateLibrary::fallbackOf($t);
                $this->assertNotNull($fallback, "$n: a PDF template names a text fallback");
                $this->assertSame($t['event_type'], $fallback['event_type'], $n);
                $this->assertFalse(TemplateLibrary::hasDocumentHeader($fallback), $n);
                $this->assertSame(array_column($fallback['params'], 'path'), array_column($t['params'], 'path'), "$n: same fields as the fallback");
                foreach ($t['buttons'] as $b) {
                    $this->assertLessThanOrEqual(25, mb_strlen($b['text']), "$n: button text");
                    $this->assertStringEndsWith('/i/{{1}}', $b['url'], $n);
                    $this->assertSame('invoice.link', $b['path'], $n);
                }
            }

            $body = trim($t['body']);
            $this->assertDoesNotMatchRegularExpression('/^\{\{/', $body, "$n: must not start with a parameter");
            $this->assertDoesNotMatchRegularExpression('/\}\}[\s.!]*$/', $body, "$n: must not end with a parameter");
            $this->assertDoesNotMatchRegularExpression('/\}\}\s*\{\{/', $body, "$n: no adjacent parameters");

            preg_match_all('/\{\{(\d+)\}\}/', $body, $m);
            $positions = array_map('intval', array_values(array_unique($m[1])));
            $this->assertSame(range(1, count($t['params'])), $positions, "$n: parameters numbered 1..n in order");
            $this->assertSame(range(1, count($t['params'])), array_column($t['params'], 'position'), $n);

            // "Too many variables relative to the message length": keep plenty of fixed text per variable.
            $fixed = mb_strlen((string) preg_replace('/\{\{\d+\}\}/', '', $body));
            $this->assertGreaterThan(60 * count($t['params']), $fixed, "$n: enough fixed text per parameter");

            foreach ($t['params'] as $p) {
                $this->assertNotSame('', $p['example'], "$n: every parameter has an example value");
            }
        }
    }

    public function test_every_parameter_maps_to_a_field_the_event_carries(): void
    {
        foreach (TemplateLibrary::all() as $t) {
            $envelope = TemplateRenderer::sampleEnvelope($t['event_type']);
            foreach ($t['params'] as $p) {
                $this->assertNotNull(TemplateRenderer::resolvePath($envelope, $p['path']),
                    "{$t['name']}: {$p['path']} is not sent with {$t['event_type']}");
                $this->assertMatchesRegularExpression('/^(client\.first_name|invoice\.(number|total|balance|due_date)|service\.(product_name|next_due_date)|domain\.(name|expiry_date)|ticket\.(tid|subject|department))$/',
                    $p['path'], "{$t['name']}: only fields that are always present (a null field skips the send)");
            }
        }
    }

    public function test_a_synced_library_template_gets_its_map_suggested_and_renders_fully(): void
    {
        $renderer = app(TemplateRenderer::class);
        foreach (TemplateLibrary::all() as $i => $t) {
            $template = MessageTemplate::create([
                'waba_id' => '100000000000001', 'meta_template_id' => (string) (5000 + $i), 'name' => $t['name'],
                'language' => $t['language'], 'category' => 'UTILITY', 'meta_status' => 'APPROVED', 'param_style' => 'positional',
                'components_json' => [['type' => 'HEADER', 'format' => 'TEXT', 'text' => $t['header']],
                    ['type' => 'BODY', 'text' => $t['body']], ['type' => 'FOOTER', 'text' => $t['footer']]],
                'synced_at' => now(),
            ]);

            $map = TemplateLibrary::suggestedMap($template);
            $this->assertSame(array_column($t['params'], 'path'), array_values($map), $t['name']);
            $this->assertTrue(TemplateRenderer::mapIsComplete($template, $map), $t['name']);

            $preview = $renderer->preview($template, $map, TemplateRenderer::sampleEnvelope($t['event_type']));
            $this->assertStringNotContainsString('{{', $preview, $t['name']);
            $this->assertStringContainsString('Jane', $preview, $t['name']);
            $this->assertSame(count($t['params']), count(TemplateSync::parametersOf($template)), $t['name']);
        }
    }

    public function test_an_edited_or_unknown_template_gets_no_suggestion(): void
    {
        $edited = MessageTemplate::create([
            'waba_id' => '1', 'meta_template_id' => '9001', 'name' => 'invoice_created', 'language' => 'en_US',
            'category' => 'UTILITY', 'meta_status' => 'APPROVED', 'param_style' => 'positional',
            'components_json' => [['type' => 'BODY', 'text' => 'Hi {{1}}, pay {{2}} now please.']], 'synced_at' => now(),
        ]);
        $other = MessageTemplate::create([
            'waba_id' => '1', 'meta_template_id' => '9002', 'name' => 'something_else', 'language' => 'en_US',
            'category' => 'UTILITY', 'meta_status' => 'APPROVED', 'param_style' => 'positional',
            'components_json' => [['type' => 'BODY', 'text' => 'Hi {{1}}, thanks.']], 'synced_at' => now(),
        ]);

        $this->assertSame([], TemplateLibrary::suggestedMap($edited));
        $this->assertSame([], TemplateLibrary::suggestedMap($other));
    }
}
