<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Livewire\Views\FormView;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Limousine\Livewire\ExpenseForm;
use Modules\Limousine\Livewire\PettyAdvancePage;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyCategory;
use Modules\Limousine\Models\LimoPettyLine;
use Modules\Limousine\Services\BillLookAlikes;
use Modules\Limousine\Services\PettyCash;
use Tests\TestCase;

/**
 * A bill typed by hand is compared with what is already entered (the owner's
 * rule, 2026-12-31): on a cash given the page asks before saving a second bill
 * of the same driver, day and amount; in Expenses the saved bill shows a hint.
 */
final class LimoTypedBillLookAlikeTest extends TestCase
{
    use DatabaseMigrations;

    private const ASKED = 'data-line-look-alikes';

    private const HINT = 'data-expense-look-alikes';

    private LimoDriver $driver;

    private LimoPettyAdvance $advance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'name' => 'Demo Owner']));
        app(ModuleManager::class)->install('limousine');
        $this->driver = LimoDriver::query()->create(['name' => 'Demo Driver']);
        $this->advance = $this->cash($this->driver);
    }

    private function cash(LimoDriver $driver): LimoPettyAdvance
    {
        return LimoPettyAdvance::query()->create(['driver_id' => $driver->id, 'amount' => 100, 'date' => '2026-10-03']);
    }

    private function line(LimoPettyAdvance $advance, string $category = 'Fuel', float $amount = 7.5): LimoPettyLine
    {
        return LimoPettyLine::query()->create(['advance_id' => $advance->id, 'date' => '2026-10-11', 'category' => $category,
            'description' => 'Demo slip', 'amount' => $amount]);
    }

    /** An expense of the driver, on no cash unless a test puts it there. */
    private function expense(?LimoDriver $driver, string $category = 'fuel', string $payee = 'Demo Petrol Station', float $amount = 7.5): LimoExpense
    {
        $expense = new LimoExpense();
        $expense->countOnPettyCash = false;
        $expense->fill(['date' => '2026-10-11', 'category' => $category, 'payee' => $payee, 'net_amount' => $amount,
            'vat_rate' => 0, 'driver_id' => $driver?->id])->save();

        return $expense;
    }

    /** @return Testable<PettyAdvancePage> */
    private function type(string $amount = '7.5', string $category = 'Fuel'): Testable
    {
        return Livewire::test(PettyAdvancePage::class, ['id' => $this->advance->id])
            ->set('lineDate', '2026-10-11')->set('lineCategory', $category)
            ->set('lineDescription', 'Typed slip')->set('lineAmount', $amount);
    }

    public function test_a_look_alike_on_another_cash_of_his_is_asked_about_and_nothing_is_saved(): void
    {
        $other = $this->cash($this->driver);
        $this->line($other);

        $this->type()->call('addLine')
            ->assertHasNoErrors()
            ->assertSeeHtml(self::ASKED)
            ->assertSee('A bill with the same amount on the same day is already entered for Demo Driver.')
            ->assertSee('Demo slip')
            ->assertSee((string) $other->reference)
            ->assertSee('Same purpose')
            ->assertDontSee('Different purpose')
            // Pressing Add again is not an answer.
            ->call('addLine')
            ->assertSeeHtml(self::ASKED);

        $this->assertSame(1, LimoPettyLine::query()->count());
    }

    public function test_add_it_anyway_saves_once(): void
    {
        $this->line($this->advance);

        $this->type()->call('addLine')->call('addLineAnyway')
            ->assertHasNoErrors()
            ->assertDontSeeHtml(self::ASKED)
            ->assertSet('lineAmount', '')
            ->assertSet('askedAbout', '');

        $this->assertSame(['Demo slip', 'Typed slip'], LimoPettyLine::query()->orderBy('id')->pluck('description')->all());
    }

    public function test_do_not_add_it_saves_nothing_and_clears_the_typed_bill(): void
    {
        $this->line($this->advance);

        $this->type()->set('linePhoto', 'limo_petty/demo.jpg')->call('addLine')->call('dropLine')
            ->assertDontSeeHtml(self::ASKED)
            ->assertSet('lineAmount', '')
            ->assertSet('lineDescription', '')
            ->assertSet('linePhoto', '');

        $this->assertSame(1, LimoPettyLine::query()->count());
    }

    public function test_another_drivers_bill_or_another_day_or_amount_is_not_asked_about(): void
    {
        $someone = LimoDriver::query()->create(['name' => 'Second Demo Driver']);
        $this->line($this->cash($someone));
        $this->expense($someone);
        $this->line($this->advance, amount: 7.501);
        $this->line($this->advance)->forceFill(['date' => '2026-10-12'])->save();
        $before = LimoPettyLine::query()->count();

        $this->type()->call('addLine')->assertHasNoErrors()->assertDontSeeHtml(self::ASKED);

        $this->assertSame($before + 1, LimoPettyLine::query()->count());
    }

    public function test_an_answer_never_carries_over_to_other_figures(): void
    {
        $this->line($this->advance);
        $this->line($this->advance, amount: 9);

        // Changed to figures that also look alike: "anyway" asks about the new ones.
        $page = $this->type()->call('addLine')->assertSeeHtml(self::ASKED)
            ->set('lineAmount', '9')
            ->assertDontSeeHtml(self::ASKED)
            ->call('addLineAnyway')
            ->assertSeeHtml(self::ASKED);
        $this->assertSame(2, LimoPettyLine::query()->count());

        // A change of date drops the question as well.
        $page->set('lineDate', '2026-10-20')->assertDontSeeHtml(self::ASKED)->assertSet('askedAbout', '');

        // "Anyway" pressed with no question on screen asks first.
        $this->type()->call('addLineAnyway')->assertSeeHtml(self::ASKED);
        $this->assertSame(2, LimoPettyLine::query()->count());
    }

    public function test_the_browser_cannot_write_the_confirmation(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $this->type()->set('askedAbout', '2026-10-11|7.500');
    }

    public function test_an_expense_of_his_on_no_cash_is_asked_about(): void
    {
        $expense = $this->expense($this->driver, 'parking');

        $this->type()->call('addLine')
            ->assertSeeHtml(self::ASKED)
            ->assertSee((string) $expense->reference)
            ->assertSee('Demo Petrol Station')
            ->assertSee('Not on a cash yet')
            ->assertSee('Different purpose');

        $this->assertSame(0, LimoPettyLine::query()->count());
    }

    public function test_a_bill_on_his_cash_and_its_expense_are_listed_once(): void
    {
        $expense = $this->expense($this->driver);
        $this->assertNotNull(app(PettyCash::class)->addExpenseAsReceipt($this->advance, $expense));

        $page = $this->type()->call('addLine')->assertSeeHtml(self::ASKED)->assertSee((string) $expense->reference)->assertSee('Same purpose');

        $this->assertSame(1, substr_count($page->html(), 'data-look-alike='));
    }

    public function test_two_names_of_the_owners_own_are_different_purposes(): void
    {
        LimoPettyCategory::query()->create(['name' => 'Demo flowers']);
        LimoPettyCategory::query()->create(['name' => 'Demo ribbons']);
        $this->line($this->advance, 'Demo flowers');

        $this->type(category: 'Demo ribbons')->call('addLine')->assertSee('Different purpose')->assertDontSee('Same purpose');
        $this->type(category: 'Demo flowers')->call('addLine')->assertSee('Same purpose')->assertDontSee('Different purpose');
    }

    public function test_an_expense_shows_the_one_it_may_repeat_with_a_link(): void
    {
        $first = $this->expense($this->driver);
        $second = $this->expense($this->driver, 'parking', 'Demo Garage');

        Livewire::test(ExpenseForm::class, ['id' => $second->id])
            ->assertSeeHtml(self::HINT)
            ->assertSee('Check: this bill may be entered twice.')
            ->assertSeeHtml('href="' . url('/app/limousine/expense/' . $first->id) . '"')
            ->assertSee((string) $first->reference)
            ->assertSee('Same driver, date and amount')
            ->assertSee('Different purpose');

        $third = $this->expense(null);
        Livewire::test(ExpenseForm::class, ['id' => $third->id])
            ->assertSee('Same supplier, date and amount')
            ->assertSee('Same purpose');
    }

    public function test_an_expense_like_no_other_shows_no_hint_until_it_is_changed_into_one(): void
    {
        $this->expense($this->driver);
        $mine = $this->expense($this->driver, amount: 3);

        $page = Livewire::test(ExpenseForm::class, ['id' => $mine->id])->assertDontSeeHtml(self::HINT);

        $mine->forceFill(['net_amount' => 7.5])->save();
        $page->dispatch('record-saved', id: $mine->id)->assertSeeHtml(self::HINT);

        Livewire::test(ExpenseForm::class)->assertOk()->assertDontSeeHtml(self::HINT);
    }

    public function test_a_pair_marked_different_shows_no_hint_on_either_bill(): void
    {
        $first = $this->expense($this->driver);
        $second = $this->expense($this->driver);
        foreach ([$first, $second] as $expense) {
            $this->assertNotNull(app(PettyCash::class)->addExpenseAsReceipt($this->advance, $expense));
        }
        Livewire::test(ExpenseForm::class, ['id' => $first->id])->assertSeeHtml(self::HINT);

        LimoPettyLine::query()->where('expense_id', $second->id)->update(['not_double_at' => now()]);

        Livewire::test(ExpenseForm::class, ['id' => $first->id])->assertDontSeeHtml(self::HINT);
        Livewire::test(ExpenseForm::class, ['id' => $second->id])->assertDontSeeHtml(self::HINT);
    }

    public function test_two_commissions_of_one_day_are_no_hint(): void
    {
        // Only Accounts may file a commission.
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'name' => 'Demo Owner']));
        $this->expense(null, LimoExpense::CATEGORY_COMMISSION, 'Demo Agent');
        $second = $this->expense(null, LimoExpense::CATEGORY_COMMISSION, 'Demo Agent');

        Livewire::test(ExpenseForm::class, ['id' => $second->id])->assertDontSeeHtml(self::HINT);
    }

    public function test_a_new_expense_opens_on_its_own_page_once_saved(): void
    {
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();

        // The page hands the form no place to go back to, so the form opens the saved record.
        $html = (string) $this->get('/app/limousine/expense/new')->assertOk()->getContent();
        $this->assertStringContainsString('&quot;redirectTo&quot;:&quot;&quot;', $html);

        Livewire::test(FormView::class, ['model' => LimoExpense::class, 'modelKey' => 'limousine.expense', 'title' => 'New expense'])
            ->set('baseUrl', url('/app/limousine/expense/new'))
            ->set('form.date', '2026-10-11')->set('form.category', 'fuel')
            ->set('form.net_amount', '7.5')->set('form.vat_rate', '0')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(url('/app/limousine/expense/' . LimoExpense::query()->sole()->id));
    }

    public function test_scan_a_bill_says_what_the_saved_bill_was_for(): void
    {
        $bill = ['reference' => 'RF/L/EXP900', 'url' => '#', 'date' => '11-Oct-26', 'payee' => 'Demo Garage', 'amount' => 7.5];
        $view = 'limousine::partials.scan-saved-bill';

        $this->view($view, ['bill' => $bill + ['purpose' => BillLookAlikes::purpose($this->expense(null, 'parking'))], 'reason' => ''])->assertSee('Parking');
        // A page left open since before this change holds rows without a purpose.
        $this->view($view, ['bill' => $bill, 'reason' => ''])->assertSee('Demo Garage');
    }
}
