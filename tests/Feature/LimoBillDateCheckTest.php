<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Limousine\Livewire\ExpenseScan;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyLine;
use Modules\Limousine\Services\BillScanner;
use Modules\Limousine\Services\PettyCash;
use Modules\Limousine\Support\BillDateCheck;
use Modules\Limousine\Support\BillReader;
use Modules\WhatsApp\Models\AssistantConfiguration;
use Tests\TestCase;

/**
 * A bill's date is settled before it is saved, and stays in step afterwards:
 * a date a year back (the year read wrongly) is asked about on Scan a bill,
 * a date after today is never saved, and a date corrected later in Expenses
 * moves the bill on the driver's cash with it.
 */
final class LimoBillDateCheckTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-31 10:00:00');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
        app(ModuleManager::class)->install('whatsapp');
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
        AssistantConfiguration::query()->create(['ai_api_key' => 'sk-test', 'enabled' => false]);
        Storage::fake(BillScanner::DISK);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The reader finds this date on the photo. */
    private function scanDated(string $date): string
    {
        app()->instance(BillReader::class, new class ($date) implements BillReader {
            public function __construct(private string $date)
            {
            }

            public function read(string $apiKey, string $model, string $image, string $mime): array
            {
                return ['readable' => true, 'date' => $this->date, 'date_printed' => Carbon::parse($this->date)->format('d/m/Y'), 'date_certain' => true,
                    'payee' => 'Demo Valet Parking', 'bill_no' => '', 'category' => 'parking',
                    'net_amount' => 0.0, 'vat_amount' => 0.0, 'total' => 4.5, 'currency' => 'BHD', 'description' => ''];
            }
        });

        return (string) $this->post('/app/limousine/expense/scan', ['file' => UploadedFile::fake()->image('bill.jpg', 600, 800)])
            ->assertOk()->json('token');
    }

    public function test_the_rules(): void
    {
        $today = Carbon::parse('2026-12-31');

        // Inside three months: nothing to ask.
        $this->assertNull(BillDateCheck::problem('2026-12-31', $today));
        $this->assertNull(BillDateCheck::problem('2026-10-05', $today));
        $this->assertSame([], BillDateCheck::fixes('2026-10-05', $today));
        // Tomorrow passes (the office and the server do not share a midnight); later does not.
        $this->assertNull(BillDateCheck::problem('2027-01-01', $today));
        $this->assertSame(BillDateCheck::FUTURE, BillDateCheck::problem('2027-01-02', $today));

        // The year read a year back: the same day this year is offered.
        $this->assertSame(BillDateCheck::OLD, BillDateCheck::problem('2025-10-24', $today));
        $this->assertSame(['2026-10-24'], BillDateCheck::fixes('2025-10-24', $today));
        // The day and the month swapped: 6 October read as 10 June.
        $this->assertSame(['2026-10-06'], BillDateCheck::fixes('2026-06-10', Carbon::parse('2026-11-19')));
        // Early January: a December bill read under the new year belongs to last year.
        $this->assertSame(['2026-12-20'], BillDateCheck::fixes('2027-12-20', Carbon::parse('2027-01-05')));
        // Nothing believable to offer: the person types the date.
        $this->assertSame(BillDateCheck::OLD, BillDateCheck::problem('2026-03-15', $today));
        $this->assertSame([], BillDateCheck::fixes('2026-03-15', $today));
        // Not a date at all is the form's own business.
        $this->assertNull(BillDateCheck::problem('', $today));
        $this->assertNull(BillDateCheck::problem('2026-02-30', $today));
    }

    public function test_a_bill_read_a_year_back_is_not_saved_until_its_date_is_settled(): void
    {
        $page = Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->scanDated('2025-10-24'))
            ->assertSet('date', '2025-10-24')
            ->assertSeeHtml('data-scan-date-check="old"')
            ->assertSee('This date is more than 3 months ago: 24 October 2025.')
            ->assertSeeHtml('data-scan-date-fix="2026-10-24"')
            ->assertSee('Change it to 24 October 2026')
            ->call('save')->assertHasErrors('dateConfirmed');
        $this->assertSame(0, LimoExpense::query()->count());

        // A date the screen did not offer changes nothing.
        $page->call('useDate', '2026-12-01')->assertSet('date', '2025-10-24');

        // One press puts the year right, the question goes away, and it saves.
        $page->call('useDate', '2026-10-24')->assertSet('date', '2026-10-24')
            ->assertDontSeeHtml('data-scan-date-check')
            ->call('save')->assertHasNoErrors();
        $this->assertSame('2026-10-24', LimoExpense::query()->sole()->date?->toDateString());
    }

    public function test_a_bill_that_really_is_old_is_saved_on_the_persons_word(): void
    {
        $page = Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->scanDated('2025-10-24'))
            ->set('dateConfirmed', true);

        // The word was for THAT date: another old date is asked about again.
        $page->set('date', '2025-09-01')->assertSet('dateConfirmed', false)
            ->call('save')->assertHasErrors('dateConfirmed');

        $page->set('dateConfirmed', true)->call('save')->assertHasNoErrors();
        $this->assertSame('2025-09-01', LimoExpense::query()->sole()->date?->toDateString());
    }

    public function test_a_date_after_today_is_never_saved(): void
    {
        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->scanDated('2026-12-30'))
            ->assertDontSeeHtml('data-scan-date-check')
            ->set('date', '2027-03-12')
            ->assertSeeHtml('data-scan-date-check="future"')
            ->assertDontSeeHtml('data-scan-date-confirm')
            ->set('dateConfirmed', true)
            ->call('save')->assertHasErrors('date');
        $this->assertSame(0, LimoExpense::query()->count());
    }

    public function test_correcting_the_date_in_expenses_moves_the_bill_on_the_drivers_cash(): void
    {
        $driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        $advance = LimoPettyAdvance::query()->create(['driver_id' => $driver->id, 'amount' => 100, 'date' => '2026-10-03']);
        $expense = LimoExpense::query()->create(['date' => '2025-10-24', 'category' => 'parking', 'payee' => 'Demo Valet Parking',
            'net_amount' => 4.5, 'vat_rate' => 0, 'driver_id' => $driver->id]);
        $line = app(PettyCash::class)->addExpenseAsReceipt($advance, $expense);
        $this->assertNotNull($line);
        $this->assertSame('2025-10-24', $line->date?->toDateString());

        $expense->update(['date' => '2026-10-24']);
        $this->assertSame('2026-10-24', $line->refresh()->date?->toDateString());
        // His statement lists it under the corrected day.
        $rows = app(PettyCash::class)->driverStatement((int) $driver->id)['rows'];
        $this->assertSame(['2026-10-03', '2026-10-24'], array_column($rows, 'date'));

        // After a closing the money is locked, the date is not.
        $line->forceFill(['locked_at' => now()])->save();
        $expense->update(['date' => '2026-10-25', 'net_amount' => 9]);
        $line->refresh();
        $this->assertSame('2026-10-25', $line->date?->toDateString());
        $this->assertSame(4.5, (float) $line->amount);
    }

    public function test_bills_corrected_before_this_are_put_right_once(): void
    {
        $driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        $advance = LimoPettyAdvance::query()->create(['driver_id' => $driver->id, 'amount' => 100, 'date' => '2026-10-03']);
        $make = static fn (string $date): LimoExpense => LimoExpense::query()->create(['date' => $date, 'category' => 'parking',
            'net_amount' => 4.5, 'vat_rate' => 0, 'driver_id' => $driver->id]);
        $stale = app(PettyCash::class)->addExpenseAsReceipt($advance, $make('2026-10-24'));
        $right = app(PettyCash::class)->addExpenseAsReceipt($advance, $make('2026-11-02'));
        // A bill typed on the petty cash page has no expense to follow.
        $typed = LimoPettyLine::query()->create(['advance_id' => $advance->id, 'date' => '2026-11-05', 'amount' => 3, 'category' => 'Parking']);
        $this->assertNotNull($stale);
        $this->assertNotNull($right);
        // As it was on live: the bill on his cash kept the year it was first read as.
        $wrong = str_replace('2026-10-24', '2025-10-24', (string) DB::table('limo_petty_lines')->where('id', $stale->id)->value('date'));
        DB::table('limo_petty_lines')->where('id', $stale->id)->update(['date' => $wrong]);
        $before = DB::table('limo_petty_lines')->where('id', $right->id)->value('updated_at');

        $migration = require base_path('Modules/Limousine/database/migrations/2026_12_31_950116_petty_bill_dates_follow_their_expense.php');
        $migration->up();
        $migration->up();

        $this->assertSame('2026-10-24', $stale->refresh()->date?->toDateString());
        // Stored exactly as the expense stores it.
        $this->assertSame(DB::table('limo_expenses')->where('id', $stale->expense_id)->value('date'), DB::table('limo_petty_lines')->where('id', $stale->id)->value('date'));
        $this->assertSame('2026-11-02', $right->refresh()->date?->toDateString());
        $this->assertSame($before, DB::table('limo_petty_lines')->where('id', $right->id)->value('updated_at'));
        $this->assertSame('2026-11-05', $typed->refresh()->date?->toDateString());
        $this->assertSame(4.5, (float) $stale->amount);
    }
}
