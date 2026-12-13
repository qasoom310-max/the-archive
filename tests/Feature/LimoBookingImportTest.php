<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Mail;
use Modules\Limousine\Http\Controllers\LimoBookingImportController;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Support\BookingImporter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Importing a trips CSV (an export from a previous system, the same shape
 * the queue's own export already prints) into the booking queue — a row
 * becomes a booking with one leg, and lands as SETTLED HISTORY: its own
 * invoice built at the old system's figure directly, never through
 * syncInvoice()'s live pricing.
 */
final class LimoBookingImportTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    private function csv(string $body): string
    {
        $path = tempnam(sys_get_temp_dir(), 'bkg') . '.csv';
        file_put_contents(
            $path,
            "Reference,From date,To date,Type,Customer,Amount,Received,Pickup,Drop off,Vehicle,Driver,Company reference,Pax name,Status,Payment\n" . $body,
        );

        return $path;
    }

    public function test_a_fully_paid_historical_trip_lands_settled_with_a_confirmed_receipt(): void
    {
        $path = $this->csv("BK/00099,2026-06-10 09:00,,Transfer,Dadabhai Travel,45,45,Airport,Hotel,GMC Yukon,Ali,PO-1,Helen,Completed,Paid\n");

        $result = app(BookingImporter::class)->import($path);
        $this->assertSame(1, $result['imported']);

        $booking = LimoBooking::query()->firstOrFail();
        $this->assertSame('Dadabhai Travel', $booking->customer->name);
        $this->assertSame('Helen', $booking->pax_name);
        $this->assertSame('PO-1', $booking->company_reference);
        $this->assertEqualsWithDelta(45.0, $booking->fare, 0.001);
        $this->assertEqualsWithDelta(45.0, $booking->advance, 0.001);
        $this->assertSame(LimoBooking::STATUS_COMPLETED, $booking->status);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);

        $leg = LimoLeg::query()->firstOrFail();
        $this->assertSame('Airport', $leg->from_location);
        $this->assertSame('Hotel', $leg->to_location);
        $this->assertSame('GMC Yukon', $leg->vehicle);

        // Settled history — an invoice at the old system's own figure, not one
        // re-derived through today's live pricing.
        $invoice = LimoInvoice::query()->where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->status);
        $this->assertEqualsWithDelta(45.0, $invoice->total, 0.001);

        // Nothing left to check against a bank statement for a years-old trip
        // — it starts confirmed rather than sitting in the accountant's queue.
        $receipt = LimoReceipt::query()->firstOrFail();
        $this->assertTrue($receipt->isConfirmed());
    }

    public function test_a_part_paid_trip_lands_partial_with_no_invented_overpayment(): void
    {
        $path = $this->csv("BK/00100,2026-06-11 09:00,,Transfer,Gulf Hotel,100,40,,,, ,,,Completed,Partial\n");

        app(BookingImporter::class)->import($path);

        $invoice = LimoInvoice::query()->firstOrFail();
        $this->assertSame(LimoInvoice::STATUS_PARTIAL, $invoice->status);
        $this->assertEqualsWithDelta(40.0, $invoice->amount_paid, 0.001);
    }

    public function test_a_blank_customer_or_amount_row_is_skipped_not_crashed(): void
    {
        $path = $this->csv(",2026-06-11,,,,,,,,,,,,,\n,2026-06-11,,,No Amount,,,,,,,,,,\n");

        $result = app(BookingImporter::class)->import($path);

        $this->assertSame(0, $result['imported']);
        $this->assertSame(0, LimoBooking::query()->count());
    }

    public function test_re_importing_the_same_file_does_not_duplicate_the_trip(): void
    {
        $path = $this->csv("BK/00099,2026-06-10 09:00,,Transfer,Dadabhai Travel,45,45,Airport,Hotel,,,,,,Paid\n");

        app(BookingImporter::class)->import($path);
        $second = app(BookingImporter::class)->import($this->csv("BK/00099,2026-06-10 09:00,,Transfer,Dadabhai Travel,45,45,Airport,Hotel,,,,,,Paid\n"));

        $this->assertSame(0, $second['imported']);
        $this->assertSame(1, $second['skipped']);
        $this->assertSame(1, LimoBooking::query()->count());
    }

    public function test_an_existing_customer_is_reused_not_duplicated(): void
    {
        $existing = LimoCustomer::query()->create(['name' => 'Dadabhai Travel', 'type' => 'company']);
        $path = $this->csv("BK/00099,2026-06-10 09:00,,Transfer,Dadabhai Travel,45,0,,,,,,,,\n");

        app(BookingImporter::class)->import($path);

        $this->assertSame(1, LimoCustomer::query()->count());
        $this->assertSame($existing->id, LimoBooking::query()->firstOrFail()->customer_id);
    }

    // ── The driver named in the file ─────────────────────────────────
    //
    // A file names its driver in words. A trip that keeps only the words has
    // no driver to make a trip link or a bills link for, so its trip number
    // copies the full message. The importer links the driver from the register
    // only when it is beyond doubt; otherwise the Bookings list marks the name
    // "Not linked" and a person picks.

    private function registeredDriver(string $name, string $phone = '', bool $active = true, ?string $licenceExpiry = null): LimoDriver
    {
        $driver = new LimoDriver();
        $driver->forceFill(['name' => $name, 'phone' => $phone, 'active' => $active, 'license_expiry' => $licenceExpiry])->save();

        return $driver;
    }

    public function test_a_trip_still_to_be_done_gets_the_one_driver_who_carries_exactly_that_name(): void
    {
        Mail::fake();
        $rashid = $this->registeredDriver('Rashid Ali', '+973 3311 2233');
        $yousif = $this->registeredDriver('Yousif');

        app(BookingImporter::class)->import($this->csv(
            // The name alone, typed with another letter case and spacing.
            "BK/1,2027-01-10 09:00,,Transfer,Dadabhai Travel,45,0,Airport,Hotel,GMC Yukon,  rashid   ALI ,,,Confirmed,\n"
            // As the queue's own export prints a driver: name · phone.
            . "26301,2027-01-11 09:00,,Transfer,Dadabhai Travel,45,0,Airport,Hotel,GMC Yukon,Rashid Ali · +973 3311 2233,,,Queue,\n"
            . "BK/3,2027-01-12 09:00,,Transfer,Dadabhai Travel,45,0,Airport,Hotel,,Yousif,,,Active,\n",
        ));

        $legs = LimoLeg::query()->orderBy('start_at')->get();
        $this->assertCount(3, $legs);
        foreach ([[$legs[0], $rashid, LimoLeg::STATUS_CONFIRMED], [$legs[1], $rashid, LimoLeg::STATUS_QUEUE], [$legs[2], $yousif, LimoLeg::STATUS_ACTIVE]] as [$leg, $driver, $status]) {
            $this->assertSame($driver->id, $leg->driver_id);
            // The name as every other screen writes it once a driver is picked.
            $this->assertSame($driver->displayName(), $leg->driver);
            $this->assertFalse($leg->driverIsNameOnly());
            // Linked, and nothing more: the trip is not sent out and nobody is written to.
            $this->assertSame($status, $leg->status);
        }
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_a_name_stays_a_name_when_it_is_not_beyond_doubt(): void
    {
        $this->registeredDriver('Ali');
        $this->registeredDriver('ali', '+973 3900 0000');        // a second Ali
        $this->registeredDriver('Hasan', active: false);            // no longer driving
        $this->registeredDriver('Omar', licenceExpiry: '2020-01-01'); // licence run out
        $this->registeredDriver('Rashid Ali');

        $names = ['Ali', 'Hasan', 'Omar', 'Rashid', 'Rashid Al', 'Rashid Ali Jr', 'Nobody Known'];
        $rows = '';
        foreach ($names as $i => $name) {
            $rows .= 'BK/' . ($i + 1) . ',2027-01-' . (10 + $i) . ' 09:00,,Transfer,Dadabhai Travel,45,0,Airport,Hotel,,' . $name . ",,,Confirmed,\n";
        }
        app(BookingImporter::class)->import($this->csv($rows));

        $legs = LimoLeg::query()->orderBy('start_at')->get();
        $this->assertCount(count($names), $legs);
        foreach ($legs as $i => $leg) {
            $this->assertNull($leg->driver_id, $names[$i] . ' must not be linked to anybody.');
            $this->assertSame($names[$i], $leg->driver);
            // So the Bookings list marks it for a person to pick the driver.
            $this->assertTrue($leg->driverNotLinked());
        }
    }

    public function test_a_trip_that_is_over_keeps_the_name_as_it_was_written(): void
    {
        $this->registeredDriver('Rashid Ali');

        app(BookingImporter::class)->import($this->csv(
            "BK/1,2026-06-10 09:00,,Transfer,Dadabhai Travel,45,45,Airport,Hotel,,Rashid Ali,,,Completed,Paid\n"
            . "BK/2,2026-06-11 09:00,,Transfer,Dadabhai Travel,45,0,Airport,Hotel,,Rashid Ali,,,Cancelled,\n"
            // No status at all: a trip from the old system, taken as done.
            . "BK/3,2026-06-12 09:00,,Transfer,Dadabhai Travel,45,45,Airport,Hotel,,Rashid Ali,,,,Paid\n",
        ));

        $legs = LimoLeg::query()->orderBy('start_at')->get();
        $this->assertCount(3, $legs);
        foreach ($legs as $leg) {
            $this->assertNull($leg->driver_id);
            $this->assertSame('Rashid Ali', $leg->driver);
            // A record of what happened, not something to chase.
            $this->assertFalse($leg->driverNotLinked());
        }
    }

    public function test_the_import_route_is_manager_gated(): void
    {
        $this->actingAs(User::factory()->create()); // plain staff
        $controller = new LimoBookingImportController();

        $file = new \Illuminate\Http\UploadedFile($this->csv("X,2026-06-10,,,X,45,0,,,,,,,,\n"), 'b.csv', 'text/csv', null, true);
        $request = \Illuminate\Http\Request::create('/app/limousine/booking/import', 'POST', [], [], ['file' => $file]);

        try {
            $controller($request, app(BookingImporter::class));
            $this->fail('A non-manager should be forbidden.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertSame(0, LimoBooking::query()->count());
    }
}
