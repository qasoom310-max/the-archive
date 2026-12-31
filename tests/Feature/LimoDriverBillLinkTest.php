<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Limousine\Livewire\DriverBills;
use Modules\Limousine\Livewire\ExpenseScan;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoDriverBill;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\BillScanner;
use Modules\Limousine\Services\LimoQueueRows;
use Modules\Limousine\Services\PettyCash;
use Modules\Limousine\Support\BillReader;
use Modules\Limousine\Support\DriverBillLink;
use Modules\WhatsApp\Models\AssistantConfiguration;
use Tests\TestCase;

/**
 * The driver's own bill link: sent with the copied trip, with no time limit and
 * only for the driver on the trip; his photos wait for the office, which checks
 * each one and saves it (with the petty-cash question) or sets it aside.
 */
final class LimoDriverBillLinkTest extends TestCase
{
    use DatabaseMigrations;

    private LimoDriver $driver;

    private LimoLeg $leg;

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

        app()->instance(BillReader::class, new class implements BillReader {
            public function read(string $apiKey, string $model, string $image, string $mime): array
            {
                return ['readable' => true, 'date' => now()->toDateString(), 'date_printed' => now()->format('d/m/Y'), 'date_certain' => true, 'payee' => 'Demo Station', 'category' => 'fuel',
                    'net_amount' => 10.0, 'vat_amount' => 1.0, 'total' => 11.0, 'currency' => 'BHD', 'description' => 'Petrol'];
            }
        });

