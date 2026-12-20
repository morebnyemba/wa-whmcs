<?php

namespace App\Domain\Templates;

/**
 * Builds the Meta `components` array for a template send from a rule's param_map and an event payload
 * (FR-5, §5.7). Fails with MissingParameterException when a parameter is unmapped or its field is empty:
 * Meta rejects empty parameters, so the planner records the message as skipped (missing_param) instead.
 *
 * Paths (as validated by TemplateSync::saveParamMap) are resolved against the stored event envelope:
 * "client.*" reads the client block, any other first segment reads that subject section, e.g.
 * "invoice.number" -> subject.invoice.number. A money object ({minor, currency, formatted}) renders as
 * its "formatted" text; "invoice.total.minor" etc. reach the parts.
 */
class TemplateRenderer
{
    /** Longest text placed in one parameter (Meta caps the whole body at 1,024 characters). */
    public const MAX_PARAM_LENGTH = 1024;

    /**
     * @param  array<int|string, mixed>  $paramMap  list (positional, TemplateSync::parametersOf order) or name => path
     * @param  array<string, mixed>  $envelope  stored whmcs_events.payload
     * @return array{components: list<array<string, mixed>>, body: string, values: array<int|string, string>}
     *
     * @throws MissingParameterException
     */
    public function render(MessageTemplate $template, array $paramMap, array $envelope): array
    {
        $values = $this->values($template, $paramMap, $envelope, strict: true);

        return [
            'components' => $this->components($template, $values),
            'body' => $this->bodyWith($template, $values),
            'values' => $values,
        ];
    }

    /**
     * Rendered body text for previews: missing values show as "[missing key]" instead of failing.
     *
     * @param  array<int|string, mixed>  $paramMap
     * @param  array<string, mixed>|null  $envelope  defaults to sampleEnvelope() for a generic event
     */
    public function preview(MessageTemplate $template, array $paramMap, ?array $envelope = null): string
    {
        $envelope ??= self::sampleEnvelope('invoice.paid');

        return $this->bodyWith($template, $this->values($template, $paramMap, $envelope, strict: false));
    }

