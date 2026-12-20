<?php

namespace App\Domain\Templates;

/**
 * The recommended WhatsApp templates (resources/templates/whatsapp-library.json): one informative UTILITY
 * template per notifiable WHMCS event, written to Meta's template rules (checked 2026-12-17). Operators create
 * them in WhatsApp Manager; once synced, a template whose name and language match an entry gets its parameter
 * map linked automatically (0.2.8, RuleAutoLinker): a rule with no template gets its APPROVED library template and
 * map, and blank slots are filled. Enabling a rule stays an explicit admin decision.
 *
 * ADR-015: entries with "header_format": "DOCUMENT" attach the invoice PDF pushed by the addon and carry a
 * View invoice URL button ({app_url}/i/{{1}}); each names a text-only "fallback" entry used when the PDF has
 * not arrived. They come before their fallback in the file, so they are preferred once approved.
 */
class TemplateLibrary
{
    /** @var list<array<string, mixed>>|null */
    private static ?array $entries = null;

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        if (self::$entries === null) {
            $json = (string) file_get_contents(resource_path('templates/whatsapp-library.json'));
            self::$entries = (array) json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        }

        return self::$entries;
    }

    /** @return array<string, mixed>|null */
    public static function find(string $name, string $language): ?array
    {
        foreach (self::all() as $entry) {
            if ($entry['name'] === $name && $entry['language'] === $language) {
                return $entry;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public static function forEvent(string $eventType): ?array
    {
        foreach (self::all() as $entry) {
            if ($entry['event_type'] === $eventType) {
                return $entry;
            }
        }

        return null;
    }

    /** True for an ADR-015 template whose header is the invoice PDF. */
    public static function hasDocumentHeader(array $entry): bool
    {
        return strtoupper((string) ($entry['header_format'] ?? 'TEXT')) === 'DOCUMENT';
    }

    /** The library entry this one falls back to when its document is missing (ADR-015), or null. */
    public static function fallbackOf(array $entry): ?array
    {
        $name = $entry['fallback'] ?? null;
        if (! is_string($name) || $name === '') {
            return null;
        }

        return self::find($name, (string) $entry['language']);
    }

    /**
     * The library entry as a Meta create-template request (ADR-014): header, body with one example per
     * positional placeholder, footer, and URL buttons (ADR-015). A DOCUMENT header needs $headerHandle, a
     * Resumable Upload handle for the sample PDF. "{app_url}" in a button URL becomes this dashboard's URL.
     * Shapes per developers.facebook.com message-templates/components (read 2026-12-20).
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function toMetaPayload(array $entry, ?string $headerHandle = null): array
    {
        $components = [];
        if (self::hasDocumentHeader($entry)) {
            if ($headerHandle === null || $headerHandle === '') {
                throw new \InvalidArgumentException('A DOCUMENT header needs a sample file handle.');
            }
            $components[] = ['type' => 'HEADER', 'format' => 'DOCUMENT', 'example' => ['header_handle' => [$headerHandle]]];
        } elseif (($entry['header'] ?? '') !== '') {
            $components[] = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => (string) $entry['header']];
        }

        $params = (array) ($entry['params'] ?? []);
        usort($params, fn (array $a, array $b) => (int) $a['position'] <=> (int) $b['position']);
        $body = ['type' => 'BODY', 'text' => (string) $entry['body']];
        if ($params !== []) {
            $body['example'] = ['body_text' => [array_map(fn (array $p) => (string) $p['example'], $params)]];
        }
        $components[] = $body;

        if (($entry['footer'] ?? '') !== '') {
            $components[] = ['type' => 'FOOTER', 'text' => (string) $entry['footer']];
        }

        $buttons = [];
        foreach ((array) ($entry['buttons'] ?? []) as $button) {
            $url = self::appUrl((string) $button['url']);
            $b = ['type' => 'URL', 'text' => (string) $button['text'], 'url' => $url];
            if (str_contains($url, '{{1}}')) {
                $b['example'] = [str_replace('{{1}}', (string) ($button['example'] ?? 'example'), $url)];
            }
            $buttons[] = $b;
        }
        if ($buttons !== []) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => $buttons];
        }

        return [
            'name' => (string) $entry['name'],
            'language' => (string) $entry['language'],
            'category' => (string) $entry['category'],
            'parameter_format' => 'positional',
            'components' => $components,
        ];
    }

    /** Replaces "{app_url}" with APP_URL (https, no trailing slash). */
    public static function appUrl(string $url): string
    {
        return str_replace('{app_url}', rtrim((string) config('app.url'), '/'), $url);
    }

    /**
     * Suggested parameter map for a synced template (slot => payload path), in TemplateSync::parametersOf
     * order (header text, body, URL buttons), or [] when the template is not a library template or its
     * placeholders no longer match the library's (someone edited it in Meta).
     *
     * @return array<int|string, string>
     */
    public static function suggestedMap(MessageTemplate $template): array
    {
        $entry = self::find((string) $template->name, (string) $template->language);
        if ($entry === null || $template->param_style !== 'positional') {
            return [];
        }
        $byPosition = [];
        foreach ((array) $entry['params'] as $param) {
            $byPosition[(int) $param['position']] = (string) $param['path'];
        }
        $buttons = array_values((array) ($entry['buttons'] ?? []));

        $params = TemplateSync::parametersOf($template);
        $bodyCount = count(array_filter($params, fn (array $p) => $p['component'] === 'body'));
        if ($bodyCount !== count($byPosition)) {
            return [];
        }
        $map = [];
        foreach ($params as $i => $p) {
            $path = match ($p['component']) {
                'body' => $byPosition[(int) $p['key']] ?? null,
                'button' => isset($buttons[$p['index'] ?? -1]['path']) ? (string) $buttons[$p['index']]['path'] : null,
                default => null,
            };
            if ($path === null) {
                return [];
            }
            $map[$i] = $path;
        }

        return $map;
    }
}
