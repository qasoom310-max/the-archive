<?php

declare(strict_types=1);

namespace App\Providers;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Mail\EmailTracking;
use App\Erp\Notifications\NotificationCenter;
use App\Erp\Pdf\ShapedPdf;
use App\Erp\Settings\CompanyTimezone;
use App\Erp\Settings\Setting;
use App\Erp\Settings\SettingManager;
use App\Models\PersonalAccessToken;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use Spatie\Translatable\Translatable;
use Throwable;

final class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(SettingManager::class);
        // Abdullah's words: Claude in production, a fake in tests.
        $this->app->bind(\App\Erp\Abdullah\Voice::class, \App\Erp\Abdullah\ClaudeVoice::class);
        // Pop-up notifications: real Web Push in production, a fake in tests.
        $this->app->bind(\App\Erp\Push\PushSender::class, \App\Erp\Push\WebPushSender::class);
        $this->app->singleton(ActivityLogger::class);
        // Shared across the request so module service providers register their
        // notification providers into the one instance the bell reads.
        $this->app->singleton(NotificationCenter::class);
        // One per request: it remembers an email between "about to go" and "gone".
        $this->app->singleton(EmailTracking::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Reset links, new passwords and admin codes go out as the mailbox the
        // server signs in to, or Gmail refuses them without anybody being told.
        \App\Erp\Mail\SystemSender::registerMicrosoft();
        \App\Erp\Mail\SystemSender::align();

        // The person's own open duties on the bell (and so as a pop-up when the
        // number rises). Read from what the ten-minute check last saw: one query.
        $this->app->make(NotificationCenter::class)->register(
            static fn (\Illuminate\Contracts\Auth\Authenticatable $user): array => \App\Erp\Team\TeamBell::for($user),
        );

        // IT Department tasks on the bell: tasks nobody started (for IT), and
        // "IT answered you" for the person who asked.
        $this->app->make(NotificationCenter::class)->register(
            static fn (\Illuminate\Contracts\Auth\Authenticatable $user): array => \App\Erp\ItTasks\ItTaskBell::for($user),
        );

        // Configure Spatie's translation fallback so a model with a
        // value only in one locale still renders cleanly in the other.
        // Default: try the configured fallback locale; if that's missing
        // too, fall back to ANY translation we have (so an Arabic-only
        // product imported into an English-language UI displays its
        // Arabic name rather than a blank row). The package's default
        // is fallback_any=false → blank cells, which surprises users.
        $translatable = $this->app->make(Translatable::class);
        $translatable->fallbackLocale = (string) config('app.fallback_locale', 'en');
        $translatable->fallbackAny = true;

        // The staff app's sign-in tokens live on Main whatever database a
        // request goes on to work in — see App\Models\PersonalAccessToken.
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Every PDF goes through a wrapper that joins Arabic letters and lays
        // them out right-to-left, which DomPDF can't do itself. Bound in boot()
        // so it replaces the package's own binding whichever registers first.
        $this->app->bind('dompdf.wrapper', fn ($app): ShapedPdf => new ShapedPdf($app['dompdf'], $app['config'], $app['files'], $app['view']));

        $this->applyConfiguredTimezone();
        $this->registerActivityListeners();

        // "Opened" and "link pressed" for emails to customers. Closures that
        // return nothing: a listener that answers false would cancel the email.
        Event::listen(MessageSending::class, function (MessageSending $event): void {
            $this->app->make(EmailTracking::class)->sending($event);
        });
        Event::listen(MessageSent::class, function (MessageSent $event): void {
            $this->app->make(EmailTracking::class)->sent($event);
        });
    }

    /**
     * Audit-trail the authentication lifecycle. The Login/Logout events carry
     * the user explicitly (Auth::user() may already be cleared on logout), so
     * we pass it through. Failed sign-ins record the attempted identifier.
     */
    private function registerActivityListeners(): void
    {
        $logger = $this->app->make(ActivityLogger::class);

        Event::listen(Login::class, static function (Login $event) use ($logger): void {
            $logger->log('login', actor: $event->user);
        });

        Event::listen(Logout::class, static function (Logout $event) use ($logger): void {
            // The inactivity timer's sign-out (POST /logout/idle) flags the
            // request so the audit trail can tell it from a deliberate one.
            $idle = request()->attributes->get('idle_logout') === true;
            $logger->log($idle ? 'logout_idle' : 'logout', actor: $event->user);
        });

        Event::listen(Failed::class, static function (Failed $event) use ($logger): void {
            $credentials = $event->credentials;
            $identifier = $credentials['email'] ?? $credentials['name'] ?? 'unknown';
            $logger->log('login_failed', is_string($identifier) ? $identifier : 'unknown');
        });
    }

    /**
     * Apply the active database's configured timezone. Delegates to
     * {@see CompanyTimezone}, which is applied AGAIN after a workspace swap so
     * a tenant never runs on Main's timezone.
     */
    private function applyConfiguredTimezone(): void
    {
        CompanyTimezone::apply();
    }
}
