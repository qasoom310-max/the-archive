<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Exceptions\RecordInUseException;
use App\Erp\Modules\ModuleManager;
use App\Livewire\Views\ListView;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyLine;
use Modules\Limousine\Services\PettyCash;
use Tests\TestCase;

/**
 * A bill deleted in Expenses comes off the driver's petty cash too (the
 * owner's rule, 2026-12-31). It used to stay there without its number, still
 * counted against him. A bill inside a closed petty cash cannot be deleted.
 */
final class LimoExpenseDeleteLeavesCashTest extends TestCase
{
    use DatabaseMigrations;

    private LimoDriver $driver;

    private LimoPettyAdvance $advance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'name' => 'Amal Owner']));
        app(ModuleManager::class)->install('limousine');
        $this->driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        $this->advance = LimoPettyAdvance::query()->create(['driver_id' => $this->driver->id, 'amount' => 100, 'date' => '2026-10-03']);
    }

    /** A bill of his, saved in Expenses and counted on his cash. */
    private function billOnHisCash(float $amount, string $date = '2026-10-11'): LimoExpense
    {
        $expense = LimoExpense::query()->create(['date' => $date, 'category' => 'fuel', 'payee' => 'Demo Petrol Station',
            'net_amount' => $amount, 'vat_rate' => 0, 'driver_id' => $this->driver->id]);
        if (! LimoPettyLine::query()->where('expense_id', $expense->id)->exists()) {
            $this->assertNotNull(app(PettyCash::class)->addExpenseAsReceipt($this->advance, $expense));
        }

        return $expense;
    }

    private function billsOnHisCash(): float
    {
        return round((float) app(PettyCash::class)->driverAccount((int) $this->driver->id)['bills'], 3);
    }

    public function test_deleting_a_bill_in_expenses_takes_it_off_his_cash(): void
    {
        $copy = $this->billOnHisCash(17.446);
        $kept = $this->billOnHisCash(17.446);
        $this->assertSame(34.892, $this->billsOnHisCash());

        $copy->delete();

        $this->assertSame(17.446, $this->billsOnHisCash());
        $this->assertSame(0, LimoPettyLine::query()->whereNull('expense_id')->count());
        $this->assertSame([(int) $kept->id], LimoPettyLine::query()->pluck('expense_id')->map(static fn ($id): int => (int) $id)->all());

        // Who deleted which bill is on record, with its number.
        $log = ActivityLog::query()->where('action', 'petty_bill_removed')->sole();
        $this->assertSame(PettyCash::DELETED_IN_EXPENSES, $log->description);
        $this->assertSame('Amal Owner', $log->user_name);
        $this->assertStringContainsString((string) $copy->reference, (string) $log->subject);
        $this->assertStringContainsString('Sam Driver', (string) $log->subject);
        $this->assertStringContainsString('17.446', (string) $log->subject);
    }

    public function test_the_expenses_list_delete_does_the_same(): void
    {
        $copy = $this->billOnHisCash(30.269);
        $this->billOnHisCash(12);

        Livewire::test(ListView::class, ['model' => LimoExpense::class, 'modelKey' => 'limousine.expense'])
            ->set('selected', [$copy->id])
            ->call('bulkDelete')
            ->assertHasNoErrors();

        $this->assertSame(12.0, $this->billsOnHisCash());
        $this->assertSame(1, LimoPettyLine::query()->count());
        $this->assertSame(1, LimoExpense::query()->count());
    }

    public function test_a_bill_inside_a_closed_petty_cash_is_not_deleted(): void
    {
        $inside = $this->billOnHisCash(20.465);
        $this->assertNotNull(app(PettyCash::class)->close((int) $this->driver->id, 'Amal Owner'));
        $open = $this->billOnHisCash(5, '2026-11-02');

        try {
            $inside->delete();
            $this->fail('A bill inside a closing was deleted.');
        } catch (RecordInUseException $e) {
            $this->assertStringContainsString((string) $inside->reference, $e->getMessage());
            $this->assertStringContainsString('Sam Driver', $e->getMessage());
            $this->assertStringContainsString((string) $this->advance->reference, $e->getMessage());
        }
        $this->assertNotNull(LimoExpense::query()->find($inside->id));
        $this->assertSame(1, LimoPettyLine::query()->where('expense_id', $inside->id)->count());

        // On the list the reason is shown and nothing of the selection goes,
        // not even the open bill picked with it.
        Livewire::test(ListView::class, ['model' => LimoExpense::class, 'modelKey' => 'limousine.expense'])
            ->set('selected', [$open->id, $inside->id])
            ->call('bulkDelete')
            ->assertHasErrors('selected')
            ->assertSee('is inside a closed petty cash');
        $this->assertSame(2, LimoExpense::query()->count());
        $this->assertSame(2, LimoPettyLine::query()->whereNotNull('expense_id')->count());
        $this->assertSame(0, ActivityLog::query()->where('action', 'petty_bill_removed')->count());
    }

    public function test_delete_the_bill_on_his_page_still_logs_once(): void
    {
        $bill = $this->billOnHisCash(9.5);
        $line = LimoPettyLine::query()->where('expense_id', $bill->id)->sole();

        $this->assertTrue(app(PettyCash::class)->removeBill($line, 'Amal Owner', true));

        $this->assertSame(0, LimoExpense::query()->count());
        $this->assertSame(0, LimoPettyLine::query()->count());
        $this->assertSame(['Bill deleted from Expenses too'], ActivityLog::query()->where('action', 'petty_bill_removed')->pluck('description')->all());
    }

    public function test_an_expense_on_no_cash_is_deleted_as_before(): void
    {
        $plain = LimoExpense::query()->create(['date' => '2026-10-11', 'category' => 'fuel', 'net_amount' => 4, 'vat_rate' => 0]);
        $plain->delete();

        $this->assertSame(0, LimoExpense::query()->count());
        $this->assertSame(0, ActivityLog::query()->where('action', 'petty_bill_removed')->count());
    }

    public function test_bills_deleted_before_this_rule_are_cleaned_once(): void
    {
        $stays = $this->billOnHisCash(11);
        // As it was on live: deleted in Expenses, left on his cash without its number.
        $left = LimoPettyLine::query()->create(['advance_id' => $this->advance->id, 'date' => '2026-10-15', 'amount' => 16.941,
            'category' => 'Fuel', 'description' => 'Demo Petrol Station · ' . LimoExpense::REFERENCE_PREFIX . '9001']);
        $noShop = LimoPettyLine::query()->create(['advance_id' => $this->advance->id, 'date' => '2026-10-16', 'amount' => 2,
            'category' => 'Fuel', 'description' => LimoExpense::REFERENCE_PREFIX . '9002']);
        // Never touched: typed by hand, inside a closing, or a number that is still in Expenses.
        $typed = LimoPettyLine::query()->create(['advance_id' => $this->advance->id, 'date' => '2026-10-04', 'amount' => 10,
            'category' => 'Fuel', 'description' => 'FUEL']);
        $blank = LimoPettyLine::query()->create(['advance_id' => $this->advance->id, 'date' => '2026-10-05', 'amount' => 1, 'category' => 'Fuel']);
        $closed = LimoPettyLine::query()->create(['advance_id' => $this->advance->id, 'date' => '2026-10-06', 'amount' => 85,
            'category' => 'Tolls', 'description' => 'Demo Causeway · ' . LimoExpense::REFERENCE_PREFIX . '9003', 'locked_at' => now()]);
        $numberLives = LimoPettyLine::query()->create(['advance_id' => $this->advance->id, 'date' => '2026-10-07', 'amount' => 3,
            'category' => 'Fuel', 'description' => 'Demo Petrol Station · ' . (string) $stays->reference]);

        $migration = require base_path('Modules/Limousine/database/migrations/2026_12_31_950118_drop_petty_bills_deleted_in_expenses.php');
        $migration->up();
        $migration->up();

        $this->assertNull(LimoPettyLine::query()->find($left->id));
        $this->assertNull(LimoPettyLine::query()->find($noShop->id));
        foreach ([$typed, $blank, $closed, $numberLives] as $line) {
            $this->assertNotNull(LimoPettyLine::query()->find($line->id));
        }
        $this->assertSame(1, LimoPettyLine::query()->where('expense_id', $stays->id)->count());
        $this->assertSame(1, LimoExpense::query()->count());

        $logs = ActivityLog::query()->where('action', 'petty_bill_removed')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame(PettyCash::DELETED_IN_EXPENSES, $logs[0]->description);
        $this->assertStringContainsString(LimoExpense::REFERENCE_PREFIX . '9001', (string) $logs[0]->subject);
        $this->assertStringContainsString('Sam Driver', (string) $logs[0]->subject);
        $this->assertStringContainsString('16.941', (string) $logs[0]->subject);
    }
}
