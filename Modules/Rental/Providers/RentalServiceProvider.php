<?php

declare(strict_types=1);

namespace Modules\Rental\Providers;

use App\Erp\Notifications\NotificationCenter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\ServiceProvider;
use Modules\Rental\Console\CheckOrderCommand;
use Modules\Rental\Console\FixOrderFiguresCommand;
use Modules\Rental\Console\ImportCarsCommand;
use Modules\Rental\Console\ImportCustomersCommand;
use Modules\Rental\Support\RentalNotifications;

/**
 * Car-rental module service provider. Loaded by the core ModuleServiceProvider
 * only while the Rental module is installed. Routes and views are auto-loaded
 * by the engine from this module's `routes/` and `resources/views/`, so this
 * provider stays thin (an extension point for future event listeners — e.g.
 * posting rental revenue to Accounting).
 */
final class RentalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Contribute this module's alerts to the top-bar notification bell.
        $this->app->make(NotificationCenter::class)->register(
            fn (Authenticatable $user): array => $this->app->make(RentalNotifications::class)->for($user),
        );

        // Rent Car Fares step 4: a website request's Tap link was paid (the
        // portal callback already credited the order) — mark it paid and send
        // the customer "Confirmed" with the tax invoice. Never breaks the callback.
        \Illuminate\Support\Facades\Event::listen('Modules\Limousine\Events\LimoPaymentLinkPaid', function (object $event): void {
            try {
                $this->app->make(\Modules\Rental\Services\FareBookingRequests::class)->markPaid((int) ($event->paymentLinkId ?? 0));
            } catch (\Throwable $e) {
                report($e);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([ImportCustomersCommand::class, ImportCarsCommand::class, FixOrderFiguresCommand::class, CheckOrderCommand::class]);
        }
    }
}
