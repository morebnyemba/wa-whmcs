<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\SsoController;
use App\Http\Controllers\Dashboard\ContactController;
use App\Http\Controllers\Dashboard\ContactLinkController;
use App\Http\Controllers\Dashboard\ConversationController;
use App\Http\Controllers\Dashboard\CustomerPanelController;
use App\Http\Controllers\Dashboard\EventController;
use App\Http\Controllers\Dashboard\HomeController;
use App\Http\Controllers\Dashboard\InboxController;
use App\Http\Controllers\Dashboard\MediaController;
use App\Http\Controllers\Dashboard\MonitoringController;
use App\Http\Controllers\Dashboard\NotificationController;
use App\Http\Controllers\Dashboard\PollController;
use App\Http\Controllers\Dashboard\ReplyController;
use App\Http\Controllers\Dashboard\SidebarController;
use App\Http\Controllers\InvoiceLinkController;
use App\Http\Controllers\Settings\AdminController;
use App\Http\Controllers\Settings\InstallationController;
use App\Http\Controllers\Settings\RuleController;
use App\Http\Controllers\Settings\TemplateController;
use App\Http\Controllers\Settings\WhatsappController;
use App\Http\Controllers\Webhook\MetaWebhookController;
use App\Http\Middleware\VerifyMetaSignature;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

/*
| Dashboard, settings, auth and webhook routes (ARCHITECTURE.md §8.1).
| Each task adds its own routes here: auth (T-04), settings (T-05, T-11, T-12), webhooks (T-14),
| inbox and conversations (T-17 to T-19), SSO (T-20), monitoring (T-21).
| The health route /up is registered in bootstrap/app.php.
*/

// Dashboard home: KPI tiles and charts (scoped like the inbox); guests are sent on to /login by the auth middleware.
Route::get('/', HomeController::class)->middleware('auth')->name('dashboard');

// T-04: local login (throttling and lockout live in LoginController) and admin settings.
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->name('login.attempt');
});
// The visitor's own network name for the sign-in notice. No session: it must not race the sign-in itself.
Route::get('/login/network', [LoginController::class, 'network'])->withoutMiddleware('web')
    ->middleware('throttle:20,1,login.network')->name('login.network');
Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth')->name('logout');
Route::post('/ui/sidebar', SidebarController::class)->middleware(['auth', 'throttle:60,1,ui.sidebar'])->name('ui.sidebar');

// T-20: SSO from WHMCS (ADR-009). POST only, 10/min per IP. The addon's cross-site form cannot carry a
// CSRF token; the signed, 60 s, single-use token in the body is the protection.
// Laravel 13 names the CSRF middleware PreventRequestForgery (ValidateCsrfToken is a deprecated subclass).
Route::post('/sso/whmcs', SsoController::class)
    ->withoutMiddleware(PreventRequestForgery::class)
    ->middleware('throttle:10,1,sso.whmcs')->name('sso.whmcs');

Route::middleware(['auth', 'can:manage-settings'])->group(function () {
    Route::get('/settings/admins', [AdminController::class, 'index'])->name('settings.admins');
    Route::post('/settings/admins', [AdminController::class, 'store'])->name('settings.admins.store');
});

// T-05: installations, numbers, WHMCS API credentials, signing secret rotation (super_admin).
Route::middleware(['auth', 'can:manage-settings'])->group(function () {
    Route::get('/settings/installations', [InstallationController::class, 'index'])->name('settings.installations');
    Route::post('/settings/installations', [InstallationController::class, 'store'])->name('settings.installations.store');
    Route::post('/settings/installations/{installation}', [InstallationController::class, 'update'])
        ->whereNumber('installation')->name('settings.installations.update');
    Route::post('/settings/installations/{installation}/rotate-secret', [InstallationController::class, 'rotateSecret'])
        ->whereNumber('installation')->name('settings.installations.rotate');
    Route::post('/settings/installations/{installation}/delete', [InstallationController::class, 'destroy'])
        ->whereNumber('installation')->middleware('throttle:10,1,settings.installations.delete')->name('settings.installations.delete');
    Route::post('/settings/installations/{installation}/test-api', [InstallationController::class, 'testApi'])
        ->whereNumber('installation')->middleware('throttle:10,1,settings.installations.test-api')->name('settings.installations.test-api');
});

