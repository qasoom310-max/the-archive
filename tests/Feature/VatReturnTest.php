<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Vat\VatReturn;
use App\Livewire\Pages\VatReturnPage;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalInvoice;
use Modules\Rental\Models\RentalOrder;
use Tests\TestCase;

/**
 * The quarterly VAT return: each sale counted once on the right NBR line, in
 * the period of its tax date (the earlier of invoice and supply), reversals in
 * the period they happen, and what the accountant must check listed apart.
 */
final class VatReturnTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-06 10:00:00');
        app(ModuleManager::class)->install('rental');
        app(ModuleManager::class)->install('limousine');
    }

    /** @param  array<string, mixed>  $extra */
    private function order(string $ref, string $start, float $subtotal, float $vat, string $state = RentalOrder::STATE_CLOSED, array $extra = []): RentalOrder
    {
        $order = new RentalOrder();
        $order->forceFill(array_merge([
            'reference' => $ref, 'state' => $state, 'rate_type' => 'daily', 'rate' => $subtotal,
            'start_date' => $start, 'end_date' => $start, 'subtotal' => $subtotal, 'discount' => 0, 'extra_charge' => 0,
            'delivery_charges' => 0, 'vat_rate' => 10, 'vat_amount' => $vat, 'total' => $subtotal + $vat,
        ], $extra))->saveQuietly();

        return $order;
    }

    /** @param  array<string, mixed>  $extra */
    private function leg(string $start, float $gross, float $vat = 0.0, string $to = 'BH', array $extra = [], ?string $from = 'BH'): LimoLeg
    {
        $customer = LimoCustomer::query()->create(['name' => 'Guest']);
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id]);

        return $booking->legs()->create(array_merge([
            'sequence' => 0, 'service_type' => LimoLeg::TYPE_TRANSFER, 'status' => LimoLeg::STATUS_COMPLETED,
            'from_location' => 'A', 'from_country' => $from, 'to_location' => 'B', 'to_country' => $to,
            'start_at' => $start . ' 09:00', 'rate' => $gross, 'rate_basis' => LimoLeg::BASIS_TRIP, 'days' => 1,
            'vat' => $vat, 'net_amount' => $gross + $vat, 'line_total' => $gross + $vat,
        ], $extra));
    }

    public function test_rental_orders_with_vat_go_on_standard_rated_sales_in_their_quarter(): void
    {
        $this->order('RO/1', '2026-10-01', 100, 10);
        $this->order('RO/2', '2026-12-31', 50, 5);
        $this->order('RO/early', '2026-09-30', 1000, 100);   // Q3
        $this->order('RO/late', '2027-01-01', 1000, 100);    // Q1 next year
        $this->order('RO/draft', '2026-11-01', 999, 99.9, RentalOrder::STATE_DRAFT); // not invoiced: no supply yet
        $this->order('RO/cancel', '2026-11-01', 999, 99.9, RentalOrder::STATE_CANCELLED);

        $r = (new VatReturn(2026, 4))->report();

        $this->assertSame(150.0, $r['lines'][VatReturn::S_STANDARD]['amount']);
        $this->assertSame(15.0, $r['lines'][VatReturn::S_STANDARD]['vat']);
        $this->assertSame(['RO/1', 'RO/2'], array_column($r['lines'][VatReturn::S_STANDARD]['rows'], 'document'));
        $this->assertSame(15.0, $r['totals']['sales_vat']);
    }

    public function test_the_tax_date_is_the_earlier_of_invoice_and_start_and_an_order_counts_once(): void
    {
        // Starts in January but invoiced in December: Q4 (the invoice comes first).
        $early = $this->order('RO/inv-first', '2027-01-05', 200, 20);
        RentalInvoice::query()->create(['order_id' => $early->id, 'issue_date' => '2026-12-20', 'total' => 220]);
        // Started in Q3, invoiced in Q4: Q3 — and never again in Q4.
        $late = $this->order('RO/started-q3', '2026-09-28', 300, 30);
        RentalInvoice::query()->create(['order_id' => $late->id, 'issue_date' => '2026-10-02', 'total' => 330]);
        // A draft with an invoice counts (the invoice is a tax point).
        $draft = $this->order('RO/draft-invoiced', '2026-11-10', 40, 4, RentalOrder::STATE_DRAFT);
        RentalInvoice::query()->create(['order_id' => $draft->id, 'issue_date' => '2026-11-09', 'total' => 44]);

        $q4 = (new VatReturn(2026, 4))->report();
        $q3 = (new VatReturn(2026, 3))->report();
        $q1 = (new VatReturn(2027, 1))->report();

        $this->assertSame(['RO/inv-first', 'RO/draft-invoiced'], array_column($q4['lines'][VatReturn::S_STANDARD]['rows'], 'document'));
        $this->assertSame(24.0, $q4['lines'][VatReturn::S_STANDARD]['vat']);
        $this->assertSame(['RO/started-q3'], array_column($q3['lines'][VatReturn::S_STANDARD]['rows'], 'document'));
        $this->assertSame([], $q1['lines'][VatReturn::S_STANDARD]['rows']);
    }

    public function test_delivery_is_in_the_taxable_amount_only_when_it_was_taxed(): void
    {
        $this->order('RO/new', '2026-11-01', 60, 7, extra: ['delivery_charges' => 10, 'delivery_taxed' => true, 'total' => 77]);
        $this->order('RO/old', '2026-11-02', 60, 6, extra: ['delivery_charges' => 10, 'delivery_taxed' => false, 'total' => 76]);

        $r = (new VatReturn(2026, 4))->report();

        $this->assertSame(130.0, $r['lines'][VatReturn::S_STANDARD]['amount']); // 70 + 60
        $this->assertSame(13.0, $r['lines'][VatReturn::S_STANDARD]['vat']);
        $untaxed = collect($r['attention'])->firstWhere('key', 'rental_untaxed_charges');
        $this->assertNotNull($untaxed);
        $this->assertSame(['RO/old'], array_column($untaxed['rows'], 'document'));
        $this->assertSame(10.0, $untaxed['amount']);
    }

    public function test_limousine_inside_bahrain_is_zero_rated_and_trips_abroad_are_flagged(): void
    {
        $this->leg('2026-10-10', 30);                 // Manama → airport: zero-rated
        $this->leg('2026-11-10', 120, 0, 'SA');       // to Saudi, charged 0%: zero line as charged + flagged
        $this->leg('2026-11-11', 100, 10);            // VAT typed: standard-rated
        $this->leg('2026-11-12', 80, 0, 'BH', [], 'SA'); // starts in Saudi: outside scope

        $r = (new VatReturn(2026, 4))->report();

        $this->assertSame(150.0, $r['lines'][VatReturn::S_ZERO]['amount']);
        $this->assertSame(0.0, $r['lines'][VatReturn::S_ZERO]['vat']);
        $this->assertSame(100.0, $r['lines'][VatReturn::S_STANDARD]['amount']);
        $this->assertSame(10.0, $r['lines'][VatReturn::S_STANDARD]['vat']);
        $abroad = collect($r['attention'])->firstWhere('key', 'limo_international_zero');
        $this->assertNotNull($abroad);
        $this->assertSame(120.0, $abroad['amount']);
        $this->assertSame(12.0, $abroad['rows'][0]['if_on_top']);
        $this->assertCount(1, $r['out_of_scope']);
        $this->assertSame(250.0, $r['totals']['sales_amount']);
    }

    public function test_a_trip_cancelled_after_its_invoice_comes_off_in_the_quarter_it_is_cancelled(): void
    {
        $leg = $this->leg('2026-09-20', 50, 5, 'BH', ['status' => LimoLeg::STATUS_CANCELLED, 'cancelled_at' => '2026-10-15 12:00', 'refund_outcome' => LimoLeg::REFUND_REFUNDED]);
        LimoInvoice::query()->create(['booking_id' => $leg->legable_id, 'issue_date' => '2026-09-15', 'total' => 55]);
        // Invoiced and cancelled in the same quarter: never counted.
        $same = $this->leg('2026-11-20', 70, 7, 'BH', ['status' => LimoLeg::STATUS_CANCELLED, 'cancelled_at' => '2026-11-25 12:00', 'refund_outcome' => LimoLeg::REFUND_REFUNDED]);
        LimoInvoice::query()->create(['booking_id' => $same->legable_id, 'issue_date' => '2026-11-01', 'total' => 77]);

        $q3 = (new VatReturn(2026, 3))->report();
        $q4 = (new VatReturn(2026, 4))->report();

        // Reported where it was invoiced…
        $this->assertSame(50.0, $q3['lines'][VatReturn::S_STANDARD]['amount']);
        $this->assertSame(5.0, $q3['lines'][VatReturn::S_STANDARD]['vat']);
        // …and reversed in the Adjustment column of the quarter it was cancelled.
        $this->assertSame(0.0, $q4['lines'][VatReturn::S_STANDARD]['amount']);
        $this->assertSame(-50.0, $q4['lines'][VatReturn::S_STANDARD]['adjustment']);
        $this->assertSame(-5.0, $q4['lines'][VatReturn::S_STANDARD]['vat']);
        $this->assertCount(1, $q4['lines'][VatReturn::S_STANDARD]['rows']);
    }

    public function test_expenses_fill_the_purchase_lines_and_the_net_vat_due(): void
    {
        $this->order('RO/1', '2026-11-01', 1000, 100);
        LimoExpense::query()->create(['date' => '2026-10-01', 'payee' => 'Garage', 'net_amount' => 200, 'vat_rate' => 10]);
        LimoExpense::query()->create(['date' => '2026-10-02', 'payee' => 'Khobar fuel', 'net_amount' => 20, 'vat_rate' => 15]);
        LimoExpense::query()->create(['date' => '2026-10-03', 'payee' => 'Parking', 'net_amount' => 3]);

        $r = (new VatReturn(2026, 4))->report();

        $this->assertSame(200.0, $r['lines'][VatReturn::P_STANDARD]['amount']);
        $this->assertSame(20.0, $r['lines'][VatReturn::P_STANDARD]['vat']);
        $this->assertSame(3.0, $r['lines'][VatReturn::P_OTHER]['amount']);
        $this->assertSame(80.0, $r['totals']['vat_due']);                 // 100 − 20; foreign VAT never claimed
        $this->assertNotNull(collect($r['attention'])->firstWhere('key', 'expense_foreign_vat'));
        $this->assertSame(75.0, VatReturn::netDue(80.0, 5.0, 10.0));     // 15 + 16 − 17
    }

    public function test_figures_that_need_a_look_are_listed_not_filed(): void
    {
        $this->order('RO/novat', '2026-11-01', 100, 0);
        $this->order('RO/odd', '2026-11-02', 100, 7.5);
        $cancelled = $this->order('RO/cx', '2026-11-03', 100, 10, RentalOrder::STATE_CANCELLED);
        RentalInvoice::query()->create(['order_id' => $cancelled->id, 'issue_date' => '2026-11-03', 'total' => 110]);
        RentalInvoice::query()->create(['order_id' => null, 'issue_date' => '2026-11-04', 'total' => 33]);

        $r = (new VatReturn(2026, 4))->report();
        $keys = array_column($r['attention'], 'key');

        foreach (['rental_no_vat', 'rental_vat_mismatch', 'rental_cancelled_invoiced', 'rental_loose_invoices'] as $key) {
            $this->assertContains($key, $keys);
        }
        // The no-VAT order is on no line; the invoiced-then-cancelled one still is (until a credit note).
        $this->assertSame(['RO/odd', 'RO/cx'], array_column($r['lines'][VatReturn::S_STANDARD]['rows'], 'document'));
    }

    public function test_the_page_is_for_the_owner_accountants_and_people_given_it(): void
    {
        $staff = User::factory()->create();
        $this->actingAs($staff)->get('/reports/vat-return')->assertForbidden();
        $this->actingAs($staff)->get('/reports/vat-return/export?year=2026&quarter=4')->assertForbidden();

        // A plain admin is not enough: company-wide tax figures.
        $this->actingAs(User::factory()->create(['is_admin' => true]))->get('/reports/vat-return')->assertForbidden();

        $accountant = User::factory()->create(['is_accountant' => true]);
        $this->order('RO/1', '2026-11-01', 100, 10);
        $this->actingAs($accountant);
        Livewire::test(VatReturnPage::class)
            ->assertSet('year', 2026)->assertSet('quarter', 4)
            ->assertSee('Standard rated sales at 10%')
            ->set('corrections', '5')->set('carriedForward', '2')
            ->assertSee(\App\Erp\Money\Currencies::format(13.0, 'BHD')); // 10 + 5 − 2

        $csv = $this->get('/reports/vat-return/export?year=2026&quarter=4')->assertOk()->streamedContent();
        $this->assertStringContainsString('"Standard rated sales at 10%",100.000,0.000,10.000', $csv);
        $this->assertStringContainsString('RO/1', $csv);

        $given = User::factory()->create();
        DB::table('users')->where('id', $given->id)->update(['report_pages' => json_encode(['vat_return'])]);
        $this->actingAs($given->fresh())->get('/reports/vat-return')->assertOk();
    }
}
