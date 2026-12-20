<?php

/**
 * WHMCS addon module "wagw" (WhatsApp gateway): entry points (ARCHITECTURE.md §5.4 addon.module, §10.4).
 *
 * Function names follow the WHMCS addon module API (developers.whmcs.com/addon-modules, checked 2026-12-16):
 * {module}_config, {module}_activate, {module}_deactivate, {module}_upgrade ($vars['version'] = previous
 * version), {module}_output (echo, not return; $vars holds the settings plus modulelink, version, _lang).
 * Activate/deactivate return ['status' => 'success'|'error'|'info', 'description' => string].
 *
 * @author    Slyker Tech Web Services <https://slykertech.net>
 * @copyright Slyker Tech Web Services
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

require_once __DIR__.'/autoload.php';

use WHMCS\Module\Addon\Wagw\Admin\AdminPage;
use WHMCS\Module\Addon\Wagw\Config;
use WHMCS\Module\Addon\Wagw\Outbox\Outbox;

/**
 * @return array<string, mixed>
 */
function wagw_config(): array
{
    return [
        'name' => 'WhatsApp Gateway',
        'description' => 'Captures WHMCS events into a local outbox and delivers them to the central WhatsApp messaging app. '
            .'Developed by <a href="https://slykertech.net" target="_blank" rel="noopener noreferrer">Slyker Tech Web Services</a>.',
        'author' => '<a href="https://slykertech.net" target="_blank" rel="noopener noreferrer">Slyker Tech Web Services</a>',
        'language' => 'english',
        'version' => Config::ADDON_VERSION,
        'fields' => [
            'central_url' => [
                'FriendlyName' => 'Central URL',
                'Type' => 'text',
                'Size' => '60',
                'Default' => '',
                'Description' => 'Root URL of the central app, https only, no path (for example https://messages.example.com).',
            ],
            'installation_id' => [
                'FriendlyName' => 'Installation ID',
                'Type' => 'text',
                'Size' => '30',
                'Default' => '',
                'Description' => 'The 26-character ID from Settings &gt; Installations in the central app.',
            ],
            'signing_secret' => [
                'FriendlyName' => 'Signing secret',
                'Type' => 'password',
                'Size' => '70',
                'Default' => '',
                'Description' => '64-character hex secret shown once when the installation was created or rotated.',
            ],
            'sso_secret' => [
                'FriendlyName' => 'SSO secret',
                'Type' => 'password',
                'Size' => '70',
                'Default' => '',
                'Description' => '64-character hex SSO secret (optional; when set, Open Inbox signs you in to the dashboard by SSO).',
            ],
            'capture_enabled' => [
                'FriendlyName' => 'Capture events',
                'Type' => 'yesno',
                'Default' => 'on',
                'Description' => 'Kill switch: untick to stop recording new events.',
            ],
            'whatsapp_number_field_id' => [
                'FriendlyName' => 'WhatsApp number custom field ID',
                'Type' => 'text',
                'Size' => '8',
                'Default' => '',
                'Description' => 'Client custom field holding the WhatsApp number (blank = use the phone number).',
            ],
            'whatsapp_consent_field_id' => [
                'FriendlyName' => 'WhatsApp consent custom field ID',
                'Type' => 'text',
                'Size' => '8',
                'Default' => '',
                'Description' => 'Client custom field (tick box) recording WhatsApp consent.',
            ],
            'payment_failed_templates' => [
                'FriendlyName' => 'Payment failed email templates',
                'Type' => 'textarea',
                'Rows' => '3',
                'Cols' => '60',
                'Default' => '',
                'Description' => 'Email template names (one per line) that mean a payment failed (EmailPreSend).',
            ],
            'domain_reminder_templates' => [
                'FriendlyName' => 'Domain reminder email templates',
                'Type' => 'textarea',
                'Rows' => '3',
                'Cols' => '60',
                'Default' => '',
                'Description' => 'Email template names (one per line) for domain renewal reminders (EmailPreSend).',
            ],
            'dispatch_batch_size' => [
                'FriendlyName' => 'Dispatch batch size',
                'Type' => 'text',
                'Size' => '4',
                'Default' => (string) Config::DEFAULT_BATCH_SIZE,
                'Description' => 'Events per request to the central app (1-50).',
            ],
            'invoice_pdf_disabled' => [
                'FriendlyName' => 'Do not send invoice PDFs',
                'Type' => 'yesno',
                'Default' => '',
                'Description' => 'Tick to stop sending invoice PDFs to the dashboard. When unticked, the invoice PDF is attached to invoice notifications that use a PDF template.',
            ],
        ],
    ];
}