// ADR-013: Meta credentials (encrypted, write-only), connection test, verify token, phone numbers (super_admin).
Route::middleware(['auth', 'can:manage-settings'])->group(function () {
    Route::get('/settings/whatsapp', [WhatsappController::class, 'index'])->name('settings.whatsapp');
    Route::post('/settings/whatsapp', [WhatsappController::class, 'update'])->middleware('throttle:30,1,settings.whatsapp.update')->name('settings.whatsapp.update');
    Route::post('/settings/whatsapp/verify-token', [WhatsappController::class, 'verifyToken'])->middleware('throttle:10,1,settings.whatsapp.verify-token')->name('settings.whatsapp.verify-token');
    Route::post('/settings/whatsapp/test', [WhatsappController::class, 'test'])->middleware('throttle:10,1,settings.whatsapp.test')->name('settings.whatsapp.test');
    Route::post('/settings/whatsapp/numbers', [WhatsappController::class, 'addNumber'])->middleware('throttle:20,1,settings.whatsapp.numbers')->name('settings.whatsapp.numbers');
    Route::post('/settings/whatsapp/webhook-check', [WhatsappController::class, 'webhookCheck'])->middleware('throttle:10,1,settings.whatsapp.webhook-check')->name('settings.whatsapp.webhook-check');
    Route::post('/settings/whatsapp/subscription', [WhatsappController::class, 'subscription'])->middleware('throttle:10,1,settings.whatsapp.subscription')->name('settings.whatsapp.subscription');
    Route::post('/settings/whatsapp/subscribe', [WhatsappController::class, 'subscribe'])->middleware('throttle:5,1,settings.whatsapp.subscribe')->name('settings.whatsapp.subscribe');
    // Meta allows 10 registrations per number per 72 h; the throttle keeps a mistyped PIN from burning them.
    Route::post('/settings/whatsapp/numbers/{number}/register', [WhatsappController::class, 'register'])
        ->whereNumber('number')->middleware('throttle:3,1,settings.whatsapp.register')->name('settings.whatsapp.register');
});

// T-11: synced Meta templates, sync now, parameter maps (super_admin).
Route::middleware(['auth', 'can:manage-settings'])->group(function () {
    Route::get('/settings/templates', [TemplateController::class, 'index'])->name('settings.templates');
    Route::post('/settings/templates/sync', [TemplateController::class, 'sync'])->name('settings.templates.sync');
    Route::post('/settings/templates/submit-recommended', [TemplateController::class, 'submit'])
        ->middleware('throttle:3,1,settings.templates.submit')->name('settings.templates.submit');
    Route::post('/settings/templates/{template}', [TemplateController::class, 'update'])
        ->whereNumber('template')->name('settings.templates.update');
});

// T-12: notification rules per installation with preview (super_admin).
Route::middleware(['auth', 'can:manage-settings'])->group(function () {
    Route::get('/settings/rules', [RuleController::class, 'index'])->name('settings.rules');
    Route::post('/settings/rules/enable-linked', [RuleController::class, 'enableLinked'])
        ->middleware('throttle:10,1,settings.rules.enable-linked')->name('settings.rules.enable-linked');
    Route::post('/settings/rules/{rule}', [RuleController::class, 'update'])
        ->whereNumber('rule')->name('settings.rules.update');
});

