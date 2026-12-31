<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Limousine\Http\Controllers\ExpenseBillController;
use Modules\Limousine\Livewire\ExpenseScan;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoDriverBill;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Services\BillScanner;
use Modules\Limousine\Services\DriverBillDuplicates;
use Modules\Limousine\Support\BillReader;
use Modules\Limousine\Support\PrintedBillDate;
use Modules\WhatsApp\Models\AssistantConfiguration;
use Tests\TestCase;

/**
 * The owner, 2026-12-31: "if the reader cannot read the date it must not
 * enter any value: the team accept whatever is entered, even a mistake."
 *
 * So Scan a bill never fills the date box with a guess. The reader's date is
 * kept only when it says it is sure AND the characters it copied from the
 * paper say the same date; otherwise the box is empty (never today), and the
 * bill is not saved until a person types the date from the paper.
 */
final class LimoScanDateNotGuessedTest extends TestCase
{
    use DatabaseMigrations;

    private const NOTE = 'The date could not be read for sure, so the date box is left empty. Type it from the paper.';

    private const OLD_NOTE = 'The date could not be read, so today is entered.';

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

    /**
     * What the scanner makes of a reading.
     *
     * @return array<string, mixed>
     */
    private function draft(string $date, string $printed, bool $certain): array
    {
        return (new BillScanner())->draft([
            'readable' => true, 'date' => $date, 'date_printed' => $printed, 'date_certain' => $certain,
            'payee' => 'Demo Petrol Station', 'bill_no' => '', 'category' => 'fuel',
            'net_amount' => 0.0, 'vat_amount' => 0.0, 'total' => 6.0, 'currency' => 'BHD', 'description' => '',
        ]);
    }

    /** The reader answers this for every photo; the upload parks the scan and gives its token. */
    private function scan(string $date, string $printed, bool $certain): string
    {
        app()->instance(BillReader::class, new class ($date, $printed, $certain) implements BillReader {
            public function __construct(private string $date, private string $printed, private bool $certain)
            {
            }

            public function read(string $apiKey, string $model, string $image, string $mime): array
            {
                return ['readable' => true, 'date' => $this->date, 'date_printed' => $this->printed, 'date_certain' => $this->certain,
                    'payee' => 'Demo Petrol Station', 'bill_no' => '', 'category' => 'fuel',
                    'net_amount' => 0.0, 'vat_amount' => 0.0, 'total' => 6.0, 'currency' => 'BHD', 'description' => ''];
            }
        });

        return (string) $this->post('/app/limousine/expense/scan', ['file' => UploadedFile::fake()->image('bill.jpg', 600, 800)])
            ->assertOk()->json('token');
    }

    public function test_printed_characters_are_read_by_fixed_rules(): void
    {
        $reads = [
            '24/10/2026' => '2026-10-24',
            '24-10-26' => '2026-10-24',
            '24.10.2026 14:35' => '2026-10-24',
            'Date: 4/9/2026' => '2026-09-04',
            '2026-10-24' => '2026-10-24',
            '2026/10/24 09:05:11' => '2026-10-24',
            // Arabic-Indic digits.
            '٢٤/١٠/٢٠٢٦' => '2026-10-24',
            // The month by name, in either language and either order.
            '24 Oct 2026' => '2026-10-24',
            '24-OCT-26' => '2026-10-24',
            'Sat 24th of October 2026' => '2026-10-24',
            'Oct 24, 2026' => '2026-10-24',
            '24 أكتوبر 2026' => '2026-10-24',
            '٣ إبريل ٢٠٢٦' => '2026-04-03',
            // A till that prints the month first shows itself when the second number cannot be a month.
            '10/24/2026' => '2026-10-24',
        ];
        foreach ($reads as $printed => $date) {
            $this->assertSame($date, PrintedBillDate::parse((string) $printed), (string) $printed);
        }

        // Not a full day, month and year: no date.
        foreach (['', '   ', '24/10', '24 Oct', 'October 2026', 'Oct 2026', 'Oct-26', '10/2026', '24/10/202', '31/02/2026', '2026-13-01', '14:35', 'yesterday', 'Invoice 12345',
            // A time is not a year: these print no year at all.
            '24 Oct 14:35', 'Oct 24 14:35', '24/10 14:26'] as $printed) {
            $this->assertNull(PrintedBillDate::parse($printed), $printed);
        }
    }

