<?php

declare(strict_types=1);

namespace App\Livewire\Pages;

use App\Erp\Business\Feature;
use App\Erp\Business\Features;
use App\Erp\Enums\ModuleState;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Models\Ir\IrModel;
use App\Models\Ir\IrModule;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Pos\Services\DailyReport;
use Modules\Pos\Services\PosStockReportData;

#[Layout('components.layouts.app')]
#[Title('Dashboard')]
final class Dashboard extends Component
{
    use \App\Livewire\Concerns\HasAdminCheck;

    /**
     * Apps pinned to the top of the "Your apps" launcher as a 2-up featured
     * row (Rent A Car on the left, Limousine on the right). Order here is the
     * left→right order. Anything not listed flows into the 3-up grid below.
     *
     * @var list<string>
     */
    private const FEATURED_APPS = ['rental', 'limousine'];

    private function isSuperAdmin(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    /**
     * Whether the POS data the report cards read from exists yet.
     */
    private function posReady(): bool
    {
        return Schema::hasTable('pos_orders') && Schema::hasTable('pos_products');
    }

    /**
     * The money pages that get a button on Home (the owner's request,
     * 2026-12-20): Money to pay and Petty cash of the Limousine desk, and Car
     * installments of Rent A Car (2026-12-24). Each one is listed only for
     * someone who may open it, and only where its app runs, so a button never
     * leads to a page that refuses the person or is not there.
     *
     * @return list<string>
     */
    private function moneyPages(): array
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return [];
        }

        $access = app(AccessControl::class);
        $pages = [];
        if (Features::moduleAllowed('limousine')) {
            if (Route::has('limousine.money_to_pay.index') && $access->allows($user, AccessControl::MONEY_TO_PAY_MODEL, Permission::Read)) {
                $pages[] = 'money_to_pay';
            }
            if (Route::has('limousine.petty_cash.index') && $access->allows($user, 'limousine.petty_cash', Permission::Read)) {
                $pages[] = 'petty_cash';
            }
        }
        // The table check keeps the button away for the minute between the new
        // code arriving on the server and its tables being created.
        if (Features::moduleAllowed('rental') && Route::has('rental.car_installments.index')
            && $access->allows($user, AccessControl::CAR_INSTALLMENTS_MODEL, Permission::Read)
            && Schema::hasTable('rental_car_finances')) {
            $pages[] = 'car_installments';
        }

        return $pages;
    }

    public function render(): View
    {
        $isAdmin = $this->isAdmin();

        $dailySales = null;
        $stockSummary = null;
        $periodLabel = null;
        $inventoryValue = null;

        // The Daily sale + Daily stock cards are POS-derived and admins can
        // hide them from POS → Settings (Features::DailyReportCards). Skipping
        // the computation leaves the values null, which the Blade reads as
        // "don't render the cards".
        if ($isAdmin && $this->posReady() && Features::enabled(Feature::DailyReportCards)) {
            $report = app(DailyReport::class);
            [$start, $end] = $report->currentWindow();
            $dailySales = $report->sales($start, $end);
            $stockSummary = $report->stock();
            $periodLabel = $start->isoFormat('DD-MMM, h:mm A') . ' – ' . $end->isoFormat('DD-MMM, h:mm A');
            // Total money tied up in stock (on-hand × cost), active items only.
            $inventoryValue = app(PosStockReportData::class)->summary(false)['value'];
        }

        // Quick-launch buttons: every installed application module the active
        // database's business type allows (same filter as the top app bar), so
        // a rental+limo store lands on Rent A Car / Limousine, a café on POS,
        // etc. — straight from the dashboard.
        $apps = IrModule::query()
            ->where('application', true)
            ->where('state', ModuleState::Installed)
            ->orderBy('sequence')
            ->get()
            ->filter(fn (IrModule $app): bool => Features::moduleAllowed($app->name))
            ->values();

        // Feature the transport apps (Rent A Car + Limousine) as a prominent
        // 2-up top row; everything else flows 3-up beneath. On a non-transport
        // business `featuredApps` is empty and all apps fall to `otherApps`.
        $featuredApps = collect(self::FEATURED_APPS)
            ->map(fn (string $name): ?IrModule => $apps->firstWhere('name', $name))
            ->filter()
            ->values();
        $otherApps = $apps->reject(
            fn (IrModule $app): bool => in_array($app->name, self::FEATURED_APPS, true),
        )->values();

        return view('livewire.pages.dashboard', [
            'apps' => $apps,
            'featuredApps' => $featuredApps,
            'otherApps' => $otherApps,
            'appCount' => IrModule::query()
                ->where('application', true)
                ->where('state', ModuleState::Installed)
                ->count(),
            'moduleCount' => IrModule::query()
                ->where('state', ModuleState::Installed)
                ->count(),
            'modelCount' => IrModel::query()->count(),
            'isAdmin' => $isAdmin,
            // Someone the owner gave the reports to by name (users.reports_access).
            'seesReports' => ($u = Auth::user()) instanceof User && ($u->seesOwnerReports()
                || array_filter(array_keys(User::REPORT_PAGES), static fn (string $p): bool => $u->seesReportPage($p)) !== []),
            'isSuperAdmin' => $this->isSuperAdmin(),
            'moneyPages' => $this->moneyPages(),
            'dailySales' => $dailySales,
            'stockSummary' => $stockSummary,
            'reportPeriod' => $periodLabel,
            'inventoryValue' => $inventoryValue,
            'itTasks' => $this->itTasks(),
        ]);
    }

    /**
     * The "IT Department tasks" button, shown to everybody signed in: what
     * waits for this person there. Null on a database the tables have not
     * reached yet, so the button is simply not drawn.
     *
     * @return array{waiting: int, news: int, answered: int}|null
     */
    private function itTasks(): ?array
    {
        $user = Auth::user();
        if (! $user instanceof User || ! \App\Erp\ItTasks\ItDesk::ready()) {
            return null;
        }

        return app(\App\Erp\ItTasks\ItDesk::class)->countsFor($user);
    }
}