// T-14: Meta webhook. No session, cookies or CSRF (the 'web' group is removed: Meta authenticates by
// verify token / X-Hub-Signature-256); excluded from maintenance mode in bootstrap/app.php; 3,000/min (§9.1).
Route::withoutMiddleware('web')->middleware('throttle:3000,1,webhooks.meta')->group(function () {
    Route::get('/webhooks/meta', [MetaWebhookController::class, 'verify'])->name('webhooks.meta.verify');
    Route::post('/webhooks/meta', [MetaWebhookController::class, 'receive'])
        ->middleware(VerifyMetaSignature::class)->name('webhooks.meta.receive');
});

// T-16: contact linking (link / unlink a WHMCS client) and client search, scoped by ConversationPolicy.
Route::middleware('auth')->group(function () {
    Route::post('/conversations/{conversation}/link', [ContactLinkController::class, 'link'])
        ->whereNumber('conversation')->name('conversations.link');
    Route::get('/clients/search', [ContactLinkController::class, 'search'])
        ->middleware('throttle:60,1,clients.search')->name('clients.search');
});

// T-21: monitoring and notification history (all admins, figures and rows scoped to their installations).
Route::middleware('auth')->group(function () {
    Route::get('/monitoring', MonitoringController::class)->name('monitoring');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications');
    // 0.2.12: every WHMCS event and its outcome; Send now / Resend.
    Route::get('/notifications/events', [EventController::class, 'index'])->name('notifications.events');
    Route::post('/events/{event}/send', [EventController::class, 'send'])
        ->whereNumber('event')->middleware('throttle:30,1,events.send')->name('events.send');
    Route::post('/notifications/{message}/retry', [NotificationController::class, 'retry'])
        ->whereNumber('message')->middleware('throttle:60,1,notifications.retry')->name('notifications.retry');
});

// T-17: inbox, conversation view, dashboard poll, read/unread/archive and media (scoped by ConversationPolicy).
Route::middleware('auth')->group(function () {
    Route::get('/inbox', InboxController::class)->name('inbox');
    Route::get('/dashboard/poll', PollController::class)->middleware('throttle:120,1,dashboard.poll')->name('dashboard.poll');
    Route::get('/conversations/{conversation}', [ConversationController::class, 'show'])
        ->whereNumber('conversation')->name('conversations.show');
    Route::post('/conversations/{conversation}/state', [ConversationController::class, 'state'])
        ->whereNumber('conversation')->middleware('throttle:120,1,conversations.state')->name('conversations.state');
    Route::get('/media/{media}', MediaController::class)->whereNumber('media')->name('media.show');
    Route::post('/media/{media}/retry', [MediaController::class, 'retry'])
        ->whereNumber('media')->middleware('throttle:20,1,media.retry')->name('media.retry');
});

// ADR-015: public "View invoice" button target; a signed token redirects to the installation's WHMCS.
Route::get('/i/{token}', InvoiceLinkController::class)->where('token', '[A-Za-z0-9_-]{24}')
    ->middleware('throttle:60,1,invoice.link')->name('invoice.link');

// 0.2.7: contacts list, client profile and on-demand sync from WHMCS.
Route::middleware('auth')->group(function () {
    Route::get('/contacts', [ContactController::class, 'index'])->name('contacts');
    Route::get('/contacts/{client}', [ContactController::class, 'show'])->whereNumber('client')->name('contacts.show');
    Route::post('/contacts/{client}/sync', [ContactController::class, 'sync'])
        ->whereNumber('client')->middleware('throttle:20,1,contacts.sync')->name('contacts.sync');
});

// T-18: admin replies (free text inside the window, approved templates, media behind wagw.replies.media_enabled).
Route::middleware('auth')->group(function () {
    Route::post('/conversations/{conversation}/messages', ReplyController::class)
        ->whereNumber('conversation')->middleware('throttle:60,1,conversations.reply')->name('conversations.reply');
});

// T-19: customer information panel (FR-12), scoped by ConversationPolicy; ?refresh=1 skips the 5 min cache.
Route::middleware('auth')->group(function () {
    Route::get('/conversations/{conversation}/customer', CustomerPanelController::class)
        ->whereNumber('conversation')->middleware('throttle:60,1,conversations.customer')->name('conversations.customer');
});