    public function test_the_date_is_kept_only_when_every_check_agrees(): void
    {
        // Sure, and the printed characters say the same date: kept, nothing to look at.
        $sure = $this->draft('2026-12-20', '20/12/2026', true);
        $this->assertSame(['2026-12-20', []], [$sure['date'], $sure['check']]);
        $this->assertSame('2026-12-20', $this->draft('2026-12-20', '٢٠/١٢/٢٦', true)['date']);

        $empty = [
            'the reader is not sure' => ['2026-12-20', '20/12/2026', false],
            'no date at all' => ['', '', false],
            'sure, but copied no printed characters' => ['2026-12-20', '', true],
            // The year was not printed: the reader filled one in.
            'a year that is not on the paper' => ['2026-12-20', '20/12', true],
            'the paper says another year' => ['2026-12-20', '20/12/2025', true],
            'the paper says another day' => ['2026-12-20', '02/12/2026', true],
            // Today in place of a date that is not there.
            'today, with nothing printed' => ['2026-12-31', '', true],
            'after today' => ['2027-03-12', '12/03/2027', true],
            'more than two years back' => ['2024-06-01', '01/06/2024', true],
            'not a real day' => ['2026-02-31', '31/02/2026', true],
            'not a date' => ['20 December', '20 December', true],
        ];
        foreach ($empty as $why => [$date, $printed, $certain]) {
            $draft = $this->draft($date, $printed, $certain);
            $this->assertSame('', $draft['date'], $why);
            $this->assertSame([self::NOTE], $draft['check'], $why);
        }
    }

    public function test_an_unread_date_leaves_the_box_empty_and_the_bill_waits_for_a_typed_date(): void
    {
        $page = Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->scan('2026-12-20', '20/12', true))
            ->assertSet('date', '')
            ->assertSet('dateUnread', true)
            ->assertSee(self::NOTE)
            ->assertSeeHtml('data-scan-date-unread')
            ->assertSee('Type the date from the paper: day, month and year.')
            ->assertSee('The date on the photo could not be read for sure, so nothing is filled in.')
            ->assertDontSee(self::OLD_NOTE);

        // Not saved without a date, by either button.
        $page->call('save')->assertHasErrors(['date' => 'required'])->assertSee('Type the date from the paper: day, month and year.');
        $page->call('saveAndNext')->assertHasErrors(['date' => 'required']);
        $this->assertSame(0, LimoExpense::query()->count());

