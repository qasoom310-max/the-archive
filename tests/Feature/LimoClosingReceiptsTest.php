<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Limousine\Console\SwapClosingReceipts;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BookingPayments;
use Modules\Limousine\Services\ClosingReceipts;
use RuntimeException;
use Tests\TestCase;

/**
 * Old invoices were made to read Paid by typing a receipt noted "paid in old
 * system". Where the old system's own receipts cover the invoice, that receipt
 * is taken out and they pay it instead; everything a person reads stays as it
 * was, and the swap can be put back exactly.
 */
final class LimoClosingReceiptsTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private LimoCustomer $customer;

    private int $number = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        app(ModuleManager::class)->install('limousine');
        // A module's commands register at boot, before this test installed it.
        $this->app->make(Kernel::class)->registerCommand(new SwapClosingReceipts());

        $this->owner = User::factory()->create(['name' => 'Owner O', 'is_admin' => true, 'is_super_admin' => true]);
        $this->customer = LimoCustomer::query()->create(['name' => 'Demo Travel']);
    }

    /** A trip the way the old system's import left it. */
    private function oldTrip(float $fare = 100, float $advance = 100, bool $paid = true, bool $cancelled = false): LimoBooking
    {
        $booking = LimoBooking::query()->create(['customer_id' => $this->customer->id, 'pickup_at' => '2025-03-01 10:00:00']);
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
            'imported_at' => '2026-09-04 12:00:00',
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

    /** A receipt of the old system, already given the trip its notes name. */
    private function oldReceipt(LimoBooking $trip, float $amount, ?LimoCustomer $customer = null): LimoReceipt
    {
        $receipt = new LimoReceipt();
        $receipt->forceFill([
            'reference' => 'L-RCPT' . (++$this->number),
            'customer_id' => ($customer ?? $this->customer)->id,
            'booking_id' => $trip->id,
            'date' => '2025-03-05',
            'amount' => $amount,
            'method' => 'cash',
            'auto' => false,
            'notes' => "Imported from previous system. | Booking #{$trip->id} (not on file)",
            'confirmed_at' => '2026-09-03 09:00:00',
            'confirmed_by' => 'Import (previous system)',
        ]);
        $receipt->save();

        return $receipt;
    }

    /** The receipt "Receive payment" wrote when an old invoice was closed by hand. */
    private function closing(LimoInvoice $invoice, float $amount, ?LimoBooking $trip = null, string $note = 'paid in old system long time ago'): LimoReceipt
    {
        $payments = app(BookingPayments::class);
        $on = Carbon::parse('2026-11-17');
        $receipt = $trip !== null
            ? $payments->receive($trip, $amount, 'transfer', $note, 'batch-1', $on, $invoice)
            : $payments->receiveForCharge($invoice, $amount, 'transfer', $note, 'batch-1', $on);
        $this->assertNotNull($receipt);

        return $receipt;
    }

    private function service(): ClosingReceipts
    {
        return app(ClosingReceipts::class);
    }

    public function test_the_closing_receipt_goes_and_the_old_receipt_pays_the_invoice(): void
    {
        $trip = $this->oldTrip();
        $invoice = $this->oldInvoice(100, $trip);
        $old = $this->oldReceipt($trip, 100);
        $closing = $this->closing($invoice, 100, $trip);
        $this->assertEqualsWithDelta(200.0, (float) $trip->fresh()?->advance, 0.001);
        $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->fresh()?->status);

        $done = $this->service()->swap(true);

        $this->assertNull(LimoReceipt::query()->find($closing->id));
        $old->refresh();
        $this->assertSame($invoice->id, $old->invoice_id);
        $this->assertSame('2025-03-05', $old->date?->toDateString());
        $this->assertEqualsWithDelta(100.0, $old->amount, 0.001);

        $invoice->refresh();
        $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->status);
        $this->assertEqualsWithDelta(100.0, $invoice->amount_paid, 0.001);

        $trip->refresh();
        $this->assertEqualsWithDelta(100.0, $trip->advance, 0.001);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $trip->paymentState());
        $this->assertEqualsWithDelta(0.0, $trip->stillOwed(), 0.001);

        $this->assertSame(['count' => 1, 'amount' => 100.0], $done['found']);
        $this->assertSame(['count' => 1, 'amount' => 100.0], $done['removed']);
        $this->assertSame(['count' => 1, 'amount' => 100.0], $done['linked']);
        $this->assertSame(['swapped' => 1, 'paid' => 1, 'part' => 0], $done['invoices']);
        $this->assertSame(['count' => 1, 'amount' => 100.0], $done['trips']);
        $this->assertSame([], $done['left']);
        $this->assertSame(2, (int) $done['before']['receipts']);
        $this->assertSame(1, (int) $done['after']['receipts']);
        $this->assertEqualsWithDelta(100.0, (float) $done['after']['receipts_total'], 0.001);
        $this->assertCount(1, $done['presses']);
        $this->assertStringContainsString('paid in old system long time ago', $done['presses'][0]);
        $this->assertNotNull($done['kept']);
        Storage::disk('local')->assertExists((string) $done['kept']);
    }

    public function test_looking_only_reports_the_same_and_saves_nothing(): void
    {
        $trip = $this->oldTrip();
        $invoice = $this->oldInvoice(100, $trip);
        $old = $this->oldReceipt($trip, 100);
        $closing = $this->closing($invoice, 100, $trip);

        $would = $this->service()->swap(false);

        $this->assertSame(['count' => 1, 'amount' => 100.0], $would['removed']);
        $this->assertNull($would['kept']);
        $this->assertNotNull(LimoReceipt::query()->find($closing->id));
        $this->assertNull($old->fresh()?->invoice_id);
        $this->assertEqualsWithDelta(200.0, (float) $trip->fresh()?->advance, 0.001);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $done = $this->service()->swap(true);
        $this->assertSame($would['removed'], $done['removed']);
        $this->assertSame($would['linked'], $done['linked']);
        $this->assertSame($would['after'], $done['after']);
    }

    public function test_an_invoice_for_several_trips_takes_the_old_receipts_of_all_of_them(): void
    {
        $a = $this->oldTrip(60, 60);
        $b = $this->oldTrip(40, 40);
        $invoice = $this->oldInvoice(100, null, $a->id . ', ' . $b->id);
        $ra = $this->oldReceipt($a, 60);
        $rb = $this->oldReceipt($b, 40);
        $closing = $this->closing($invoice, 100);
        $this->assertNull($closing->booking_id);

        $done = $this->service()->swap(true);

        $this->assertNull(LimoReceipt::query()->find($closing->id));
        $this->assertSame($invoice->id, $ra->fresh()?->invoice_id);
        $this->assertSame($invoice->id, $rb->fresh()?->invoice_id);
        $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->fresh()?->status);
        // The receipt was on no trip, so no trip's advance had been raised.
        $this->assertSame(['count' => 0, 'amount' => 0.0], $done['trips']);
        $this->assertEqualsWithDelta(60.0, (float) $a->fresh()?->advance, 0.001);
        $this->assertSame(['count' => 2, 'amount' => 100.0], $done['linked']);
    }

    public function test_an_invoice_the_old_receipts_do_not_cover_is_left_exactly_as_it_is(): void
    {
        // Covers less: 40 of the 100 the closing receipt put on it.
        $less = $this->oldTrip();
        $lessInvoice = $this->oldInvoice(100, $less);
        $lessOld = $this->oldReceipt($less, 40);
        $lessClosing = $this->closing($lessInvoice, 100, $less);

        // No old receipt at all.
        $none = $this->oldTrip(80, 80);
        $noneInvoice = $this->oldInvoice(80, $none);
        $noneClosing = $this->closing($noneInvoice, 80, $none);

        // The only old receipt is under another customer: not counted.
        $other = LimoCustomer::query()->create(['name' => 'Someone Else']);
        $foreign = $this->oldTrip(70, 70);
        $foreignInvoice = $this->oldInvoice(70, $foreign);
        $foreignOld = $this->oldReceipt($foreign, 70, $other);
        $foreignClosing = $this->closing($foreignInvoice, 70, $foreign);

        // The old receipts would put more than its total on the invoice.
        $over = $this->oldTrip(50, 50);
        $overInvoice = $this->oldInvoice(50, $over);
        $overOld = $this->oldReceipt($over, 90);
        $overClosing = $this->closing($overInvoice, 50, $over);

        // The trip is billed by a second invoice too.
        $twice = $this->oldTrip(30, 30);
        $twiceInvoice = $this->oldInvoice(30, $twice);
        $this->oldInvoice(30, null, (string) $twice->id);
        $twiceOld = $this->oldReceipt($twice, 30);
        $twiceClosing = $this->closing($twiceInvoice, 30, $twice);

        $done = $this->service()->swap(true);

        $this->assertSame(['count' => 0, 'amount' => 0.0], $done['removed']);
        $this->assertNull($done['kept']);
        $this->assertSame([
            ClosingReceipts::LEFT_COVERS_LESS => ['count' => 1, 'amount' => 100.0],
            ClosingReceipts::LEFT_NO_OLD => ['count' => 2, 'amount' => 150.0],
            ClosingReceipts::LEFT_OVER_TOTAL => ['count' => 1, 'amount' => 50.0],
            ClosingReceipts::LEFT_SEVERAL => ['count' => 1, 'amount' => 30.0],
        ], $done['left']);
        $this->assertStringContainsString('not counted', $done['lists'][ClosingReceipts::LEFT_NO_OLD][1]);

        foreach ([$lessClosing, $noneClosing, $foreignClosing, $overClosing, $twiceClosing] as $closing) {
            $this->assertNotNull(LimoReceipt::query()->find($closing->id));
        }
        foreach ([$lessOld, $foreignOld, $overOld, $twiceOld] as $old) {
            $this->assertNull($old->fresh()?->invoice_id);
        }
        foreach ([$lessInvoice, $noneInvoice, $foreignInvoice, $overInvoice, $twiceInvoice] as $invoice) {
            $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->fresh()?->status);
        }
        $this->assertEqualsWithDelta(200.0, (float) $less->fresh()?->advance, 0.001);
        $this->assertSame($done['before'], $done['after']);
    }

    public function test_a_cancelled_trips_receipt_is_never_given_an_invoice(): void
    {
        $live = $this->oldTrip(60, 60);
        $gone = $this->oldTrip(40, 40, true, true);
        $invoice = $this->oldInvoice(100, null, $live->id . ', ' . $gone->id);
        $this->oldReceipt($live, 60);
        $cancelled = $this->oldReceipt($gone, 40);
        $closing = $this->closing($invoice, 100);

        $done = $this->service()->swap(true);

        $this->assertSame([ClosingReceipts::LEFT_COVERS_LESS => ['count' => 1, 'amount' => 100.0]], $done['left']);
        $this->assertNotNull(LimoReceipt::query()->find($closing->id));
        $this->assertNull($cancelled->fresh()?->invoice_id);
    }

    public function test_real_money_and_the_imports_own_receipts_are_never_touched(): void
    {
        // Real money taken in this ERP on an old invoice: its note says nothing about the old system.
        $trip = $this->oldTrip(100, 0, false);
        $invoice = $this->oldInvoice(100, $trip);
        $this->oldReceipt($trip, 100);
        $real = $this->closing($invoice, 100, $trip, 'transfer of 15 November');

        // An old receipt already on its invoice.
        $paid = $this->oldTrip();
        $paidInvoice = $this->oldInvoice(100, $paid);
        $onInvoice = $this->oldReceipt($paid, 100);
        DB::table('limo_receipts')->where('id', $onInvoice->id)->update(['invoice_id' => $paidInvoice->id]);

        $done = $this->service()->swap(true);

        $this->assertSame(['count' => 0, 'amount' => 0.0], $done['found']);
        $this->assertNotNull(LimoReceipt::query()->find($real->id));
        $this->assertSame($paidInvoice->id, $onInvoice->fresh()?->invoice_id);
        $this->assertSame($done['before'], $done['after']);
    }

    public function test_a_trip_that_would_read_differently_keeps_its_closing_receipt(): void
    {
        // 30 had been paid on the trip; the closing receipt put the other 70 on it.
        $trip = $this->oldTrip(100, 30, false);
        $invoice = $this->oldInvoice(100, $trip);
        $old = $this->oldReceipt($trip, 70);
        $closing = $this->closing($invoice, 70, $trip);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $trip->fresh()?->paymentState());

        $done = $this->service()->swap(true);

        // Without it the trip would read part paid (30 on the trip, 70 on its invoice: the larger counts).
        $this->assertSame([ClosingReceipts::LEFT_WOULD_CHANGE => ['count' => 1, 'amount' => 70.0]], $done['left']);
        $this->assertNotNull(LimoReceipt::query()->find($closing->id));
        $this->assertNull($old->fresh()?->invoice_id);
        $this->assertEqualsWithDelta(100.0, (float) $trip->fresh()?->advance, 0.001);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $trip->fresh()?->paymentState());
        $this->assertStringContainsString('would go from paid to', $done['lists'][ClosingReceipts::LEFT_WOULD_CHANGE][0]);
    }

    public function test_a_closing_receipt_the_system_did_not_put_on_the_trip_is_left(): void
    {
        // Typed against the invoice on the Receipts screen and given its trip later:
        // the trip's advance never rose by it, so nothing may come off the advance.
        $trip = $this->oldTrip();
        $invoice = $this->oldInvoice(100, $trip);
        $old = $this->oldReceipt($trip, 100);
        $typed = new LimoReceipt();
        $typed->forceFill(['invoice_id' => $invoice->id, 'booking_id' => $trip->id, 'customer_id' => $this->customer->id,
            'date' => '2026-11-17', 'amount' => 100, 'method' => 'transfer', 'auto' => false, 'notes' => 'Paid in OLD SYSTEM']);
        $typed->save();

        $done = $this->service()->swap(true);

        $this->assertSame([ClosingReceipts::LEFT_NOT_TAKEN_ON_TRIP => ['count' => 1, 'amount' => 100.0]], $done['left']);
        $this->assertNotNull(LimoReceipt::query()->find($typed->id));
        $this->assertNull($old->fresh()?->invoice_id);
        $this->assertEqualsWithDelta(100.0, (float) $trip->fresh()?->advance, 0.001);
    }

    public function test_a_second_run_finds_nothing_and_undo_puts_everything_back(): void
    {
        $trip = $this->oldTrip();
        $invoice = $this->oldInvoice(100, $trip);
        $old = $this->oldReceipt($trip, 100);
        $closing = $this->closing($invoice, 100, $trip);
        $was = DB::table('limo_receipts')->where('id', $closing->id)->first();
        $this->assertNotNull($was);

        $done = $this->service()->swap(true);
        $this->assertSame(['count' => 0, 'amount' => 0.0], $this->service()->swap(true)['found']);

        $would = $this->service()->restore(false);
        $this->assertSame(1, $would['count']);
        $this->assertNull(LimoReceipt::query()->find($closing->id));

        $undone = $this->service()->restore(true);

        $this->assertSame(['count' => 1, 'amount' => 100.0, 'invoices' => 1, 'file' => basename((string) $done['kept'])], $undone);
        // Every column as it was: the same number, date, note and confirmation.
        $this->assertEquals($was, DB::table('limo_receipts')->where('id', $closing->id)->first());
        $this->assertNull($old->fresh()?->invoice_id);
        $this->assertSame($trip->id, $old->fresh()?->booking_id);
        $this->assertEqualsWithDelta(200.0, (float) $trip->fresh()?->advance, 0.001);
        $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->fresh()?->status);
        $this->assertEqualsWithDelta(100.0, (float) $invoice->fresh()?->amount_paid, 0.001);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $trip->fresh()?->paymentState());

        // The same swap is never put back twice.
        Storage::disk('local')->assertMissing((string) $done['kept']);
        $this->expectException(RuntimeException::class);
        $this->service()->restore(true);
    }

    public function test_the_command_only_lists_until_it_is_told_who_decided_and_how_many(): void
    {
        $trip = $this->oldTrip();
        $invoice = $this->oldInvoice(100, $trip);
        $old = $this->oldReceipt($trip, 100);
        $closing = $this->closing($invoice, 100, $trip);

        $this->artisan('limo:swap-closing-receipts')
            ->expectsOutputToContain('WILL BE TAKEN OUT')
            ->expectsOutputToContain('Listed only. Nothing was changed.')
            ->assertExitCode(0);
        $this->assertNotNull(LimoReceipt::query()->find($closing->id));

        $this->artisan('limo:swap-closing-receipts', ['--change' => true])
            ->expectsOutputToContain('--said-by must be the number of a user here.')
            ->assertExitCode(1);
        $this->artisan('limo:swap-closing-receipts', ['--change' => true, '--said-by' => (string) $this->owner->id, '--expect' => '7'])
            ->expectsOutputToContain('--expect must be the number the report gives (1).')
            ->assertExitCode(1);
        $this->assertNotNull(LimoReceipt::query()->find($closing->id));
        $this->assertSame(0, ActivityLog::query()->where('action', 'closing_receipts_swapped')->count());

        $this->artisan('limo:swap-closing-receipts', ['--change' => true, '--said-by' => (string) $this->owner->id, '--expect' => '1'])
            ->expectsOutputToContain('Backup taken:')
            ->expectsOutputToContain('Kept for undo:')
            ->expectsOutputToContain('Done. 1 receipts taken out.')
            ->assertExitCode(0);

        $this->assertNull(LimoReceipt::query()->find($closing->id));
        $this->assertSame($invoice->id, $old->fresh()?->invoice_id);
        $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->fresh()?->status);
        $log = ActivityLog::query()->where('action', 'closing_receipts_swapped')->sole();
        $this->assertStringContainsString('Decided by Owner O', (string) $log->description);

        $this->artisan('limo:swap-closing-receipts', ['--undo' => true])
            ->expectsOutputToContain('took out 1 receipts')
            ->expectsOutputToContain('Listed only. Nothing was changed.')
            ->assertExitCode(0);
        $this->assertNull(LimoReceipt::query()->find($closing->id));

        $this->artisan('limo:swap-closing-receipts', ['--undo' => true, '--change' => true, '--said-by' => (string) $this->owner->id, '--expect' => '1'])
            ->expectsOutputToContain('Done. 1 receipts are back.')
            ->assertExitCode(0);
        $this->assertNotNull(LimoReceipt::query()->find($closing->id));
        $this->assertNull($old->fresh()?->invoice_id);
        $this->assertSame(1, ActivityLog::query()->where('action', 'closing_receipts_restored')->count());
    }
}