    /**
     * True when every placeholder of the template has a non-empty path in $paramMap.
     *
     * @param  array<int|string, mixed>  $paramMap
     */
    public static function mapIsComplete(MessageTemplate $template, array $paramMap): bool
    {
        foreach (self::pathsFor($template, $paramMap) as $entry) {
            if ($entry['path'] === null || $entry['path'] === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Value of a payload path, as parameter text, or null when absent/empty/not a scalar.
     *
     * @param  array<string, mixed>  $envelope
     */
    public static function resolvePath(array $envelope, string $path): ?string
    {
        $segments = explode('.', $path);
        $first = array_shift($segments);
        $node = $first === 'client' ? ($envelope['client'] ?? null) : ($envelope['subject'][$first] ?? null);

        foreach ($segments as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        if (is_array($node) && isset($node['formatted']) && is_scalar($node['formatted'])) {
            $node = $node['formatted']; // money object
        }
        if (is_bool($node)) {
            $node = $node ? 'yes' : 'no';
        }
        if (! is_scalar($node)) {
            return null;
        }

        $text = self::clean((string) $node);

        return $text === '' ? null : $text;
    }

    /**
     * A realistic sample envelope for an event type (rule previews). Fictional data only.
     *
     * @return array<string, mixed>
     */
    public static function sampleEnvelope(string $eventType): array
    {
        // Integer arithmetic only: money never passes through a float (§14).
        $money = fn (int $minor) => ['minor' => $minor, 'currency' => 'USD',
            'formatted' => '$'.number_format(intdiv($minor, 100)).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT)];
        $sections = [
            'invoice' => ['id' => 1042, 'number' => 'INV-1042', 'total' => $money(2500), 'balance' => $money(2500),
                'due_date' => '2026-12-31', 'reminder_type' => 'first', 'link' => 'AAEAAAQSSampleInvoiceLnk'],
            'payment' => ['invoice_id' => 1042, 'reference' => 'TX-778899', 'amount' => $money(2500)],
            'service' => ['id' => 77, 'product_name' => 'Starter Hosting', 'domain' => 'example.com', 'next_due_date' => '2027-01-15'],
            'domain' => ['id' => 55, 'name' => 'example.com', 'expiry_date' => '2027-01-15'],
            'ticket' => ['id' => 901, 'tid' => 'ABC-123456', 'subject' => 'Email not working', 'department' => 'Support'],
        ];
        $wanted = match (strtok($eventType, '.')) {
            'invoice' => ['invoice', 'payment'],
            'payment' => ['payment', 'invoice'],
            'service' => ['service'],
            'domain' => ['domain'],
            'ticket' => ['ticket'],
            default => [],
        };

        return [
            'event_key' => $eventType.':sample',
            'event_type' => $eventType,
            'schema_version' => 1,
            'occurred_at' => '2026-12-16T10:00:00Z',
            'client' => [
                'id' => 1, 'first_name' => 'Jane', 'last_name' => 'Doe', 'company' => 'Example Ltd',
                'email' => 'jane@example.test', 'country' => 'ZW', 'phone_raw' => '+263771234567',
                'whatsapp_raw' => null, 'whatsapp_consent' => 'granted', 'status' => 'Active',
            ],
            'subject' => array_intersect_key($sections, array_flip($wanted)),
        ];
    }

    /**
     * @param  array<int|string, mixed>  $paramMap
     * @return list<array{component: string, key: string, index?: int, slot: int|string, path: ?string}>
     */
    private static function pathsFor(MessageTemplate $template, array $paramMap): array
    {
        $named = $template->param_style === 'named';
        $positional = array_values($paramMap);
        $out = [];
        foreach (TemplateSync::parametersOf($template) as $i => $param) {
            $raw = $named ? ($paramMap[$param['key']] ?? null) : ($positional[$i] ?? null);
            $path = is_string($raw) ? trim($raw) : null;
            $out[] = $param + ['slot' => $named ? $param['key'] : $i, 'path' => $path];
        }

        return $out;
    }

    /**
     * @param  array<int|string, mixed>  $paramMap
     * @param  array<string, mixed>  $envelope
     * @return array<int|string, string> slot => text (slot = list index for positional, key for named)
     */
    private function values(MessageTemplate $template, array $paramMap, array $envelope, bool $strict): array
    {
        $values = [];
        foreach (self::pathsFor($template, $paramMap) as $entry) {
            $value = $entry['path'] === null || $entry['path'] === '' ? null : self::resolvePath($envelope, $entry['path']);
            if ($value === null) {
                if ($strict) {
                    throw new MissingParameterException($entry['component'], $entry['key'], $entry['path']);
                }

                continue;
            }
            if ($entry['component'] === 'button') {
                $value = rawurlencode($value); // URL suffix
            }
            $values[$entry['slot']] = $value;
        }

        return $values;
    }

    /**
     * @param  array<int|string, string>  $values
     * @return list<array<string, mixed>>
     */
    private function components(MessageTemplate $template, array $values): array
    {
        $named = $template->param_style === 'named';
        $groups = [];
        foreach (self::pathsFor($template, []) as $entry) {
            $group = $entry['component'] === 'button' ? 'button:'.($entry['index'] ?? 0) : $entry['component'];
            $groups[$group][] = $entry + ['text' => $values[$entry['slot']]];
        }

        $components = [];
        foreach ($groups as $group => $entries) {
            if (! $named) {
                usort($entries, fn ($a, $b) => (int) $a['key'] <=> (int) $b['key']);
            }
            $parameters = array_map(function (array $e) use ($named) {
                $p = ['type' => 'text', 'text' => $e['text']];
                if ($named && $e['component'] !== 'button') {
                    $p['parameter_name'] = $e['key'];
                }

                return $p;
            }, $entries);

            if (str_starts_with((string) $group, 'button:')) {
                $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $entries[0]['index'], 'parameters' => $parameters];
            } else {
                $components[] = ['type' => $group, 'parameters' => $parameters];
            }
        }

        return $components;
    }

    /** @param array<int|string, string> $values */
    private function bodyWith(MessageTemplate $template, array $values): string
    {
        $named = $template->param_style === 'named';
        $slots = [];
        foreach (self::pathsFor($template, []) as $entry) {
            if ($entry['component'] === 'body') {
                $slots[$entry['key']] = $entry['slot'];
            }
        }

        return (string) preg_replace_callback('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', function ($m) use ($slots, $values, $named) {
            $slot = $named ? $m[1] : ($slots[$m[1]] ?? null);

            return $slot !== null && isset($values[$slot]) ? $values[$slot] : '[missing '.$m[1].']';
        }, TemplateSync::bodyText($template));
    }

    /** Meta rejects newlines, tabs and runs of more than four spaces in text parameters. */
    private static function clean(string $text): string
    {
        $text = (string) preg_replace('/[\r\n\t]+/', ' ', $text);
        $text = (string) preg_replace('/ {4,}/', '   ', $text);
        $text = trim($text);

        return mb_substr($text, 0, self::MAX_PARAM_LENGTH);
    }
}
