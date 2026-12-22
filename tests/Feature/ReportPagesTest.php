<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Pages\CorporateRates;
use App\Livewire\Pages\DailySummary;
use App\Livewire\Pages\MonthlyProfit;
use App\Livewire\Pages\Payroll;
use App\Livewire\Pages\PricingManager;
use App\Livewire\Settings\UserManager;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Report pages opened one by one (the owner's grant to Ali, Hasan and Abbas,
 * 2026-11-24): website fares, corporate rates, Daily Summary, Profit and Car
 * income — without Payroll or the employee records.
 */
final class ReportPagesTest extends TestCase
{
    use DatabaseMigrations;

    public function test_given_pages_open_and_payroll_stays_closed(): void
    {
        $ali = User::factory()->create(['name' => 'Ali Ops', 'report_pages' => ['fares', 'corporate', 'daily', 'profit', 'car_income']]);
        $this->actingAs($ali);

        $this->assertTrue($ali->seesReportPage('fares'));
        $this->assertTrue($ali->seesCarIncome());
        Livewire::test(DailySummary::class)->assertOk();
        Livewire::test(MonthlyProfit::class)->assertOk();
        Livewire::test(PricingManager::class)->assertOk();
        Livewire::test(CorporateRates::class)->assertOk();
        Livewire::test(Payroll::class)->assertForbidden();
    }

    public function test_without_the_page_it_stays_closed(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'Mac', 'report_pages' => ['daily']]));

        Livewire::test(DailySummary::class)->assertOk();
        Livewire::test(MonthlyProfit::class)->assertForbidden();
        Livewire::test(PricingManager::class)->assertForbidden();
    }

    public function test_the_owner_switches_a_page_on_and_off(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        $hasan = User::factory()->create(['name' => 'Hasan']);

        Livewire::test(UserManager::class)
            ->assertSeeHtml('data-report-page="profit"')
            ->call('toggleReportPage', $hasan->id, 'profit');
        $this->assertTrue($hasan->fresh()?->hasReportPage('profit'));
        // The list shows it ticked (the column is loaded with the list).
        Livewire::test(UserManager::class)->assertSeeHtml('border-emerald-500 bg-emerald-500 text-white');

        Livewire::test(UserManager::class)->call('toggleReportPage', $hasan->id, 'profit');
        $this->assertFalse($hasan->fresh()?->hasReportPage('profit'));
    }

    public function test_only_the_owner_ticks_a_page_and_the_activity_log_says_who_did(): void
    {
        $owner = User::factory()->create(['name' => 'Owner O', 'is_admin' => true, 'is_super_admin' => true]);
        $partner = User::factory()->create(['name' => 'Second Owner', 'is_admin' => true, 'is_super_admin' => true]);
        $admin = User::factory()->create(['name' => 'Plain Admin', 'is_admin' => true]);
        $clerk = User::factory()->create(['name' => 'Desk Clerk', 'email' => 'clerk@example.com']);

        // A regular admin opens the Users screen, but the page ticks are not his to press.
        $this->actingAs($admin);
        Livewire::test(UserManager::class)->call('toggleReportPage', $clerk->id, 'fares')->assertForbidden();
        $this->assertNull($clerk->fresh()?->report_pages);

        $this->actingAs($owner);
        Livewire::test(UserManager::class)->call('toggleReportPage', $clerk->id, 'fares');
        $this->assertSame(['fares'], $clerk->fresh()?->report_pages);
        $entry = ActivityLog::query()->where('action', 'user_report_page')->sole();
        $this->assertSame($owner->id, (int) $entry->user_id);
        $this->assertSame('clerk@example.com', $entry->subject);
        $this->assertSame('Opened Website fares for Desk Clerk', $entry->description);

        // An owner sees every page already, so his own list is never written.
        Livewire::test(UserManager::class)->call('toggleReportPage', $partner->id, 'fares');
        $this->assertNull($partner->fresh()?->report_pages);

        // Closing the last page leaves the list empty, as it was before anyone ticked anything.
        Livewire::test(UserManager::class)->call('toggleReportPage', $clerk->id, 'fares');
        $this->assertNull($clerk->fresh()?->report_pages);
        $this->assertSame(
            ['Opened Website fares for Desk Clerk', 'Closed Website fares for Desk Clerk'],
            ActivityLog::query()->where('action', 'user_report_page')->orderBy('id')->pluck('description')->all(),
        );
    }

    public function test_a_named_person_can_add_late_fees_and_the_owner_switches_it(): void
    {
        app(\App\Erp\Modules\ModuleManager::class)->install('limousine');
        $this->grantEveryone('limousine.customer');
        $customer = \Modules\Limousine\Models\LimoCustomer::query()->create(['name' => 'Demo Co', 'type' => 'company']);
        $via = User::factory()->create(['name' => 'Via']);

        $this->actingAs($via);
        Livewire::test(\Modules\Limousine\Livewire\CustomerSummary::class, ['id' => $customer->id])->call('openFee')->assertForbidden();

        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        Livewire::test(UserManager::class)->assertSeeHtml('data-late-fees')->call('toggleLateFees', $via->id);
        $this->assertTrue((bool) $via->fresh()?->can_charge_late_fees);

        $this->actingAs($via->fresh() ?? $via);
        Livewire::test(\Modules\Limousine\Livewire\CustomerSummary::class, ['id' => $customer->id])
            ->call('openFee')->assertSet('charging', true)
            ->set('feeAmount', '10')->set('feePeriod', 'November 2026')
            ->call('saveFee')->assertHasNoErrors();
        $this->assertSame(1, \Modules\Limousine\Models\LimoInvoice::query()->where('customer_id', $customer->id)->count());
    }
}
