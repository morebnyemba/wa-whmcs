<?php

namespace App\Domain\Templates;

/**
 * The recommended WhatsApp templates (resources/templates/whatsapp-library.json): one informative UTILITY
 * template per notifiable WHMCS event, written to Meta's template rules (checked 2026-12-17). Operators create
 * them in WhatsApp Manager; once synced, a template whose name and language match an entry gets its parameter
 * map linked automatically (0.2.8, RuleAutoLinker): a rule with no template gets its APPROVED library template and
 * map, and blank slots are filled. Enabling a rule stays an explicit admin decision.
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

    /**
     * The library entry as a Meta create-template request (ADR-014): header, body with one example per
     * positional placeholder, footer. Shapes per developers.facebook.com templates/components (read 2026-12-19).
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function toMetaPayload(array $entry): array
    {
        $components = [];
        if (($entry['header'] ?? '') !== '') {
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

        return [
            'name' => (string) $entry['name'],
            'language' => (string) $entry['language'],
            'category' => (string) $entry['category'],
            'parameter_format' => 'positional',
            'components' => $components,
        ];
    }

    /**
     * Suggested parameter map for a synced template (slot => payload path), or [] when the template is not a
     * library template or its placeholders no longer match the library's (someone edited it in Meta).
     *
     * @return array<int|string, string>
     */
    public static function suggestedMap(MessageTemplate $template): array
    {
        $entry = self::find((string) $template->name, (string) $template->language);
        if ($entry === null || $template->param_style !== 'positional') {
            return [];
        }
        $params = TemplateSync::parametersOf($template);
        $body = array_values(array_filter($params, fn (array $p) => $p['component'] === 'body'));
        if (count($body) !== count($params) || count($body) !== count($entry['params'])) {
            return [];
        }
        $map = [];
        foreach ($entry['params'] as $i => $param) {
            $map[$i] = (string) $param['path'];
        }

        return $map;
    }
}
