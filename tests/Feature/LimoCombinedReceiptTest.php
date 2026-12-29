<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Modules\Limousine\Http\Controllers\LimoReceiptExportController;
use Modules\Limousine\Livewire\Receipts;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Services\BookingPayments;
use Modules\Limousine\Services\LimoReceiptPdf;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * One receipt for several payments of one customer (the owner, 2026-12-29: a
 * company paid a trip in two parts and asked for one receipt). Only the paper
 * is combined; the payments stay two receipts in the system.
 */
final class LimoCombinedReceiptTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_accountant' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    private function booking(LimoCustomer $customer, float $fare): LimoBooking
    {
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'fare' => $fare]);
        $booking->legs()->create(['sequence' => 0, 'service_type' => 'transfer', 'status' => 'queue',
            'from_location' => 'Airport', 'to_location' => 'Hotel', 'rate' => $fare, 'net_amount' => $fare]);
        $booking->syncInvoice();

        return $booking;
    }

    /**
     * Two part payments of one booking, a day apart.
     *
     * @return array{0: LimoReceipt, 1: LimoReceipt}
     */
    private function twoPayments(): array
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Company', 'type' => 'company']);
        $booking = $this->booking($customer, 100);
        app(BookingPayments::class)->receive($booking, 40, 'cash');
        app(BookingPayments::class)->receive($booking->refresh(), 60, 'card');
        $receipts = LimoReceipt::query()->orderBy('id')->get();
        $receipts[0]->forceFill(['date' => '2026-12-27'])->save();
        $receipts[1]->forceFill(['date' => '2026-12-28'])->save();

        return [$receipts[0]->refresh(), $receipts[1]->refresh()];
    }

    public function test_one_receipt_lists_both_payments_and_their_total(): void
    {
        [$a, $b] = $this->twoPayments();

        $data = app(LimoReceiptPdf::class)->combinedViewData(collect([$b, $a]));

        $this->assertSame($a->reference . ', ' . $b->reference, $data['reference']);
        $this->assertSame(100.0, $data['amount']);
        $this->assertSame('28-Dec-2026', $data['date']);
        $this->assertCount(2, $data['payments']);
        $this->assertSame([40.0, 60.0], array_column($data['payments'], 'amount'));
        // The trips are listed once: the second payment says it is for the same ones.
        $this->assertCount(1, $data['payments'][0]['trips']);
        $this->assertSame([], $data['payments'][1]['trips']);
        $this->assertSame('For the same trips as above', $data['payments'][1]['note']);
        // Paid in full after the second payment.
        $this->assertSame(0.0, $data['balance']);
    }

    public function test_the_download_is_one_pdf_and_the_payments_stay_separate(): void
    {
        [$a, $b] = $this->twoPayments();

        $response = app(LimoReceiptExportController::class)->combined(Request::create('/x', 'GET', ['ids' => $a->id . ',' . $b->id]));

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
        $this->assertStringContainsString('receipt-' . str_replace('/', '-', (string) $a->reference) . '-' . str_replace('/', '-', (string) $b->reference) . '.pdf',
            (string) $response->headers->get('Content-Disposition'));
        // Nothing was merged in the records.
        $this->assertSame(2, LimoReceipt::query()->count());
        $this->assertSame([40.0, 60.0], LimoReceipt::query()->orderBy('id')->pluck('amount')->map(static fn ($v): float => (float) $v)->all());
    }

    public function test_payments_of_two_customers_are_refused(): void
    {
        [$a] = $this->twoPayments();
        $other = LimoCustomer::query()->create(['name' => 'Someone Else']);
        app(BookingPayments::class)->receive($this->booking($other, 30), 30, 'cash');
        $c = LimoReceipt::query()->where('customer_id', $other->id)->sole();

        try {
            app(LimoReceiptExportController::class)->combined(Request::create('/x', 'GET', ['ids' => $a->id . ',' . $c->id]));
            $this->fail('Two customers were combined.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_one_payment_alone_is_refused(): void
    {
        [$a] = $this->twoPayments();

        $this->expectException(HttpException::class);
        app(LimoReceiptExportController::class)->combined(Request::create('/x', 'GET', ['ids' => (string) $a->id]));
    }

    public function test_the_list_offers_it_only_for_one_customers_payments(): void
    {
        [$a, $b] = $this->twoPayments();
        $other = LimoCustomer::query()->create(['name' => 'Someone Else']);
        app(BookingPayments::class)->receive($this->booking($other, 30), 30, 'cash');
        $c = LimoReceipt::query()->where('customer_id', $other->id)->sole();

        Livewire::test(Receipts::class, ['tab' => 'all'])
            ->set('selected', [(string) $a->id])
            ->assertDontSeeHtml('data-combined-receipt')
            ->set('selected', [(string) $a->id, (string) $b->id])
            ->assertSeeHtml('data-combined-receipt')
            ->assertSee('One receipt for these payments')
            ->set('selected', [(string) $a->id, (string) $c->id])
            ->assertSeeHtml('data-combined-receipt-hint')
            ->assertDontSee('One receipt for these payments');
    }

    public function test_a_single_receipt_still_prints_as_before(): void
    {
        [$a] = $this->twoPayments();

        $data = app(LimoReceiptPdf::class)->viewData($a);
        $this->assertCount(1, $data['payments']);
        $this->assertSame(40.0, $data['payments'][0]['amount']);
        $this->assertStringStartsWith('%PDF', app(LimoReceiptPdf::class)->render($a));
    }
}