/**
 * Creates mod_wagw_outbox and mod_wagw_log when missing (idempotent).
 *
 * @return array{status:string, description:string}
 */
function wagw_activate(): array
{
    try {
        Outbox::ensureSchema();
        Outbox::log('info', 'Addon activated', ['version' => Config::ADDON_VERSION]);

        return [
            'status' => 'success',
            'description' => 'WhatsApp Gateway activated. Configure the Central URL, Installation ID and signing secret, then use Test Connection on the addon page.',
        ];
    } catch (Throwable $e) {
        return ['status' => 'error', 'description' => 'Could not create the addon tables: '.$e->getMessage()];
    }
}

/**
 * Keeps the tables: pending events must survive a deactivate/activate cycle (RPO 0 for unsent events).
 *
 * @return array{status:string, description:string}
 */
function wagw_deactivate(): array
{
    Outbox::log('info', 'Addon deactivated');

    return [
        'status' => 'success',
        'description' => 'WhatsApp Gateway deactivated. The mod_wagw_outbox and mod_wagw_log tables were kept so unsent events are not lost; drop them manually to remove all data.',
    ];
}

/**
 * @param array<string, mixed> $vars $vars['version'] is the previously installed version
 */
function wagw_upgrade(array $vars): void
{
    try {
        Outbox::ensureSchema();
        Outbox::log('info', 'Addon upgraded', ['from' => (string) ($vars['version'] ?? ''), 'to' => Config::ADDON_VERSION]);
    } catch (Throwable $e) {
        Outbox::log('error', 'Addon upgrade failed', ['error' => substr($e->getMessage(), 0, 200)]);
    }
}

/**
 * @param array<string, mixed> $vars settings plus modulelink, version, _lang
 */
function wagw_output(array $vars): void
{
    try {
        if (($_GET['action'] ?? null) === 'resend' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            // 0.2.12: Send on WhatsApp from the client summary page. WHMCS's CSRF check first.
            if (function_exists('check_token')) {
                check_token('WHMCS.admin.default');
            }
            echo \WHMCS\Module\Addon\Wagw\Admin\ClientPanel::resend($vars, $_POST);

            return;
        }
        if (($_GET['action'] ?? null) === 'sso') {
            // T-20: Open Inbox lands here in a new tab; mint a fresh token and auto-POST it to /sso/whmcs.
            echo AdminPage::ssoLaunch($vars, wagw_current_admin_id());

            return;
        }
        echo AdminPage::render($vars, $_GET);
    } catch (Throwable $e) {
        Outbox::log('error', 'Admin page failed', ['error' => substr($e->getMessage(), 0, 200)]);
        echo '<div class="alert alert-danger">The WhatsApp Gateway page could not be displayed. See the WHMCS activity log or mod_wagw_log.</div>';
    }
}

/**
 * The signed-in WHMCS admin's id, or null. ADR-009 names WHMCS\Session::get('adminid') [VERIFY against the
 * WHMCS version in use]; $_SESSION['adminid'] is the fallback WHMCS has long used for admin sessions.
 */
function wagw_current_admin_id(): ?int
{
    $id = null;
    if (class_exists('WHMCS\\Session') && method_exists('WHMCS\\Session', 'get')) {
        $id = \WHMCS\Session::get('adminid');
    }
    if (($id === null || $id === '' || $id === false) && isset($_SESSION['adminid'])) {
        $id = $_SESSION['adminid'];
    }
    if (is_int($id) || (is_string($id) && ctype_digit($id))) {
        $id = (int) $id;

        return $id > 0 ? $id : null;
    }

    return null;
}