        $this->driver = LimoDriver::query()->create(['name' => 'Sam Driver']);
        $booking = LimoBooking::query()->create(['customer_id' => LimoCustomer::query()->create(['name' => 'Demo Co'])->id, 'fare' => 30]);
        $this->leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_CONFIRMED,
            'from_location' => 'A', 'to_location' => 'B', 'start_at' => now()->addHours(3), 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'driver_id' => $this->driver->id, 'car_id' => 1,
        ]);
    }

    private function link(): string
    {
        return (string) DriverBillLink::for($this->leg);
    }

    public function test_the_copied_message_carries_a_separate_bills_link(): void
    {
        // The copied message is now the trip link; the bill link and its
        // warning sit on the trip page.
        $text = app(LimoQueueRows::class)->whatsappText($this->leg);
        $this->assertStringContainsString('/d/', $text);
        $this->assertStringContainsString('/b/', $text);
        $this->assertStringContainsString(DriverBillLink::NOTE_EN, $text);
        $this->assertNotNull(DriverBillLink::for($this->leg));

        $this->leg->forceFill(['driver_id' => null])->save();
        $this->assertNull(DriverBillLink::for($this->leg));
    }

    public function test_the_driver_sends_bills_that_wait_for_the_office(): void
    {
        $link = $this->link();
        Auth::logout();

        $this->get($link)->assertOk()->assertSee('Send your bills')->assertSee((string) $this->leg->reference)
            ->assertSee(DriverBillLink::NOTE_EN)->assertSee(DriverBillLink::NOTE_AR);
        $this->post($link, ['file' => UploadedFile::fake()->image('bill.jpg', 600, 800)])->assertOk()->assertJson(['sent' => 1]);

        $bill = LimoDriverBill::query()->firstOrFail();
        $this->assertSame($this->driver->id, $bill->driver_id);
        $this->assertSame($this->leg->id, $bill->leg_id);
        $this->assertSame(LimoDriverBill::STATUS_NEW, $bill->status);
        $this->assertSame(11.0, $bill->readTotal());
        Storage::disk(BillScanner::DISK)->assertExists($bill->photo_path);
        // Nothing is an expense until the office saves it.
        $this->assertSame(0, LimoExpense::query()->count());
    }

    public function test_the_link_has_no_time_limit_and_stops_when_the_trip_changes_driver(): void
    {
        $link = $this->link();
        $short = (string) DriverBillLink::short($this->leg);
        Auth::logout();

        // Months later it still works, long and short.
        Carbon::setTestNow(now()->addMonths(3));
        $this->get($link)->assertOk();
        $this->get($short)->assertRedirect();
        $this->get((string) $this->get($short)->headers->get('Location'))->assertOk();
        $this->post($link, ['file' => UploadedFile::fake()->image('bill.jpg')])->assertOk();
        Carbon::setTestNow();

        $this->leg->forceFill(['driver_id' => LimoDriver::query()->create(['name' => 'Other'])->id])->save();
        $this->get($link)->assertStatus(410)->assertSee('This link no longer works');

        // An edited address is refused too.
        $this->get(str_replace('/' . $this->driver->id . '?', '/999?', $link))->assertStatus(410);
        $this->assertSame(1, LimoDriverBill::query()->count());
    }

    public function test_a_short_link_sent_while_links_lasted_48_hours_works_again(): void
    {
        // The old shape: the fourth number is an expiry long past.
        $numbers = [0, (int) $this->leg->id, (int) $this->driver->id, now()->subDays(30)->getTimestamp()];
        $sign = new \ReflectionMethod(\Modules\Limousine\Support\ShortDriverLink::class, 'code');
        $old = url('/b/' . $sign->invoke(null, 'b', $numbers));
        Auth::logout();

        $this->get((string) $this->get($old)->assertRedirect()->headers->get('Location'))->assertOk();
    }

    public function test_the_same_photo_is_refused_and_a_second_photo_of_a_bill_is_flagged(): void
    {
        $link = $this->link();
        $photo = UploadedFile::fake()->image('bill.jpg', 300, 300);
        $bytes = (string) $photo->get();

        $this->post($link, ['file' => $photo])->assertOk();
        // The very same file again: refused, by him or by another driver.
        $this->post($link, ['file' => UploadedFile::fake()->createWithContent('again.jpg', $bytes)])
            ->assertStatus(422)->assertJsonFragment(['message' => 'This photo was already sent. Each bill is sent once only. / هذه الصورة أُرسلت من قبل. كل فاتورة تُرسل مرة واحدة فقط.']);
        $this->assertSame(1, LimoDriverBill::query()->count());

        // A different photo of the same bill (the reader finds the same shop,
        // day and total) is kept, and the office is warned on both.
        $this->post($link, ['file' => UploadedFile::fake()->image('other.jpg', 320, 240)])->assertOk();
        [$first, $second] = LimoDriverBill::query()->orderBy('id')->get()->all();
        $guard = app(\Modules\Limousine\Services\DriverBillDuplicates::class);
        $this->assertCount(1, $guard->lookalikes($second));
        $this->assertStringContainsString('Sam Driver', $guard->lookalikes($second)[0]);
        Livewire::test(DriverBills::class)->assertSeeHtml('data-bill-lookalike');

        // Two different bill numbers are two bills, even on the same day for the same amount.
        $first->forceFill(['draft' => ['bill_no' => 'INV-100'] + (array) $first->draft])->save();
        $second->forceFill(['draft' => ['bill_no' => 'INV-101'] + (array) $second->draft])->save();
        $this->assertSame([], $guard->lookalikes($second->refresh()));

        // The same number from the same shop is the same bill, whatever the date read.
        $second->forceFill(['draft' => ['bill_no' => 'inv 100', 'date' => now()->subDay()->toDateString()] + (array) $second->draft])->save();
        $first->forceFill(['draft' => ['bill_no' => 'inv 100'] + (array) $first->draft])->save();
        $this->assertCount(1, $guard->lookalikes($second->refresh()));

        // A rejected bill can be sent again, and does not count as a copy.
        $first->refresh()->reject('Blurred', null);
        $this->assertSame([], $guard->lookalikes($second->refresh()));
        $this->post($link, ['file' => UploadedFile::fake()->createWithContent('again.jpg', $bytes)])->assertOk();
    }

    public function test_a_bill_already_entered_as_an_expense_is_flagged(): void
    {
        LimoExpense::query()->create(['date' => now()->toDateString(), 'category' => 'fuel', 'payee' => 'DEMO  station', 'net_amount' => 10, 'vat_rate' => 10]);
        $this->post($this->link(), ['file' => UploadedFile::fake()->image('bill.jpg')])->assertOk();

        $lines = app(\Modules\Limousine\Services\DriverBillDuplicates::class)->lookalikes(LimoDriverBill::query()->sole());
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('expense', $lines[0]);
    }

    public function test_a_link_takes_a_limited_number_of_bills(): void
    {
        $link = $this->link();
        for ($i = 0; $i < LimoDriverBill::MAX_PER_LINK; $i++) {
            LimoDriverBill::query()->create(['driver_id' => $this->driver->id, 'leg_id' => $this->leg->id, 'photo_path' => 'x.jpg']);
        }

        $this->post($link, ['file' => UploadedFile::fake()->image('bill.jpg')])->assertStatus(422);
    }

    public function test_the_office_checks_a_bill_and_saves_it_against_the_drivers_cash(): void
    {
        $petty = app(PettyCash::class);
        $petty->topUp(100, now()->toDateString(), null, 'Owner');
        $advance = $petty->issue($this->driver, 40, now()->toDateString(), null, 'Abbas');
        $this->assertNotNull($advance);
        $bill = LimoDriverBill::query()->create(['driver_id' => $this->driver->id, 'leg_id' => $this->leg->id, 'photo_path' => 'limo_expense_bills/drivers/b.jpg',
            'draft' => ['date' => now()->toDateString(), 'payee' => 'Demo Station', 'category' => 'fuel', 'currency' => 'BHD', 'net_amount' => 10, 'vat_rate' => 10, 'notes' => '', 'check' => []]]);

        Livewire::test(DriverBills::class)->assertSee('Sam Driver')->assertSeeHtml('?bill=' . $bill->id);

        Livewire::withQueryParams(['bill' => (string) $bill->id])->test(ExpenseScan::class)
            ->assertSet('billId', $bill->id)
            ->assertSet('driver', (string) $this->driver->id)
            ->assertSet('advance', (string) $advance->id)
            ->assertSet('net_amount', '10')
            ->assertSeeHtml('data-driver-bill-photo')
            // Not without the original paper: the VAT authority asks for it.
            ->call('save')
            ->assertHasErrors('originalReceived')
            ->set('originalReceived', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(url('/app/limousine/expense/driver-bills'));

        $expense = LimoExpense::query()->firstOrFail();
        $this->assertSame('limo_expense_bills/drivers/b.jpg', $expense->getAttribute('bill_path'));
        $this->assertSame($this->driver->id, $expense->driver_id);
        $this->assertNotNull($expense->original_received_at);
        $this->assertNotSame('', (string) $expense->original_received_by);
        $this->assertSame(LimoDriverBill::STATUS_SAVED, $bill->fresh()?->status);
        $this->assertSame($expense->id, $bill->fresh()?->expense_id);
        $this->assertSame(11.0, $advance->fresh()?->linesTotal());

        // Checked once only.
        Livewire::withQueryParams(['bill' => (string) $bill->id])->test(ExpenseScan::class)->assertHasErrors('scan');
    }

    /**
     * The owner: "put a mark, scanned by and approved by, so we know this is an
     * office scan or a scan by the driver". The Driver column alone says whose
     * bill it is, not who put it in.
     */
    public function test_a_saved_bill_says_the_driver_scanned_it_and_who_approved_it(): void
    {
        $approver = Auth::user();
        $this->assertInstanceOf(User::class, $approver);
        // An apostrophe on purpose. The page writes it as &#039;, and this test
        // compared the raw name: it failed whenever the factory happened to
        // make up a name like O'Connell, and held back an upload (2026-12-24).
        $approver->forceFill(['name' => 'Sam O\'Demo'])->save();
        $bill = LimoDriverBill::query()->create(['driver_id' => $this->driver->id, 'leg_id' => $this->leg->id, 'photo_path' => 'limo_expense_bills/drivers/c.jpg',
            'draft' => ['date' => now()->toDateString(), 'payee' => 'Demo Station', 'category' => 'fuel', 'currency' => 'BHD', 'net_amount' => 10, 'vat_rate' => 10, 'notes' => '', 'check' => []]]);

        Livewire::withQueryParams(['bill' => (string) $bill->id])->test(ExpenseScan::class)
            ->set('originalReceived', true)->call('save')->assertHasNoErrors();

        $expense = LimoExpense::query()->sole();
        $scan = $expense->scanSource();
        $this->assertNotNull($scan);
        $this->assertSame([LimoExpense::SCAN_DRIVER, 'Sam Driver', $approver->name], [$scan['from'], $scan['by'], $scan['approved_by']]);
        $this->assertNotNull($scan['approved_at']);
        $this->assertSame(['Driver', $approver->name], [$expense->scan_from, $expense->scan_approver]);

        // On the expense itself, in the list, and on the checked bills.
        $this->get('/app/limousine/expense/' . $expense->id)->assertOk()
            ->assertSee('data-scan-source="driver"', false)
            ->assertSee('Scanned by the driver')
            ->assertSee('Approved by ' . $approver->name . ' on');
        Livewire::test(\App\Livewire\Views\ListView::class, ['model' => LimoExpense::class, 'modelKey' => 'limousine.expense'])
            ->assertSeeInOrder(['Scanned by', 'Approved by', 'Sam Driver', 'Driver', $approver->name])
            // Two more columns: a date or an amount is not broken over two lines to make room.
            ->assertSeeHtml('lg:whitespace-nowrap');
        Livewire::test(DriverBills::class)->assertSee('approved by ' . $approver->name . ' on');
    }

    /** The checked bills stay one press away when nothing waits: the owner could not find them. */
    public function test_the_way_to_the_drivers_bills_stays_when_none_waits(): void
    {
        Livewire::test(\Modules\Limousine\Livewire\Expenses::class)
            ->assertSeeHtml('data-driver-bills-link')
            ->assertDontSeeHtml('data-driver-bills-banner');

        LimoDriverBill::query()->create(['driver_id' => $this->driver->id, 'leg_id' => $this->leg->id, 'photo_path' => 'w.jpg']);

        Livewire::test(\Modules\Limousine\Livewire\Expenses::class)
            ->assertSeeHtml('data-driver-bills-banner')
            ->assertDontSeeHtml('data-driver-bills-link');
    }

    public function test_a_rejected_bill_waits_under_the_drivers_name_until_he_is_told(): void
    {
        $bill = LimoDriverBill::query()->create(['driver_id' => $this->driver->id, 'leg_id' => $this->leg->id, 'photo_path' => 'p.jpg']);

        $page = Livewire::test(DriverBills::class)
            ->call('openReject', $bill->id)
            ->call('reject')
            ->assertHasErrors('rejectReason')
            ->set('rejectReason', 'Amount cannot be read')
            ->call('reject')
            ->assertHasNoErrors()
            ->assertSeeHtml('data-to-tell')
            ->assertSee('Sam Driver')
            ->assertSee('Amount cannot be read');

        $this->assertSame(LimoDriverBill::STATUS_REJECTED, $bill->fresh()?->status);
        $this->assertSame(0, LimoExpense::query()->count());

        // Told in person: recorded, and it leaves the "to tell" list.
        $page->call('markTold', $bill->id)->assertDontSeeHtml('data-to-tell');
        $this->assertNotNull($bill->fresh()?->told_at);
        $this->assertNotSame('', (string) $bill->fresh()?->told_by);

        // The driver's own page says nothing: he is told face to face.
        $link = $this->link();
        Auth::logout();
        $this->get($link)->assertOk()->assertDontSee('Amount cannot be read');
    }

    public function test_the_check_screen_rejects_with_a_reason_and_a_saved_bill_cannot_be_rejected(): void
    {
        $bill = LimoDriverBill::query()->create(['driver_id' => $this->driver->id, 'leg_id' => $this->leg->id, 'photo_path' => 'p.jpg']);

        Livewire::withQueryParams(['bill' => (string) $bill->id])->test(ExpenseScan::class)
            ->call('rejectBill')
            ->assertHasErrors('rejectReason')
            ->set('rejectReason', 'Not a company expense')
            ->call('rejectBill')
            ->assertRedirect(url('/app/limousine/expense/driver-bills'));
        $this->assertSame('Not a company expense', $bill->fresh()?->reject_reason);

        $saved = LimoDriverBill::query()->create(['driver_id' => $this->driver->id, 'leg_id' => $this->leg->id, 'photo_path' => 'q.jpg', 'status' => LimoDriverBill::STATUS_SAVED]);
        $this->assertFalse($saved->reject('late', null));
        $this->assertSame(LimoDriverBill::STATUS_SAVED, $saved->fresh()?->status);
    }

    public function test_the_photo_is_for_signed_in_staff_only(): void
    {
        Storage::disk(BillScanner::DISK)->put('limo_expense_bills/drivers/p.jpg', 'x');
        $bill = LimoDriverBill::query()->create(['driver_id' => $this->driver->id, 'leg_id' => $this->leg->id, 'photo_path' => 'limo_expense_bills/drivers/p.jpg']);

        $this->get('/app/limousine/expense/driver-bill/' . $bill->id . '/photo')->assertOk();

        Auth::logout();
        $this->get('/app/limousine/expense/driver-bill/' . $bill->id . '/photo')->assertRedirect();
    }

    /**
     * The host refuses more than 20 new database connections a second, and
     * every photo is a full request. A list that asked for all its photos at
     * once gave the accountant "500 server error" (2026-12-23). So the list
     * hands each photo to the queue instead of the browser, and the browser
     * may keep a photo it was given by its versioned address.
     */
    public function test_the_office_list_queues_its_photos_and_the_browser_may_keep_them(): void
    {
        Storage::disk(BillScanner::DISK)->put('limo_expense_bills/drivers/q.jpg', 'x');
        $waiting = LimoDriverBill::query()->create(['driver_id' => $this->driver->id, 'leg_id' => $this->leg->id, 'photo_path' => 'limo_expense_bills/drivers/q.jpg']);
        $rejected = LimoDriverBill::query()->create(['driver_id' => $this->driver->id, 'leg_id' => $this->leg->id, 'photo_path' => 'limo_expense_bills/drivers/r.jpg']);
        $rejected->reject('Not readable', (int) Auth::id());

        $html = Livewire::test(DriverBills::class)->html();

        // Both lists: the photo's address is on the queue's attribute, never
        // on a plain src, which the browser would fetch all at once.
        foreach ([$waiting, $rejected->fresh()] as $bill) {
            $this->assertNotNull($bill);
            $this->assertStringContainsString('data-photo-src="' . e($bill->photoUrl()) . '"', $html);
        }
        $this->assertSame(2, substr_count($html, 'data-photo-src='));
        $this->assertSame(2, substr_count($html, 'window.queuePhoto($el)'));
        $this->assertDoesNotMatchRegularExpression('/<img[^>]*\ssrc="[^"]*driver-bill/', $html);

        // The address follows the stored file: another file, another address.
        $this->assertStringContainsString('/driver-bill/' . $waiting->id . '/photo?v=', $waiting->photoUrl());
        $before = $waiting->photoUrl();
        $waiting->forceFill(['photo_path' => 'limo_expense_bills/drivers/q2.jpg']);
        $this->assertNotSame($before, $waiting->photoUrl());

        // By its versioned address this browser alone may keep it; by the
        // bare address nothing is kept, as before.
        $kept = (string) $this->get($before)->assertOk()->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $kept);
        $this->assertStringContainsString('max-age=28800', $kept);
        $this->assertStringNotContainsString('public', $kept);
        $bare = (string) $this->get('/app/limousine/expense/driver-bill/' . $waiting->id . '/photo')->assertOk()->headers->get('Cache-Control');
        $this->assertStringNotContainsString('max-age', $bare);
    }
}
