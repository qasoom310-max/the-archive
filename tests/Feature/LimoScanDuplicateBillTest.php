<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Limousine\Livewire\ExpenseScan;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoDriverBill;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyLine;
use Modules\Limousine\Services\BillScanner;
use Modules\Limousine\Services\ScannedBillDuplicates;
use Modules\Limousine\Support\BillReader;
use Modules\Limousine\Support\DriverBillLink;
use Modules\WhatsApp\Models\AssistantConfiguration;
use Tests\TestCase;

/**
 * The same bill is never entered twice: the very same photo or the same bill
 * number is refused, and a bill with the same date and total (from the same
 * supplier, or for the same driver) is saved only once somebody says it is a
 * different bill. A pile entered again is stopped after two repeats.
 */
final class LimoScanDuplicateBillTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
        app(ModuleManager::class)->install('whatsapp');
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
        AssistantConfiguration::query()->create(['ai_api_key' => 'sk-test', 'enabled' => false]);
        Storage::fake(BillScanner::DISK);
        $this->reads();
    }

    /** The reader finds this on every photo. */
    private function reads(string $billNo = '', string $payee = 'Demo Station', float $total = 22.0): void
    {
        app()->instance(BillReader::class, new class ($billNo, $payee, $total) implements BillReader {
            public function __construct(private string $billNo, private string $payee, private float $total)
            {
            }

            public function read(string $apiKey, string $model, string $image, string $mime): array
            {
                return ['readable' => true, 'date' => now()->toDateString(), 'date_printed' => now()->format('d/m/Y'), 'date_certain' => true, 'payee' => $this->payee, 'bill_no' => $this->billNo, 'category' => 'fuel',
                    'net_amount' => 0.0, 'vat_amount' => 0.0, 'total' => $this->total, 'currency' => 'BHD', 'description' => ''];
            }
        });
    }

    private function upload(int $width = 600): string
    {
        return (string) $this->post('/app/limousine/expense/scan', ['file' => UploadedFile::fake()->image('bill.jpg', $width, 800)])
            ->assertOk()->json('token');
    }

    public function test_the_bill_number_and_photo_are_kept_with_the_expense(): void
    {
        $this->reads('INV-0042');
        $token = $this->upload();

        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $token)
            ->assertSet('bill_no', 'INV-0042')
            ->assertDontSeeHtml('data-scan-duplicate')
            ->call('save')->assertHasNoErrors();

        $expense = LimoExpense::query()->sole();
        $this->assertSame(['INV-0042', 'inv0042'], [$expense->bill_no, $expense->bill_no_key]);
        $this->assertSame(64, strlen((string) $expense->bill_hash));
        $this->get('/app/limousine/expense/' . $expense->id)->assertOk()->assertSeeHtml('data-expense-bill-no')->assertSee('INV-0042');
    }

    public function test_the_very_same_photo_is_refused_before_it_is_read(): void
    {
        $photo = UploadedFile::fake()->image('bill.jpg', 500, 700);
        $bytes = (string) $photo->get();
        $token = (string) $this->post('/app/limousine/expense/scan', ['file' => $photo])->json('token');
        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $token)->call('save')->assertHasNoErrors();
        $files = count(Storage::disk(BillScanner::DISK)->allFiles());

        $this->postJson('/app/limousine/expense/scan', ['file' => UploadedFile::fake()->createWithContent('again.jpg', $bytes)])
            ->assertStatus(409)
            ->assertJsonFragment(['message' => 'This bill has already been scanned. It was saved as expense ' . LimoExpense::query()->sole()->reference . ' of ' . now()->format('j-M-y') . '.']);

        // Nothing kept from the second try.
        $this->assertCount($files, Storage::disk(BillScanner::DISK)->allFiles());
        $this->assertSame(1, LimoExpense::query()->count());
    }

    public function test_the_same_bill_number_from_the_same_supplier_cannot_be_saved_again(): void
    {
        $this->reads('INV-0042');
        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->upload(600))->call('save')->assertHasNoErrors();

        // A new photo of the same bill, read with the number spaced differently
        // and on another date: still the same bill.
        $this->reads('inv 0042', 'DEMO STATION', 30.0);
        $page = Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->upload(610))
            ->assertSee('This bill has already been scanned.')
            ->assertSeeHtml('data-scan-duplicate="blocked"')
            ->assertSee('The same bill number is already saved.')
            // Saying it is different does not get past the same number.
            ->set('notDuplicate', true)
            ->call('save')->assertHasErrors('duplicate')
            ->call('saveAndNext')->assertHasErrors('duplicate');

        $this->assertSame(1, LimoExpense::query()->count());

        // A misread number, corrected on screen, frees it.
        $page->set('bill_no', 'INV-0043')->call('save')->assertHasNoErrors();
        $this->assertSame(2, LimoExpense::query()->count());
    }

    public function test_the_same_supplier_date_and_total_needs_a_persons_word(): void
    {
        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->upload(600))->call('save')->assertHasNoErrors();

        $page = Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->upload(610))
            ->assertSee('This bill may already have been scanned.')
            ->assertSeeHtml('data-scan-duplicate="confirm"')
            ->assertSee(LimoExpense::query()->sole()->reference)
            ->call('save')->assertHasErrors('notDuplicate');
        $this->assertSame(1, LimoExpense::query()->count());

        $page->set('notDuplicate', true)->call('save')->assertHasNoErrors();
        $this->assertSame(2, LimoExpense::query()->count());
    }

    public function test_two_different_bill_numbers_are_two_bills(): void
    {
        $this->reads('INV-1');
        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->upload(600))->call('save')->assertHasNoErrors();

        $this->reads('INV-2');
        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->upload(610))
            ->assertDontSeeHtml('data-scan-duplicate')
            ->call('save')->assertHasNoErrors();

        $this->assertSame(2, LimoExpense::query()->count());
    }

    public function test_a_typed_expense_counts_too(): void
    {
        // Entered by hand before anyone scanned the bill: 20 + 10% VAT = 22.
        LimoExpense::query()->create(['date' => now()->toDateString(), 'category' => 'fuel', 'payee' => 'Demo Station - Riffa', 'net_amount' => 20, 'vat_rate' => 10]);

        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->upload())
            ->assertSeeHtml('data-scan-duplicate="confirm"')
            ->call('save')->assertHasErrors('notDuplicate');
    }

    public function test_the_same_driver_date_and_total_is_caught_whatever_the_supplier_reads(): void
    {
        $driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        $other = LimoDriver::query()->create(['name' => 'Tom Driver']);

        // Entered once, the supplier read in Arabic.
        $this->reads('', 'محطة تجريبية');
        Livewire::test(ExpenseScan::class)->set('driver', (string) $driver->id)->call('review', $this->upload(600))->call('save')->assertHasNoErrors();
        $first = LimoExpense::query()->sole();

        // The same paper again, the supplier now read in English: nothing but
        // the driver, the date and the total says it is the same bill.
        $this->reads('', 'Demo Station');
        $page = Livewire::test(ExpenseScan::class)->set('driver', (string) $driver->id)->call('review', $this->upload(610))
            ->assertSeeHtml('data-scan-duplicate="confirm"')
            ->assertSee('This driver already has a bill with the same date and total.')
            ->assertSee($first->reference)
            ->call('save')->assertHasErrors('notDuplicate');
        $this->assertSame(1, LimoExpense::query()->count());

        // Another driver's bill for the same day and amount is not his.
        Livewire::test(ExpenseScan::class)->set('driver', (string) $other->id)->call('review', $this->upload(620))
            ->assertDontSeeHtml('data-scan-duplicate');
        // Nor is an office bill with no driver.
        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->upload(630))
            ->assertDontSeeHtml('data-scan-duplicate');

        // A real second bill (the toll back the same day) is saved on a person's word.
        $page->set('notDuplicate', true)->call('save')->assertHasNoErrors();
        $this->assertSame(2, LimoExpense::query()->count());
    }

    public function test_a_bill_on_the_drivers_cash_counts_as_his_even_without_his_name_on_it(): void
    {
        $driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        $expense = LimoExpense::query()->create(['date' => now()->toDateString(), 'category' => 'fuel', 'payee' => 'محطة', 'net_amount' => 22, 'vat_rate' => 0]);
        $advance = LimoPettyAdvance::query()->create(['driver_id' => $driver->id, 'amount' => 100, 'date' => now()->toDateString()]);
        LimoPettyLine::query()->create(['advance_id' => $advance->id, 'expense_id' => $expense->id, 'date' => now()->toDateString(), 'amount' => 22]);

        $guard = app(ScannedBillDuplicates::class);
        $this->assertSame(ScannedBillDuplicates::DRIVER, $guard->find(null, 'Demo Station', '', now()->toDateString(), 22.0, null, (int) $driver->id)[0]['kind'] ?? null);
        // Two different bill numbers are two bills, for a driver too.
        $expense->forceFill(['bill_no' => 'A-100', 'bill_no_key' => 'a100'])->save();
        $this->assertSame([], $guard->find(null, 'Demo Station', 'B-200', now()->toDateString(), 22.0, null, (int) $driver->id));
    }

    public function test_a_pile_entered_again_is_stopped_after_two_repeats(): void
    {
        $driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        $day = now()->toDateString();

        // His pile, entered three days ago: four bills of the same day.
        $this->travel(-3)->days();
        foreach ([11.0, 12.0, 13.0, 14.0] as $total) {
            LimoExpense::query()->create(['date' => $day, 'category' => 'fuel', 'payee' => 'محطة', 'net_amount' => $total, 'vat_rate' => 0, 'driver_id' => $driver->id]);
        }
        $this->travelBack();

        // Today the same papers come again. The first two pass on a tick.
        foreach ([11.0, 12.0] as $i => $total) {
            $this->reads('', 'Demo Station', $total);
            Livewire::test(ExpenseScan::class)->set('driver', (string) $driver->id)->call('review', $this->upload(600 + $i))
                ->assertSeeHtml('data-scan-duplicate="confirm"')
                ->assertDontSeeHtml('data-scan-pile')
                ->set('notDuplicate', true)->call('save')->assertHasNoErrors();
        }
        $this->assertSame(6, LimoExpense::query()->count());
        $this->assertSame(2, app(ScannedBillDuplicates::class)->repeatsToday((int) $driver->id));

        // The third repeat is refused, tick or no tick.
        $this->reads('', 'Demo Station', 13.0);
        Livewire::test(ExpenseScan::class)->set('driver', (string) $driver->id)->call('review', $this->upload(610))
            ->assertSeeHtml('data-scan-duplicate="blocked"')
            ->assertSeeHtml('data-scan-pile')
            ->assertDontSeeHtml('data-scan-not-duplicate')
            ->set('notDuplicate', true)
            ->call('save')->assertHasErrors('duplicate')
            ->call('saveAndNext')->assertHasErrors('duplicate');
        $this->assertSame(6, LimoExpense::query()->count());

        // A bill of his that is new is still saved as usual.
        $this->reads('', 'Demo Station', 99.0);
        Livewire::test(ExpenseScan::class)->set('driver', (string) $driver->id)->call('review', $this->upload(620))
            ->assertDontSeeHtml('data-scan-duplicate')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(7, LimoExpense::query()->count());

        // Only the owner saves one more: he is asked for his word, like any look-alike.
        $owner = User::factory()->create(['is_admin' => true]);
        $owner->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($owner);
        $this->reads('', 'Demo Station', 13.0);
        Livewire::test(ExpenseScan::class)->set('driver', (string) $driver->id)->call('review', $this->upload(630))
            ->assertSeeHtml('data-scan-duplicate="confirm"')
            ->assertDontSeeHtml('data-scan-pile')
            ->call('save')->assertHasErrors('notDuplicate')
            ->set('notDuplicate', true)->call('save')->assertHasNoErrors();
        $this->assertSame(8, LimoExpense::query()->count());
    }

    public function test_the_matching_rules(): void
    {
        $this->assertSame('inv0042', ScannedBillDuplicates::numberKey(' INV-0042 '));
        $this->assertSame('', ScannedBillDuplicates::numberKey('#1'));
        $this->assertTrue(ScannedBillDuplicates::sameShop('bapco', 'bapcoriffa'));
        $this->assertFalse(ScannedBillDuplicates::sameShop('bp', 'bapcoriffa'));

        // The same number for the same total, the supplier read in another language.
        $expense = LimoExpense::query()->create(['date' => now()->toDateString(), 'category' => 'fuel', 'payee' => 'بابكو', 'net_amount' => 22, 'vat_rate' => 0]);
        $expense->forceFill(['bill_no' => '777', 'bill_no_key' => '777'])->save();

        $guard = app(ScannedBillDuplicates::class);
        $this->assertSame(ScannedBillDuplicates::NUMBER, $guard->find(null, 'Bapco', '777', now()->subDay()->toDateString(), 22.0)[0]['kind'] ?? null);
        // Another supplier's bill 777 for another amount is another bill.
        $this->assertSame([], $guard->find(null, 'Bapco', '777', now()->subDay()->toDateString(), 9.0));
    }

    public function test_the_saved_number_is_the_headline_and_same_bill_takes_it_to_the_next_photo(): void
    {
        $driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        Livewire::test(ExpenseScan::class)->set('driver', (string) $driver->id)->call('review', $this->upload(600))->call('save')->assertHasNoErrors();
        $first = LimoExpense::query()->sole();
        $files = count(Storage::disk(BillScanner::DISK)->allFiles());
        $next = LimoExpense::nextReference();

        // The same paper photographed again: the screen names the number it is
        // saved under, large, and no longer leads with the number a new bill
        // would get (that one was being read as "the reference").
        $page = Livewire::test(ExpenseScan::class)->set('driver', (string) $driver->id)->call('review', $this->upload(610))
            ->assertSeeHtml('data-scan-duplicate="confirm"')
            ->assertSeeHtml('data-scan-saved-as="' . $first->reference . '"')
            ->assertSee('Already saved as')
            ->assertSee('If it is the same paper, write this number on it.')
            ->assertSeeHtml('href="' . url('/app/limousine/expense/' . $first->id) . '"')
            ->assertDontSeeHtml('data-scan-reference')
            ->assertDontSee('Given when you save.')
            // A different bill would get the next number: said small, beside the tick.
            ->assertSeeHtml('data-scan-new-number')
            ->assertSee($next)
            ->assertSeeHtml('data-scan-same-bill');
        $this->assertCount($files + 1, Storage::disk(BillScanner::DISK)->allFiles());

        // "Same bill": nothing is saved, the second photo is dropped, and the
        // first screen keeps the saved number in sight for the paper.
        $page->call('sameBill')
            ->assertSet('token', '')
            ->assertDontSeeHtml('data-scan-review')
            ->assertSeeHtml('data-scan-already')
            ->assertSee('Not saved: this bill is already in Expenses.')
            ->assertSeeHtml('data-scan-saved-as="' . $first->reference . '"')
            ->assertSee('Write this number on the paper, then take the next photo.');
        $this->assertSame(1, LimoExpense::query()->count());
        $this->assertCount($files, Storage::disk(BillScanner::DISK)->allFiles());

        // The next photo starts clean: a new bill shows the number it will get.
        $this->reads('', 'Other Shop', 5.0);
        $page->call('review', $this->upload(620))
            ->assertDontSeeHtml('data-scan-already')
            ->assertDontSeeHtml('data-scan-duplicate')
            ->assertSeeHtml('data-scan-reference')
            ->assertSee('Given when you save.')
            ->assertSee($next);
    }

    public function test_same_bill_does_nothing_when_no_saved_bill_matches(): void
    {
        $page = Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $token = $this->upload())
            ->assertDontSeeHtml('data-scan-same-bill')
            ->call('sameBill')
            // Still on the bill, nothing thrown away.
            ->assertSet('token', $token)
            ->assertSet('alreadyThere', []);
        $page->call('save')->assertHasNoErrors();
        $this->assertSame(1, LimoExpense::query()->count());
    }

    public function test_a_bill_number_already_saved_names_its_expense_and_has_no_new_number(): void
    {
        $this->reads('INV-0042');
        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->upload(600))->call('save')->assertHasNoErrors();
        $first = LimoExpense::query()->sole();

        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $this->upload(610))
            ->assertSeeHtml('data-scan-duplicate="blocked"')
            ->assertSeeHtml('data-scan-saved-as="' . $first->reference . '"')
            // It can never be saved again, so no new number is offered at all.
            ->assertDontSeeHtml('data-scan-reference')
            ->assertDontSeeHtml('data-scan-new-number')
            ->call('sameBill')
            ->assertSeeHtml('data-scan-already')
            ->assertSeeHtml('data-scan-saved-as="' . $first->reference . '"');
        $this->assertSame(1, LimoExpense::query()->count());
    }

    public function test_the_very_same_photo_shows_the_number_it_is_saved_under(): void
    {
        $photo = UploadedFile::fake()->image('bill.jpg', 500, 700);
        $bytes = (string) $photo->get();
        $token = (string) $this->post('/app/limousine/expense/scan', ['file' => $photo])->json('token');
        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $token)->call('save')->assertHasNoErrors();
        $first = LimoExpense::query()->sole();

        // The refusal says which expense it is, so the screen can name it.
        $this->postJson('/app/limousine/expense/scan', ['file' => UploadedFile::fake()->createWithContent('again.jpg', $bytes)])
            ->assertStatus(409)
            ->assertJsonPath('expense', $first->id);

        Livewire::test(ExpenseScan::class)->set('driver', 'none')
            ->call('samePhoto', $first->id)
            ->assertSeeHtml('data-scan-already')
            ->assertSeeHtml('data-scan-saved-as="' . $first->reference . '"')
            // An expense that does not exist names nothing.
            ->call('review', $this->upload(640))
            ->call('discard')
            ->call('samePhoto', 999999)
            ->assertDontSeeHtml('data-scan-already');
    }

    public function test_a_drivers_own_photo_is_not_dropped_by_same_bill(): void
    {
        $driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        // His bill is already in Expenses…
        Livewire::test(ExpenseScan::class)->set('driver', (string) $driver->id)->call('review', $this->upload(600))->call('save')->assertHasNoErrors();
        $first = LimoExpense::query()->sole();
        // …and he then sends a photo of the same paper from his phone.
        $bill = LimoDriverBill::query()->create(['driver_id' => $driver->id, 'photo_path' => 'x.jpg', 'photo_hash' => str_repeat('a', 64),
            'draft' => ['date' => now()->toDateString(), 'payee' => 'Demo Station', 'net_amount' => 22.0, 'vat_rate' => 0, 'category' => 'fuel']]);

        Livewire::withQueryParams(['bill' => (string) $bill->id])->test(ExpenseScan::class)
            ->assertSeeHtml('data-scan-saved-as="' . $first->reference . '"')
            // His photo is answered with Reject and a reason, never thrown away here.
            ->assertDontSeeHtml('data-scan-same-bill')
            ->call('sameBill')
            ->assertSet('billId', $bill->id)
            ->assertSet('alreadyThere', []);
        $this->assertSame(LimoDriverBill::STATUS_NEW, $bill->refresh()->status);
    }

    public function test_a_driver_bill_already_saved_from_the_same_photo_cannot_be_saved_again(): void
    {
        $driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        $booking = LimoBooking::query()->create(['customer_id' => LimoCustomer::query()->create(['name' => 'Demo Co'])->id, 'fare' => 30]);
        $leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_CONFIRMED,
            'from_location' => 'A', 'to_location' => 'B', 'start_at' => now()->addHours(3), 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'driver_id' => $driver->id, 'car_id' => 1,
        ]);

        // The office scanned the paper first.
        $photo = UploadedFile::fake()->image('bill.jpg', 400, 600);
        $bytes = (string) $photo->get();
        $token = (string) $this->post('/app/limousine/expense/scan', ['file' => $photo])->json('token');
        Livewire::test(ExpenseScan::class)->set('driver', 'none')->call('review', $token)->call('save')->assertHasNoErrors();

        // The driver's link refuses the very same photo.
        $this->post((string) DriverBillLink::for($leg), ['file' => UploadedFile::fake()->createWithContent('again.jpg', $bytes)])->assertStatus(422);

        // A bill that got in anyway (sent before the office scanned it) is stopped at saving.
        $bill = LimoDriverBill::query()->create(['driver_id' => $driver->id, 'leg_id' => $leg->id, 'photo_path' => 'x.jpg',
            'photo_hash' => ScannedBillDuplicates::hash($bytes), 'draft' => ['date' => now()->toDateString(), 'payee' => 'Demo Station', 'net_amount' => 22.0, 'vat_rate' => 0, 'category' => 'fuel']]);

        $this->get('/app/limousine/expense/scan?bill=' . $bill->id)->assertOk();
        Livewire::withQueryParams(['bill' => (string) $bill->id])->test(ExpenseScan::class)
            ->assertSeeHtml('data-scan-duplicate="blocked"')
            ->assertSee('The very same photo was scanned before.')
            ->set('originalReceived', true)->set('advance', 'none')
            ->call('save')->assertHasErrors('duplicate');

        $this->assertSame(1, LimoExpense::query()->count());
        $this->assertSame(LimoDriverBill::STATUS_NEW, $bill->refresh()->status);
    }
}
