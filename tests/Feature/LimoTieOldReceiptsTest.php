<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Limousine\Console\TieOldReceipts;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\LegacyReceiptBookings;
use Tests\TestCase;

/**
 * The old system's receipts came over before its bookings, so each sat alone
 * with "Booking #N (not on file)" in its notes. Tying them gives each its trip
 * and, where it is certain, its invoice, and never changes what a trip reads
 * or what was received on any day.
 */
final class LimoTieOldReceiptsTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private LimoCustomer $customer;

    private int $number = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('limousine');
        // A module's commands register at boot, before this test installed it.
        $this->app->make(Kernel::class)->registerCommand(new TieOldReceipts());

        $this->owner = User::factory()->create(['name' => 'Owner O', 'is_admin' => true, 'is_super_admin' => true]);
        $this->customer = LimoCustomer::query()->create(['name' => 'Demo Travel']);
    }

    /** A trip the way the old system's import left it. */
    private function oldTrip(float $fare = 100, float $advance = 100, bool $paid = true, ?LimoCustomer $customer = null, bool $imported = true, bool $cancelled = false): LimoBooking
    {
        $booking = LimoBooking::query()->create(['customer_id' => ($customer ?? $this->customer)->id, 'pickup_at' => '2025-03-01 10:00:00']);
        // No invoice of its own unless a test raises one.
        DB::table('limo_invoices')->where('booking_id', $booking->id)->delete();
        LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $booking->id, 'sequence' => 0,
            'status' => $cancelled ? LimoLeg::STATUS_CANCELLED : LimoLeg::STATUS_QUEUE, 'start_at' => '2025-03-01 10:00:00',
            'from_location' => 'Seef', 'to_location' => 'Bahrain Airport', 'rate' => $fare, 'net_amount' => $fare,
        ]);
        DB::table('limo_bookings')->where('id', $booking->id)->update([
            'fare' => $fare, 'amount' => $fare, 'advance' => $advance,
            'payment_status' => $paid ? LimoBooking::PAYMENT_PAID : LimoBooking::PAYMENT_UNPAID,
            'status' => $cancelled ? LimoBooking::STATUS_CANCELLED : LimoBooking::STATUS_QUEUE,
            'imported_at' => $imported ? '2026-09-04 12:00:00' : null,
        ]);

        return LimoBooking::query()->findOrFail($booking->id);
    }

    /** An invoice the old system raised: unpaid on arrival, whatever was paid. */
    private function oldInvoice(float $total, ?LimoBooking $own = null, string $names = '', ?LimoCustomer $customer = null): LimoInvoice
    {
        $id = DB::table('limo_invoices')->insertGetId([
            'reference' => 'INV/0' . (++$this->number),
            'customer_id' => ($customer ?? $this->customer)->id,
            'booking_id' => $own?->id,
            'issue_date' => '2025-03-02',
            'subtotal' => $total, 'discount' => 0, 'total' => $total, 'amount_paid' => 0,
            'status' => LimoInvoice::STATUS_UNPAID,
            'notes' => $names !== '' ? 'Invoice #77 | Bookings: ' . $names : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return LimoInvoice::query()->findOrFail($id);
    }

    /** A receipt of the old system, saved before its booking was on file. */
    private function oldReceipt(int $bookingNumber, float $amount, ?LimoCustomer $customer = null, string $date = '2025-03-05'): LimoReceipt
    {
        $receipt = new LimoReceipt();
        $receipt->forceFill([
            'reference' => 'L-RCPT' . (++$this->number),
            'customer_id' => ($customer ?? $this->customer)->id,
            'date' => $date,
            'amount' => $amount,
            'method' => 'cash',
            'auto' => false,
            'notes' => "Imported from previous system. | Booking #{$bookingNumber} (not on file)",
            'confirmed_at' => '2026-09-03 09:00:00',
            'confirmed_by' => 'Import (previous system)',
        ]);
        $receipt->save();

        return $receipt;
    }

    private function service(): LegacyReceiptBookings
    {
        return app(LegacyReceiptBookings::class);
    }

    public function test_a_receipt_gets_its_trip_and_its_invoice_and_nothing_else_moves(): void
    {
        $trip = $this->oldTrip();
        $invoice = $this->oldInvoice(100, $trip);
        $receipt = $this->oldReceipt($trip->id, 100);
        $was = $receipt->fresh()?->only(['reference', 'amount', 'customer_id', 'method', 'notes', 'confirmed_by']);

        $done = $this->service()->tie(true);

        $receipt->refresh();
        $this->assertSame($trip->id, $receipt->booking_id);
        $this->assertSame($invoice->id, $receipt->invoice_id);
        $this->assertSame('2025-03-05', $receipt->date?->toDateString());
        $this->assertSame($was, $receipt->only(['reference', 'amount', 'customer_id', 'method', 'notes', 'confirmed_by']));

        $invoice->refresh();
        $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->status);
        $this->assertEqualsWithDelta(100.0, $invoice->amount_paid, 0.001);

        $trip->refresh();
        $this->assertSame(LimoBooking::PAYMENT_PAID, $trip->paymentState());
        $this->assertEqualsWithDelta(100.0, $trip->advance, 0.001);

        $this->assertSame(['count' => 1, 'amount' => 100.0], $done['tied']);
        $this->assertSame(['count' => 1, 'amount' => 100.0], $done['to_invoice']);
        $this->assertSame(['touched' => 1, 'paid' => 1, 'part' => 0], $done['invoices']);
        $this->assertEqualsWithDelta(100.0, (float) $done['before']['invoices_left'], 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $done['after']['invoices_left'], 0.001);
        $this->assertSame($done['before']['receipts_total'], $done['after']['receipts_total']);
    }

    public function test_looking_only_reports_the_same_and_saves_nothing(): void
    {
        $trip = $this->oldTrip();
        $invoice = $this->oldInvoice(100, $trip);
        $receipt = $this->oldReceipt($trip->id, 60);

        $would = $this->service()->tie(false);

        $this->assertSame(['count' => 1, 'amount' => 60.0], $would['to_invoice']);
        $this->assertSame(['touched' => 1, 'paid' => 0, 'part' => 1], $would['invoices']);
        $this->assertNull($receipt->fresh()?->booking_id);
        $this->assertNull($receipt->fresh()?->invoice_id);
        $this->assertSame(LimoInvoice::STATUS_UNPAID, $invoice->fresh()?->status);

        $this->assertSame($would['tied'], $this->service()->tie(true)['tied']);
        $this->assertSame(LimoInvoice::STATUS_PARTIAL, $invoice->fresh()?->status);
    }

    public function test_an_invoice_for_several_trips_takes_the_receipts_of_the_trips_it_names(): void
    {
        $first = $this->oldTrip();
        $second = $this->oldTrip(100, 0, false);
        $invoice = $this->oldInvoice(200, null, $first->id . ', ' . $second->id);
        $receipt = $this->oldReceipt($first->id, 100);

        $done = $this->service()->tie(true);

        $this->assertSame($first->id, $receipt->fresh()?->booking_id);
        $this->assertSame($invoice->id, $receipt->fresh()?->invoice_id);
        $this->assertSame(LimoInvoice::STATUS_PARTIAL, $invoice->fresh()?->status);
        $this->assertEqualsWithDelta(100.0, (float) $invoice->fresh()?->amount_paid, 0.001);
        // The trip that still owes reads exactly as before.
        $this->assertSame(LimoBooking::PAYMENT_UNPAID, $second->fresh()?->paymentState());
        $this->assertSame($done['before']['unpaid_total'], $done['after']['unpaid_total']);
        // Its customer could be asked for the whole bill; now only for what no receipt covers.
        $this->assertSame([['name' => 'Demo Travel', 'before' => 200.0, 'after' => 100.0]], $done['customers']);
    }

    public function test_the_trip_alone_when_the_invoice_is_not_certain(): void
    {
        $bare = $this->oldTrip();
        $onBare = $this->oldReceipt($bare->id, 100);

        $cancelled = $this->oldTrip(100, 100, true, null, true, true);
        $itsInvoice = $this->oldInvoice(100, $cancelled);
        $onCancelled = $this->oldReceipt($cancelled->id, 100);

        $twice = $this->oldTrip();
        $one = $this->oldInvoice(100, $twice);
        $two = $this->oldInvoice(100, null, (string) $twice->id);
        $onTwice = $this->oldReceipt($twice->id, 100);

        $billedElsewhere = $this->oldTrip();
        $other = LimoCustomer::query()->create(['name' => 'Other Company']);
        $theirs = $this->oldInvoice(100, $billedElsewhere, '', $other);
        $onElsewhere = $this->oldReceipt($billedElsewhere->id, 100);

        $done = $this->service()->tie(true);

        foreach ([[$onBare, $bare], [$onCancelled, $cancelled], [$onTwice, $twice], [$onElsewhere, $billedElsewhere]] as [$receipt, $trip]) {
            $this->assertSame($trip->id, $receipt->fresh()?->booking_id);
            $this->assertNull($receipt->fresh()?->invoice_id);
        }
        foreach ([$itsInvoice, $one, $two, $theirs] as $invoice) {
            $this->assertSame(LimoInvoice::STATUS_UNPAID, $invoice->fresh()?->status);
        }
        $this->assertSame(['count' => 4, 'amount' => 400.0], $done['tied']);
        $this->assertSame(['count' => 0, 'amount' => 0.0], $done['to_invoice']);
        $this->assertSame([
            LegacyReceiptBookings::TRIP_ONLY_CANCELLED,
            LegacyReceiptBookings::TRIP_ONLY_INVOICE_CUSTOMER,
            LegacyReceiptBookings::TRIP_ONLY_NO_INVOICE,
            LegacyReceiptBookings::TRIP_ONLY_SEVERAL,
        ], array_keys($done['trip_only']));
    }

    public function test_an_invoice_is_never_filled_past_its_total(): void
    {
        $trip = $this->oldTrip();
        $invoice = $this->oldInvoice(100, $trip);
        // The same money typed again in this ERP, on the invoice.
        LimoReceipt::query()->create(['invoice_id' => $invoice->id, 'customer_id' => $this->customer->id, 'date' => '2026-11-10', 'amount' => 100, 'method' => 'transfer']);
        $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->fresh()?->status);
        $receipt = $this->oldReceipt($trip->id, 100);

        $done = $this->service()->tie(true);

        $this->assertSame($trip->id, $receipt->fresh()?->booking_id);
        $this->assertNull($receipt->fresh()?->invoice_id);
        $this->assertEqualsWithDelta(100.0, (float) $invoice->fresh()?->amount_paid, 0.001);
        $this->assertSame([LegacyReceiptBookings::TRIP_ONLY_OVER_TOTAL => ['count' => 1, 'amount' => 100.0]], $done['trip_only']);
        $this->assertCount(1, $done['lists'][LegacyReceiptBookings::TRIP_ONLY_OVER_TOTAL]);
    }

    public function test_a_trip_that_would_read_differently_keeps_its_invoice_as_it_was(): void
    {
        // Reads unpaid: nothing received, 100 owed. The old receipt says 100 was paid.
        $trip = $this->oldTrip(100, 0, false);
        $invoice = $this->oldInvoice(100, $trip);
        $receipt = $this->oldReceipt($trip->id, 100);

        $done = $this->service()->tie(true);

        $this->assertSame($trip->id, $receipt->fresh()?->booking_id);
        $this->assertNull($receipt->fresh()?->invoice_id);
        $this->assertSame(LimoInvoice::STATUS_UNPAID, $invoice->fresh()?->status);
        $this->assertEqualsWithDelta(0.0, (float) $invoice->fresh()?->amount_paid, 0.001);
        $trip->refresh();
        $this->assertSame(LimoBooking::PAYMENT_UNPAID, $trip->paymentState());
        $this->assertSame(LimoBooking::PAYMENT_UNPAID, $trip->payment_status);
        $this->assertEqualsWithDelta(100.0, $trip->stillOwed(), 0.001);
        $this->assertSame([LegacyReceiptBookings::TRIP_ONLY_TRIP_CHANGES => ['count' => 1, 'amount' => 100.0]], $done['trip_only']);
        $this->assertSame(1, $done['after']['unpaid_trips']);
        $this->assertEqualsWithDelta(100.0, (float) $done['after']['unpaid_total'], 0.001);
    }

    public function test_a_receipt_that_does_not_agree_with_the_trip_is_left_alone(): void
    {
        $other = LimoCustomer::query()->create(['name' => 'Other Company']);
        $trip = $this->oldTrip();
        $this->oldInvoice(100, $trip);
        $underAnotherName = $this->oldReceipt($trip->id, 100, $other);

        $madeHere = $this->oldTrip(100, 100, true, null, false);
        $onMadeHere = $this->oldReceipt($madeHere->id, 100);

        $noSuchBooking = $this->oldReceipt(987654, 100);

        $done = $this->service()->tie(true);

        foreach ([$underAnotherName, $onMadeHere, $noSuchBooking] as $receipt) {
            $this->assertNull($receipt->fresh()?->booking_id);
            $this->assertNull($receipt->fresh()?->invoice_id);
        }
        $this->assertSame(['count' => 0, 'amount' => 0.0], $done['tied']);
        $this->assertSame([
            LegacyReceiptBookings::LEFT_NO_BOOKING => ['count' => 1, 'amount' => 100.0],
            LegacyReceiptBookings::LEFT_NOT_IMPORTED => ['count' => 1, 'amount' => 100.0],
            LegacyReceiptBookings::LEFT_OTHER_CUSTOMER => ['count' => 1, 'amount' => 100.0],
        ], $done['left']);
        $this->assertCount(1, $done['lists'][LegacyReceiptBookings::LEFT_OTHER_CUSTOMER]);
    }

    public function test_a_second_run_finds_nothing_and_undo_puts_everything_back(): void
    {
        $trip = $this->oldTrip();
        $invoice = $this->oldInvoice(100, $trip);
        $receipt = $this->oldReceipt($trip->id, 100);
        // A receipt taken in this ERP on another trip is nobody's business here.
        $live = $this->oldTrip(50, 0, false, null, false);
        $taken = app(\Modules\Limousine\Services\BookingPayments::class)->receive($live, 50);
        $this->assertNotNull($taken);

        $this->service()->tie(true);
        $this->assertSame(['count' => 0, 'amount' => 0.0], $this->service()->tie(true)['found']);

        $this->assertSame(['count' => 1, 'amount' => 100.0, 'invoices' => 1], $this->service()->untie(false));
        $this->assertSame($trip->id, $receipt->fresh()?->booking_id);

        $undone = $this->service()->untie(true);

        $this->assertSame(['count' => 1, 'amount' => 100.0, 'invoices' => 1], $undone);
        $this->assertNull($receipt->fresh()?->booking_id);
        $this->assertNull($receipt->fresh()?->invoice_id);
        $this->assertSame(LimoInvoice::STATUS_UNPAID, $invoice->fresh()?->status);
        $this->assertEqualsWithDelta(0.0, (float) $invoice->fresh()?->amount_paid, 0.001);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $trip->fresh()?->paymentState());
        $this->assertSame($live->id, $taken->fresh()?->booking_id);
    }

    public function test_the_command_only_lists_until_it_is_told_who_decided_and_how_many(): void
    {
        Storage::fake('local');
        $trip = $this->oldTrip();
        $invoice = $this->oldInvoice(100, $trip);
        $receipt = $this->oldReceipt($trip->id, 100);

        $this->artisan('limo:tie-old-receipts')
            ->expectsOutputToContain('WILL BE TIED to the trip they name')
            ->expectsOutputToContain('Listed only. Nothing was changed.')
            ->assertExitCode(0);
        $this->assertNull($receipt->fresh()?->booking_id);

        $this->artisan('limo:tie-old-receipts', ['--change' => true])
            ->expectsOutputToContain('--said-by must be the number of a user here.')
            ->assertExitCode(1);
        $this->artisan('limo:tie-old-receipts', ['--change' => true, '--said-by' => (string) $this->owner->id, '--expect' => '7'])
            ->expectsOutputToContain('--expect must be the number the report gives (1).')
            ->assertExitCode(1);
        $this->assertNull($receipt->fresh()?->booking_id);
        $this->assertSame(0, ActivityLog::query()->where('action', 'old_receipts_tied')->count());

        $this->artisan('limo:tie-old-receipts', ['--change' => true, '--said-by' => (string) $this->owner->id, '--expect' => '1'])
            ->expectsOutputToContain('Backup taken:')
            ->expectsOutputToContain('Done. 1 receipts tied.')
            ->assertExitCode(0);

        $this->assertSame($trip->id, $receipt->fresh()?->booking_id);
        $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->fresh()?->status);
        $log = ActivityLog::query()->where('action', 'old_receipts_tied')->sole();
        $this->assertStringContainsString('Decided by Owner O', (string) $log->description);

        $this->artisan('limo:tie-old-receipts', ['--undo' => true, '--change' => true, '--said-by' => (string) $this->owner->id, '--expect' => '1'])
            ->expectsOutputToContain('Done. 1 receipts are alone again.')
            ->assertExitCode(0);
        $this->assertNull($receipt->fresh()?->booking_id);
        $this->assertSame(LimoInvoice::STATUS_UNPAID, $invoice->fresh()?->status);
    }
}