        // Typed from the paper: the red box and the note go, and it saves under that date.
        $page->set('date', '2026-12-20')
            ->assertDontSeeHtml('data-scan-date-unread')
            ->assertDontSee(self::NOTE)
            ->call('save')->assertHasNoErrors();
        $this->assertSame('2026-12-20', LimoExpense::query()->sole()->date?->toDateString());
    }

    public function test_a_date_read_for_sure_is_still_filled_in(): void
    {
        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->scan('2026-12-20', '20-Dec-26', true))
            ->assertSet('date', '2026-12-20')
            ->assertSet('dateUnread', false)
            ->assertDontSeeHtml('data-scan-date-unread')
            ->assertDontSee(self::NOTE)
            ->call('save')->assertHasNoErrors();
        $this->assertSame('2026-12-20', LimoExpense::query()->sole()->date?->toDateString());
    }

    /** A driver's photo read in Arabic, checked by someone working in English: the note still goes once the date is typed. */
    public function test_the_note_goes_whichever_language_it_was_written_in(): void
    {
        $arabic = BillScanner::dateNotRead('ar');
        $this->assertNotSame(self::NOTE, $arabic);
        $driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        $bill = LimoDriverBill::query()->create(['driver_id' => $driver->id, 'photo_path' => 'limo_expense_bills/drivers/ar.jpg',
            'draft' => ['date' => '', 'payee' => 'Demo Petrol Station', 'category' => 'fuel', 'currency' => 'BHD', 'net_amount' => 6, 'vat_rate' => 0, 'notes' => '', 'check' => [$arabic]]]);

        Livewire::withQueryParams(['bill' => (string) $bill->id])->test(ExpenseScan::class)
            ->assertSee($arabic)
            ->set('date', '2026-12-28')
            ->assertDontSee($arabic);
    }

    /** A typed date is still checked like any other: a year back is asked about. */
    public function test_a_typed_date_is_still_checked(): void
    {
        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->scan('', '', false))
            ->assertSet('date', '')
            ->set('date', '2025-12-20')
            ->assertSeeHtml('data-scan-date-check="old"')
            ->call('save')->assertHasErrors('dateConfirmed');
        $this->assertSame(0, LimoExpense::query()->count());
    }

    public function test_a_drivers_photo_that_was_not_read_gets_no_date_either(): void
    {
        $driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        $bill = LimoDriverBill::query()->create(['driver_id' => $driver->id, 'photo_path' => 'limo_expense_bills/drivers/a.jpg']);

        $page = Livewire::withQueryParams(['bill' => (string) $bill->id])->test(ExpenseScan::class)
            ->assertSet('billId', $bill->id)
            ->assertSet('date', '')
            ->assertSeeHtml('data-scan-date-unread')
            ->set('net_amount', '6')->set('originalReceived', true)
            ->call('save')->assertHasErrors(['date' => 'required']);
        $this->assertSame(0, LimoExpense::query()->count());

        $page->set('date', '2026-12-28')->call('save')->assertHasNoErrors();
        $this->assertSame('2026-12-28', LimoExpense::query()->sole()->date?->toDateString());
    }

    /**
     * Photos sent before this rule still wait with the day they were sent as
     * their date, and a note saying the date was not read. That date is taken
     * out when the bill is opened, whichever language the note was written in.
     */
    public function test_a_waiting_bill_whose_date_was_filled_with_today_is_opened_empty(): void
    {
        $driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        foreach ([self::OLD_NOTE, 'تعذّرت قراءة التاريخ، فأُدخل تاريخ اليوم.'] as $i => $oldNote) {
            $bill = LimoDriverBill::query()->create(['driver_id' => $driver->id, 'photo_path' => 'limo_expense_bills/drivers/old' . $i . '.jpg',
                'draft' => ['date' => '2026-12-29', 'payee' => 'Demo Petrol Station', 'category' => 'fuel', 'currency' => 'BHD',
                    'net_amount' => 6 + $i, 'vat_rate' => 0, 'notes' => '', 'check' => ['Another thing to look at twice.', $oldNote]]]);

            // Every other note is kept; only the date and its note change.
            Livewire::withQueryParams(['bill' => (string) $bill->id])->test(ExpenseScan::class)
                ->assertSet('date', '')
                ->assertSet('dateUnread', true)
                ->assertSet('check', ['Another thing to look at twice.', self::NOTE])
                ->assertSeeHtml('data-scan-date-unread');
        }

        // A waiting bill whose date WAS read keeps it.
        $read = LimoDriverBill::query()->create(['driver_id' => $driver->id, 'photo_path' => 'limo_expense_bills/drivers/read.jpg',
            'draft' => ['date' => '2026-12-29', 'payee' => 'Demo Petrol Station', 'category' => 'fuel', 'currency' => 'BHD', 'net_amount' => 6, 'vat_rate' => 0, 'notes' => '', 'check' => []]]);
        Livewire::withQueryParams(['bill' => (string) $read->id])->test(ExpenseScan::class)
            ->assertSet('date', '2026-12-29')->assertDontSeeHtml('data-scan-date-unread');
    }

    /** The same for a scan parked minutes before the rule arrived. */
    public function test_a_parked_scan_whose_date_was_filled_with_today_is_opened_empty(): void
    {
        $token = str_repeat('a', 40);
        Cache::put(ExpenseBillController::cacheKey($token), [
            'user' => Auth::id(), 'path' => BillScanner::FOLDER . '/parked.jpg', 'hash' => str_repeat('b', 64),
            'draft' => ['check' => [self::OLD_NOTE], 'date' => '2026-12-31', 'category' => 'fuel', 'currency' => 'BHD',
                'payee' => 'Demo Petrol Station', 'net_amount' => 6.0, 'vat_rate' => 0, 'notes' => '', 'bill_no' => ''],
        ], now()->addMinutes(10));

        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $token)
            ->assertSet('date', '')
            ->assertSet('check', [self::NOTE])
            ->assertSeeHtml('data-scan-date-unread');
    }

    /** Two photos with no date read are not "the same day": only a bill number makes them one bill. */
    public function test_two_unread_dates_are_not_the_same_day(): void
    {
        $driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        $draft = ['date' => '', 'payee' => 'Demo Petrol Station', 'category' => 'fuel', 'currency' => 'BHD', 'net_amount' => 6, 'vat_rate' => 0, 'notes' => '', 'check' => [], 'bill_no' => ''];
        $first = LimoDriverBill::query()->create(['driver_id' => $driver->id, 'photo_path' => 'one.jpg', 'draft' => $draft]);
        $second = LimoDriverBill::query()->create(['driver_id' => $driver->id, 'photo_path' => 'two.jpg', 'draft' => $draft]);

        $guard = app(DriverBillDuplicates::class);
        $this->assertSame([], $guard->lookalikes($second));

        // The same printed number is still the same bill.
        $first->forceFill(['draft' => ['bill_no' => 'INV-100'] + $draft])->save();
        $second->forceFill(['draft' => ['bill_no' => 'INV-100'] + $draft])->save();
        $this->assertCount(1, $guard->lookalikes($second->refresh()));

        // Nor is the day two photos were sent on, when that is all their "date" is.
        $sentToday = ['date' => '2026-12-31', 'check' => [self::OLD_NOTE], 'bill_no' => ''] + $draft;
        $first->forceFill(['draft' => $sentToday])->save();
        $second->forceFill(['draft' => $sentToday])->save();
        $this->assertSame([], $guard->lookalikes($second->refresh()));
    }
}
