<?php

namespace App\Domain\Templates;

/**
 * The recommended WhatsApp templates (resources/templates/whatsapp-library.json): one informative UTILITY
 * template per notifiable WHMCS event, written to Meta's template rules (checked 2026-12-17). Operators create
 * them in WhatsApp Manager; once synced, a template whose name and language match an entry gets its parameter
 * map suggested in Settings > Rules and Templates. A suggestion is only a form default: nothing is saved until an
 * admin saves the rule, so mapping stays an explicit decision.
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
