<?php

declare(strict_types=1);

namespace WHMCS\Module\Addon\Wagw\Admin;

use Throwable;
use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\Wagw\Config;
use WHMCS\Module\Addon\Wagw\Dispatch\Client;
use WHMCS\Module\Addon\Wagw\Outbox\Outbox;

/**
 * "WhatsApp notifications" on the WHMCS admin client summary page (0.2.12), with a "Send on WhatsApp" button
 * per event.
 *
 * panel() runs inside the AdminAreaClientSummaryPage hook [VERIFY hook name and return-HTML contract on the
 * WHMCS version in use]: it only reads mod_wagw_outbox, never calls the network (hooks rule, §14). The button
 * POSTs to the addon's own page (?module=wagw&action=resend), where resend() asks the dashboard
 * (POST /api/v1/events/resend, signed) to send the event's notification now, or a copy if it went already.
 * The dashboard re-runs every check (rule on, approved template, consent, opt-out) and says why when it cannot.
 */
final class ClientPanel
{
    public const MAX_EVENTS = 10;

    /** Recent outbox rows scanned for this client (the payload is JSON text, so this is a bounded LIKE). */
    public const SCAN_ROWS = 2000;

    public const LABELS = [
        'client.created' => 'Account created', 'invoice.created' => 'Invoice created', 'invoice.reminder' => 'Payment reminder',
        'invoice.overdue' => 'Invoice overdue', 'invoice.paid' => 'Payment received', 'payment.failed' => 'Payment failed',
        'service.activated' => 'Service activated', 'service.suspended' => 'Service suspended', 'service.unsuspended' => 'Service reactivated',
        'service.terminated' => 'Service terminated', 'domain.registered' => 'Domain registered', 'domain.renewed' => 'Domain renewed',
        'domain.expiry_reminder' => 'Domain expiry notice', 'ticket.replied' => 'Ticket reply',
    ];

    /**
     * @return list<array{event_key: string, event_type: string, status: string, created_at: string}>
     */
    public static function eventsFor(int $clientId, int $limit = self::MAX_EVENTS): array
    {
        if ($clientId < 1 || !Outbox::schemaExists()) {
            return [];
        }
        $recent = Capsule::table(Outbox::TABLE)->orderByDesc('id')->limit(self::SCAN_ROWS);
        $rows = Capsule::table(Capsule::raw('('.$recent->toSql().') as recent'))->mergeBindings($recent)
            ->where('event_type', '!=', 'client.upserted')
            ->where('payload', 'like', '%"client":{"id":'.$clientId.',%')
            ->orderByDesc('id')->limit($limit)
            ->get(['event_key', 'event_type', 'status', 'created_at']);

        $out = [];
        foreach ($rows as $r) {
            $out[] = ['event_key' => (string) $r->event_key, 'event_type' => (string) $r->event_type,
                'status' => (string) $r->status, 'created_at' => (string) $r->created_at];
        }

        return $out;
    }

    /** HTML for the client summary page. Never throws (the hook must not break the page). */
    public static function panel(int $clientId, string $moduleLink, string $csrfToken): string
    {
        try {
            $events = self::eventsFor($clientId);
        } catch (Throwable) {
            return '';
        }
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $action = $moduleLink.(str_contains($moduleLink, '?') ? '&' : '?').'action=resend';

        $html = '<div class="panel panel-default" id="wagw-client-panel"><div class="panel-heading"><h3 class="panel-title">WhatsApp notifications</h3></div>'
            .'<div class="panel-body">';
        if ($events === []) {
            return $html.'<p class="text-muted">No WhatsApp events recorded for this client yet.</p></div></div>';
        }
        $html .= '<table class="table table-condensed"><thead><tr><th>Event</th><th>Recorded</th><th>Dashboard</th><th></th></tr></thead><tbody>';
        foreach ($events as $ev) {
            $delivered = $ev['status'] === Outbox::STATUS_ACCEPTED;
            $html .= '<tr><td>'.$e(self::LABELS[$ev['event_type']] ?? $ev['event_type']).'</td>'
                .'<td>'.$e($ev['created_at']).' UTC</td>'
                .'<td>'.($delivered ? 'Received' : ($ev['status'] === Outbox::STATUS_REJECTED ? 'Rejected' : 'Waiting')).'</td>'
                .'<td>'.($delivered
                    ? '<form method="post" action="'.$e($action).'" style="margin:0">'
                        .'<input type="hidden" name="token" value="'.$e($csrfToken).'">'
                        .'<input type="hidden" name="client_id" value="'.$clientId.'">'
                        .'<input type="hidden" name="event_key" value="'.$e($ev['event_key']).'">'
                        .'<button type="submit" class="btn btn-default btn-xs">Send on WhatsApp</button></form>'
                    : '').'</td></tr>';
        }

        return $html.'</tbody></table><p class="text-muted small">Send on WhatsApp asks the dashboard to send this notification now, or again if it went already. Consent and opt-outs still apply.</p></div></div>';
    }

    /**
     * The ?action=resend page. $post is $_POST after WHMCS's CSRF check.
     *
     * @param array<string, mixed> $vars
     * @param array<string, mixed> $post
     */
    public static function resend(array $vars, array $post, ?callable $transport = null): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $eventKey = is_string($post['event_key'] ?? null) ? trim($post['event_key']) : '';
        $clientId = (int) ($post['client_id'] ?? 0);
        $back = $clientId > 0 ? '<p><a class="btn btn-default" href="clientssummary.php?userid='.$clientId.'">Back to the client</a></p>' : '';
        if ($eventKey === '' || strlen($eventKey) > 191) {
            return '<div class="alert alert-danger">No event was chosen.</div>'.$back;
        }

        $config = Config::fromArray($vars);
        if (!$config->isValid()) {
            return '<div class="alert alert-danger">The addon is not configured, so it cannot reach the dashboard.</div>'.$back;
        }
        $response = Client::fromConfig($config, $transport)->resendEvent($eventKey);
        $message = $response->get('message');
        $text = is_string($message) && $message !== '' ? $message
            : ($response->ok() ? 'Queued.' : 'The dashboard could not be reached ('.($response->errorCode() ?? 'error').').');
        Outbox::log($response->ok() ? 'info' : 'warning', 'Send on WhatsApp', ['event_key' => $eventKey, 'ok' => $response->ok(), 'status' => $response->status]);

        return '<div class="alert alert-'.($response->ok() ? 'success' : 'warning').'">'.$e($text).'</div>'.$back;
    }
}
