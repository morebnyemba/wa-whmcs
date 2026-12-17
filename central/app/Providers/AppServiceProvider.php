<?php

namespace App\Providers;

use App\Domain\Admin\Admin;
use App\Domain\Admin\ConversationPolicy;
use App\Domain\Conversations\Conversation;
use App\Domain\Settings\MetaSettings;
use App\Domain\WhatsApp\CloudApiGateway;
use App\Domain\WhatsApp\ErrorClassifier;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\WhatsAppGateway;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // T-11 (ADR-006): the one Meta adapter; WAGW_META_DRIVER=fake for local dev and dry-runs.
        $this->app->singleton(WhatsAppGateway::class, fn ($app) => config('wagw.meta.driver') === 'fake'
            ? new FakeGateway($app->make(ErrorClassifier::class))
            : CloudApiGateway::fromConfig($app->make(ErrorClassifier::class)));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // T-04 (§9.1): conversation access and super-admin-only settings.
        Gate::policy(Conversation::class, ConversationPolicy::class);
        Gate::define('manage-settings', fn (Admin $admin) => $admin->isActive() && $admin->isSuperAdmin());

        // ADR-013: Meta credentials saved in Settings > WhatsApp override the .env values (encrypted at rest).
        MetaSettings::applyToConfig();
    }
}
