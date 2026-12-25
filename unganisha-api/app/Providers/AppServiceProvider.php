<?php

namespace App\Providers;

use App\Models\ClientSubscription;
use App\Models\Document;
use App\Observers\ClientSubscriptionObserver;
use App\Observers\DocumentObserver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * NOTE: LogNotification and LogNotificationFailure are registered
     * automatically via Laravel's listener auto-discovery (they live in
     * app/Listeners with typed handle() methods). Do NOT also register them
     * manually here — that double-binds the listeners and writes every
     * communication_log row twice.
     */
    public function boot(): void
    {
        // Hosting provisioning: subscription status transitions -> WHM jobs
        ClientSubscription::observe(ClientSubscriptionObserver::class);
        // Domain orders: invoice paid -> register/transfer/renew at the registry
        Document::observe(DocumentObserver::class);
        // Collector alert when a client pays an invoice assigned for debt collection
        \App\Models\PaymentIn::observe(\App\Observers\PaymentInObserver::class);
        // New WhatsApp lead -> generate its 60-day follow-up cadence (SMS + call touches)
        \App\Models\WhatsappContact::observe(\App\Observers\WhatsappContactObserver::class);
    }
}
