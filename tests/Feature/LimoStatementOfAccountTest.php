<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Limousine\Http\Controllers\LimoStatementController;
use Modules\Limousine\Livewire\CustomerSummary;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BookingPayments;
use Modules\Limousine\Services\LimoStatement;
use Modules\Limousine\Services\PaymentRefused;
use Modules\Limousine\Services\ReceiptAllocation;
use Tests\TestCase;

/**
 * The statement of account as the accountant reconciles it: payments matched
 * to invoices, customer credit kept apart from what is owed, the status of the
 * account, and the PDF, Excel copy and customer page agreeing on every figure.
 */
final class LimoStatementOfAccountTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-31 10:00:00');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function company(): LimoCustomer
    {
        return LimoCustomer::query()->create(['name' => 'Demo Trading Co.', 'type' => 'company']);
    }

    /** A billed trip, its invoice issued on $date and due 30 days later. */
    private function trip(LimoCustomer $customer, float $fare, string $date = '2026-12-20'): LimoBooking
    {
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'fare' => $fare]);
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Airport',
            'to_location' => 'Hotel', 'start_at' => $date . ' 09:00:00', 'days' => 1,
            'rate' => $fare, 'rate_basis' => 'trip', 'net_amount' => $fare,
            'status' => LimoLeg::STATUS_QUEUE, 'reference' => '10' . $booking->id,
        ]);
        $booking->syncInvoice()->forceFill([
            'issue_date' => $date,
            'due_date' => Carbon::parse($date)->addDays(30)->toDateString(),
        ])->save();

        return $booking;
    }

    private function invoiceOf(LimoBooking $booking): LimoInvoice
    {
        return LimoInvoice::query()->where('booking_id', $booking->id)->firstOrFail();
    }

    private function onAccount(LimoCustomer $customer, float $amount, string $date = '2026-12-28'): LimoReceipt
    {
        return LimoReceipt::query()->create([
            'customer_id' => $customer->id, 'date' => $date, 'amount' => $amount, 'method' => 'transfer',
        ]);
    }

    /** @return array<string, mixed> */
    private function statement(LimoCustomer $customer, string $from = '', string $to = ''): array
    {
        return app(LimoStatement::class)->build($customer, $from, $to);
    }

    public function test_every_line_carries_invoice_trip_and_receipt_references_with_both_dates(): void
    {
        $customer = $this->company();
        $trip = $this->trip($customer, 40, '2026-10-05');
        $trip->forceFill(['company_reference' => 'PO-1001'])->save();
        app(BookingPayments::class)->receive($trip, 40, 'transfer', on: Carbon::parse('2026-10-20'));

        $lines = $this->statement($customer)['lines'];
        $invoice = $this->invoiceOf($trip);
        $receipt = LimoReceipt::query()->firstOrFail();

        $this->assertCount(2, $lines);
        $this->assertSame((string) $invoice->reference, $lines[1]['reference']);
        $this->assertSame((string) $receipt->reference, $lines[1]['receipt']);
        $this->assertStringContainsString((string) $trip->reference, $lines[1]['booking']);
        $this->assertSame('PO-1001', $lines[1]['company_reference']);
        $this->assertSame('2026-10-05', $lines[1]['invoice_date']->toDateString());
        $this->assertSame('2026-10-20', $lines[1]['payment_date']->toDateString());
        $this->assertEqualsWithDelta(0.0, $lines[1]['balance'], 0.001);
    }

    public function test_money_on_account_is_customer_credit_not_a_negative_balance(): void
    {
        $customer = $this->company();
        $this->trip($customer, 25);
        $this->onAccount($customer, 40);

        $data = $this->statement($customer);

        $this->assertEqualsWithDelta(-15.0, $data['closing'], 0.001);
        $this->assertEqualsWithDelta(0.0, $data['outstanding'], 0.001);
        $this->assertEqualsWithDelta(15.0, $data['customerCredit'], 0.001);
        $this->assertSame(LimoStatement::STATUS_CREDIT, $data['status']);
    }

    public function test_a_nil_balance_with_an_unmatched_payment_is_never_called_settled(): void
    {
        // An unpaid bill and a loose payment of the same amount net to zero.
        // That is work for the accountant, not a settled account.
        $customer = $this->company();
        $this->trip($customer, 30);
        $this->onAccount($customer, 30);

        $data = $this->statement($customer);
        $this->assertEqualsWithDelta(0.0, $data['closing'], 0.001);
        $this->assertTrue($data['needsReconciliation']);
        $this->assertCount(1, $data['reconciliation']['unallocated']);
        $this->assertCount(1, $data['reconciliation']['openInvoices']);

        $html = view('limousine::statement-pdf', $data)->render();
        $this->assertStringNotContainsString('Account settled', $html);
        $this->assertStringContainsString('Reconciliation needed', $html);
    }

    public function test_a_truly_settled_account_still_says_so(): void
    {
        $customer = $this->company();
        $trip = $this->trip($customer, 30);
        app(BookingPayments::class)->receive($trip, 30, 'cash');

        $data = $this->statement($customer);

        $this->assertSame(LimoStatement::STATUS_PAID, $data['status']);
        $this->assertFalse($data['needsReconciliation']);
        $this->assertStringContainsString('Account settled', view('limousine::statement-pdf', $data)->render());
    }

    public function test_the_account_status_reads_unpaid_partial_and_overdue(): void
    {
        $customer = $this->company();
        $trip = $this->trip($customer, 100, '2026-12-20'); // due 19 Jan: not late yet
        $this->assertSame(LimoStatement::STATUS_UNPAID, $this->statement($customer)['status']);

        app(BookingPayments::class)->receive($trip, 40, 'cash');
        $this->assertSame(LimoStatement::STATUS_PARTIAL, $this->statement($customer)['status']);

        $this->trip($customer, 50, '2026-10-01'); // due 31 Oct: late
        $data = $this->statement($customer);
        $this->assertSame(LimoStatement::STATUS_OVERDUE, $data['status']);
        $this->assertEqualsWithDelta(50.0, $data['reconciliation']['overdue'], 0.001);
    }

    public function test_the_summary_adds_up(): void
    {
        $customer = $this->company();
        $old = $this->trip($customer, 40, '2026-10-05');
        app(BookingPayments::class)->receive($old, 10, 'cash', on: Carbon::parse('2026-10-10'));
        $new = $this->trip($customer, 60, '2026-12-05');
        app(BookingPayments::class)->receive($new, 20, 'cash', on: Carbon::parse('2026-12-10'));

        $data = $this->statement($customer, '2026-12-01', '2026-12-31');

        $this->assertEqualsWithDelta(30.0, $data['opening'], 0.001);
        $this->assertEqualsWithDelta(60.0, $data['charged'], 0.001);
        $this->assertEqualsWithDelta(20.0, $data['paid'], 0.001);
        $this->assertEqualsWithDelta(0.0, $data['credited'], 0.001);
        $this->assertEqualsWithDelta(70.0, $data['closing'], 0.001);
        $this->assertEqualsWithDelta($data['opening'] + $data['charged'] - $data['paid'] - $data['credited'], $data['closing'], 0.001);
    }

    public function test_a_corrected_payment_changes_every_balance_after_it(): void
    {
        $customer = $this->company();
        $trip = $this->trip($customer, 100, '2026-10-01');
        app(BookingPayments::class)->receive($trip, 30, 'cash', on: Carbon::parse('2026-10-10'));
        $this->trip($customer, 50, '2026-11-01');

        $this->assertEqualsWithDelta(120.0, last($this->statement($customer)['lines'])['balance'], 0.001);

        LimoReceipt::query()->firstOrFail()->forceFill(['amount' => 60])->save();

        $lines = $this->statement($customer)['lines'];
        $this->assertEqualsWithDelta(40.0, $lines[1]['balance'], 0.001);
        $this->assertEqualsWithDelta(90.0, $lines[2]['balance'], 0.001);
    }

    public function test_an_old_system_payment_on_a_bill_shows_as_a_credit_line(): void
    {
        // A bill brought over from the old system arrives with what was paid on
        // it there, and no receipt here.
        $customer = $this->company();
        $trip = $this->trip($customer, 80);
        $this->invoiceOf($trip)->forceFill(['amount_paid' => 80, 'status' => LimoInvoice::STATUS_PAID])->save();
        $trip->forceFill(['advance' => 80, 'payment_status' => LimoBooking::PAYMENT_PAID])->save();

        $data = $this->statement($customer);

        $this->assertEqualsWithDelta(0.0, $data['closing'], 0.001);
        $this->assertEqualsWithDelta(80.0, $data['credited'], 0.001);
        $this->assertSame(LimoStatement::STATUS_PAID, $data['status']);
    }

    public function test_a_trip_paid_on_without_a_receipt_matches_what_the_bookings_list_says(): void
    {
        // The Braxtone / Al Anood case: the trip was paid in the old system,
        // so the bookings list reads it paid. The bill must not read owed.
        $customer = $this->company();
        $trip = $this->trip($customer, 70);
        $trip->forceFill(['advance' => 70, 'payment_status' => LimoBooking::PAYMENT_PAID])->save();

        $data = $this->statement($customer);

        $this->assertEqualsWithDelta(0.0, $data['closing'], 0.001);
        $this->assertSame([], $data['reconciliation']['openInvoices']);
    }

    public function test_credit_is_applied_to_an_invoice_and_the_rest_stays_credit(): void
    {
        $customer = $this->company();
        $trip = $this->trip($customer, 30);
        $credit = $this->onAccount($customer, 50);

        $paid = app(ReceiptAllocation::class)->apply($credit, $this->invoiceOf($trip));

        // The receipt keeps its number for the part that paid the bill.
        $this->assertSame($credit->id, $paid->id);
        $this->assertEqualsWithDelta(30.0, (float) $paid->fresh()?->amount, 0.001);
        $this->assertSame(LimoInvoice::STATUS_PAID, $this->invoiceOf($trip)->status);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $trip->fresh()?->payment_status);

        $rest = LimoReceipt::query()->whereNull('invoice_id')->firstOrFail();
        $this->assertEqualsWithDelta(20.0, (float) $rest->amount, 0.001);
        $this->assertStringContainsString((string) $credit->reference, (string) $rest->notes);

        // Nothing received changed, only where it sits.
        $this->assertEqualsWithDelta(50.0, (float) LimoReceipt::query()->sum('amount'), 0.001);
        $data = $this->statement($customer);
        $this->assertEqualsWithDelta(20.0, $data['customerCredit'], 0.001);
        $this->assertSame([], $data['reconciliation']['openInvoices']);
    }

    public function test_a_payment_is_never_matched_twice(): void
    {
        $customer = $this->company();
        $first = $this->trip($customer, 30);
        $second = $this->trip($customer, 30);
        $credit = $this->onAccount($customer, 30);

        $allocation = app(ReceiptAllocation::class);
        $allocation->apply($credit, $this->invoiceOf($first));

        $this->expectException(PaymentRefused::class);
        $allocation->apply($credit, $this->invoiceOf($second));
    }

    public function test_credit_never_goes_on_more_than_an_invoice_still_owes(): void
    {
        $customer = $this->company();
        $trip = $this->trip($customer, 30);
        app(BookingPayments::class)->receive($trip, 25, 'cash');
        $credit = $this->onAccount($customer, 50);

        app(ReceiptAllocation::class)->apply($credit, $this->invoiceOf($trip), 50);

        $this->assertEqualsWithDelta(30.0, (float) $this->invoiceOf($trip)->amount_paid, 0.001);
        $this->assertEqualsWithDelta(45.0, (float) LimoReceipt::query()->whereNull('invoice_id')->sum('amount'), 0.001);
    }

    public function test_match_automatically_clears_the_oldest_bills_first(): void
    {
        $customer = $this->company();
        $old = $this->trip($customer, 20, '2026-10-01');
        $new = $this->trip($customer, 20, '2026-11-01');
        $this->onAccount($customer, 30);

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])->call('matchAll');

        $this->assertSame(LimoInvoice::STATUS_PAID, $this->invoiceOf($old)->status);
        $this->assertEqualsWithDelta(10.0, (float) $this->invoiceOf($new)->amount_paid, 0.001);
        $this->assertSame(0, LimoReceipt::query()->whereNull('invoice_id')->count());
    }

    public function test_a_trips_receipt_without_an_invoice_is_matched_to_its_own_bill_only(): void
    {
        $customer = $this->company();
        $trip = $this->trip($customer, 40);
        $other = $this->trip($customer, 40);
        // Money on the trip with no invoice linked (old receipts were written
        // this way): the advance already carries it.
        $trip->forceFill(['advance' => 15])->save();
        $receipt = LimoReceipt::query()->create([
            'customer_id' => $customer->id, 'booking_id' => $trip->id, 'date' => '2026-12-22', 'amount' => 15, 'method' => 'cash',
        ]);

        $allocation = app(ReceiptAllocation::class);
        $this->assertEqualsWithDelta(0.0, $allocation->room($receipt, $this->invoiceOf($other)), 0.001);

        $allocation->apply($receipt, $this->invoiceOf($trip));

        $this->assertEqualsWithDelta(15.0, (float) $this->invoiceOf($trip)->amount_paid, 0.001);
        // The advance is not raised a second time.
        $this->assertEqualsWithDelta(15.0, (float) $trip->fresh()?->advance, 0.001);
        $this->assertEqualsWithDelta(65.0, $this->statement($customer)['closing'], 0.001);
    }

    public function test_the_office_can_split_a_payment_by_hand_and_keep_the_rest_as_credit(): void
    {
        $customer = $this->company();
        $old = $this->trip($customer, 40, '2026-10-01');
        $new = $this->trip($customer, 60, '2026-11-01');

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])
            ->call('openPay')
            ->set('payAmount', '80')
            ->set('payManual', true)
            ->set('payAlloc', [(string) $old->invoices()->value('id') => '0', (string) $new->invoices()->value('id') => '60'])
            ->call('savePay')
            ->assertHasNoErrors();

        $this->assertEqualsWithDelta(0.0, (float) $this->invoiceOf($old)->amount_paid, 0.001);
        $this->assertSame(LimoInvoice::STATUS_PAID, $this->invoiceOf($new)->status);
        $this->assertEqualsWithDelta(20.0, (float) LimoReceipt::query()->whereNull('invoice_id')->sum('amount'), 0.001);
    }

    public function test_a_split_by_hand_cannot_give_an_invoice_more_than_it_owes(): void
    {
        $customer = $this->company();
        $trip = $this->trip($customer, 40);
        $this->trip($customer, 10);

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])
            ->call('openPay')
            ->set('payAmount', '80')
            ->set('payManual', true)
            ->set('payAlloc', [(string) $trip->invoices()->value('id') => '50'])
            ->call('savePay')
            ->assertHasErrors('payAlloc');

        $this->assertSame(0, LimoReceipt::query()->count());
    }

    public function test_the_page_and_the_statement_show_the_same_figures(): void
    {
        $customer = $this->company();
        $this->trip($customer, 40, '2026-10-05');
        $this->trip($customer, 25, '2026-11-12');
        $this->onAccount($customer, 30);

        $data = $this->statement($customer);

        Livewire::test(CustomerSummary::class, ['id' => $customer->id])
            ->assertViewHas('outstanding', $data['outstanding'])
            ->assertViewHas('customerCredit', $data['customerCredit'])
            ->assertViewHas('status', $data['status'])
            ->assertSee(__('Payments not matched to an invoice'));
    }

    public function test_the_excel_copy_holds_exactly_the_pdf_lines_and_summary(): void
    {
        $customer = $this->company();
        $trip = $this->trip($customer, 40, '2026-10-05');
        app(BookingPayments::class)->receive($trip, 15, 'cash', on: Carbon::parse('2026-10-08'));
        $this->onAccount($customer, 5);

        $data = $this->statement($customer);
        $book = (new LimoStatementController())->workbook($data);
        $sheet = $book->getSheet(0);

        // Headings on row 5, opening balance on 6, then the ledger lines.
        $this->assertSame(LimoStatement::headings(), $sheet->rangeToArray('A5:J5')[0]);
        foreach ($data['lines'] as $i => $line) {
            $expected = array_map(static fn ($v) => $v === '' ? null : $v, LimoStatement::cells($line));
            $actual = $sheet->rangeToArray('A' . (7 + $i) . ':J' . (7 + $i), null, true, false)[0];
            $this->assertEquals($expected, $actual, 'Excel row ' . $i . ' must match the PDF row.');
        }

        $closingRow = 7 + count($data['lines']);
        $this->assertEqualsWithDelta($data['closing'], (float) $sheet->getCell('J' . $closingRow)->getValue(), 0.001);
        $this->assertSame('Reconciliation', $book->getSheet(1)->getTitle());
        $book->disconnectWorksheets();
    }

    public function test_the_statement_downloads_as_excel(): void
    {
        $customer = $this->company();
        $this->trip($customer, 40);

        $response = (new LimoStatementController())->excel(
            $customer->id,
            \Illuminate\Http\Request::create('/', 'GET'),
            app(LimoStatement::class),
        );

        ob_start();
        $response->sendContent();
        $body = (string) ob_get_clean();

        $this->assertStringStartsWith('PK', $body);
        $this->assertStringContainsString('statement-Demo-Trading-Co..xlsx', (string) $response->headers->get('Content-Disposition'));
    }
}
