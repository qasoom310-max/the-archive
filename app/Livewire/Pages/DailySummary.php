<?php

declare(strict_types=1);

namespace App\Livewire\Pages;

use App\Erp\Business\Features;
use App\Erp\Settings\BusinessDay;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Pos\Enums\OrderState;
use Modules\Pos\Models\PosOrder;
use Modules\Purchases\Enums\PurchaseState;
use Modules\Purchases\Models\Purchase;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalOrderPayment;
use Modules\Rental\Models\RentalReceipt;

/**
 * Daily Summary — a one-glance owner's CASH-FLOW view for a day: money IN
 * (POS sales + Limousine and Rent A Car receipts, i.e. money actually received
 * that day; rental deposits are on the order, not receipts, so never count),
 * money OUT (confirmed purchases), and the Net Cash Flow
 * (sales − purchases). Net is shown red when negative so a cash-out day is
 * obvious. A date picker scopes the figures and a 7-day table gives the trend.
 * Admin-only (financial data).
 *
 * This is deliberately **cash in vs cash out**, NOT accounting profit: a
 * purchase converts cash into inventory (an asset), it isn't an expense until
 * the goods are sold (COGS). So buying a month of stock in one day shows as a
 * minus here by design — that's cash flow, not a loss.
 */
#[Layout('components.layouts.app')]
#[Title('Daily Summary')]
final class DailySummary extends Component
{
    #[Url(except: '')]
    public string $date = '';

    /** Which section's money list is open: '', 'limo' or 'rental'. */
    public string $detail = '';

    public string $detailDate = '';

    public function mount(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->seesReportPage('daily'), 403);

        if ($this->date === '') {
            $this->date = BusinessDay::of();
        }
    }

    /**
     * Money in / purchases / net for a single business day.
     *
     * Shop sales are counted over the business day ({@see BusinessDay}): with
     * the day starting at 08:00, a sale at 2 AM belongs to the evening before.
     * Limousine and Rent A Car receipts and purchases carry a date and no time,
     * so they stay on their date.
     *
     * @return array{pos: float, limo: float, rental: float, sales: float, purchases: float, net: float}
     */
    private function dayTotals(string $date): array
    {
        $pos = 0.0;
        if (Schema::hasTable('pos_orders')) {
            $pos = (float) PosOrder::query()
                ->where('state', OrderState::Done->value)
                ->where('ordered_at', '>=', BusinessDay::window($date)[0]->toDateTimeString())
                ->where('ordered_at', '<', BusinessDay::window($date)[1]->toDateTimeString())
                ->sum('total');
        }

        $limo = $this->receipts('limousine', 'limo_receipts', $date);
        $rental = $this->receipts('rental', 'rental_receipts', $date);
        // Money taken on rental orders (the Advance), dated since 23 Nov 2026.
        if ($this->uses('rental', 'rental_order_payments')) {
            $rental = round($rental + RentalOrderPayment::moneyOn($date), 2);
        }

        $purchases = 0.0;
        if (Schema::hasTable('purchases')) {
            $purchases = (float) Purchase::query()
                ->where('state', PurchaseState::Confirmed->value)
                ->whereDate('date', $date)
                ->sum('total');
        }

        $pos = round($pos, 2);
        $sales = round($pos + $limo + $rental, 2);
        $purchases = round($purchases, 2);

        return [
            'pos' => $pos,
            'limo' => $limo,
            'rental' => $rental,
            'sales' => $sales,
            'purchases' => $purchases,
            'net' => round($sales - $purchases, 2),
        ];
    }

    /** Money received in one car section on a date (0 where the section is not used). */
    private function receipts(string $module, string $table, string $date): float
    {
        if (! $this->uses($module, $table)) {
            return 0.0;
        }

        // A rental receipt counts only the NEW money it brought (new_money): a
        // receipt for money its order had already received is the paper only,
        // and that money is counted once, on the order. Older receipts: amount.
        if ($table === 'rental_receipts' && Schema::hasColumn($table, 'new_money')) {
            return round((float) DB::table($table)->whereDate('date', $date)->sum(DB::raw('COALESCE(new_money, amount)')), 2);
        }

        return round((float) DB::table($table)->whereDate('date', $date)->sum('amount'), 2);
    }

    /** @var array<string, bool> */
    private array $uses = [];

    /** Whether this database runs that section (its table exists and its app is on). */
    private function uses(string $module, string $table): bool
    {
        return $this->uses[$table] ??= Schema::hasTable($table) && Features::moduleAllowed($module);
    }

    /** Open the list of money received in one car section on one day. */
    public function showDetail(string $section, string $date): void
    {
        $table = ['limo' => ['limousine', 'limo_receipts'], 'rental' => ['rental', 'rental_receipts']][$section] ?? null;
        if ($table === null || ! $this->uses($table[0], $table[1])
            || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return;
        }

        $this->detail = $section;
        $this->detailDate = $date;
    }

    public function closeDetail(): void
    {
        $this->detail = '';
        $this->detailDate = '';
    }

    /**
     * The payments behind one section's figure for a day — the same rows the
     * total adds up, so the list always matches the number clicked.
     *
     * @return list<array{reference: string, customer: string, for: string, url: string|null, method: string, amount: float}>
     */
    private function detailRows(): array
    {
        $date = $this->detailDate;
        $method = static function (string $value, array $options): string {
            foreach ($options as $o) {
                if ($o['value'] === $value) {
                    return __($o['label']);
                }
            }

            return $value === '' ? '—' : __(ucfirst($value));
        };
        $rows = [];

        if ($this->detail === 'limo') {
            $receipts = LimoReceipt::query()
                ->with(['customer:id,name', 'booking:id,reference', 'invoice:id,booking_id,reference', 'invoice.booking:id,reference'])
                ->whereDate('date', $date)->orderBy('id')->get();
            $options = LimoReceipt::methodOptions();
            foreach ($receipts as $r) {
                $booking = $r->booking ?? $r->invoice?->booking;
                $rows[] = [
                    'reference' => (string) $r->reference,
                    'customer' => (string) $r->customer?->name,
                    'for' => $booking !== null ? (string) $booking->reference : (string) $r->invoice?->reference,
                    'url' => $booking !== null ? url('/app/limousine/booking/'.$booking->id) : url('/app/limousine/receipt/'.$r->id),
                    'method' => $method((string) $r->method, $options),
                    'amount' => (float) $r->amount,
                ];
            }
        }

        if ($this->detail === 'rental') {
            $options = RentalReceipt::methodOptions();
            $receipts = RentalReceipt::query()
                ->with(['customer:id,name', 'invoice:id,order_id,reference', 'invoice.order:id,reference'])
                ->whereDate('date', $date)->orderBy('id')->get();
            foreach ($receipts as $r) {
                // Same rule as the total: only the new money a receipt brought.
                $counted = (float) ($r->new_money ?? $r->amount);
                if (abs($counted) < 0.0005) {
                    continue;
                }
                $order = $r->invoice?->order;
                $rows[] = [
                    'reference' => (string) $r->reference,
                    'customer' => (string) $r->customer?->name,
                    'for' => $order !== null ? (string) $order->reference : (string) $r->invoice?->reference,
                    'url' => $order !== null ? url('/app/rental/order/'.$order->id) : url('/app/rental/receipt/'.$r->id),
                    'method' => $method((string) $r->method, $options),
                    'amount' => $counted,
                ];
            }

            if ($this->uses('rental', 'rental_order_payments')) {
                $payments = RentalOrderPayment::query()
                    ->with(['order:id,reference,customer_id', 'order.customer:id,name'])
                    ->whereIn('kind', RentalOrderPayment::MONEY_KINDS)
                    ->whereDate('date', $date)
                    ->whereIn('order_id', RentalOrder::query()->select('id'))
                    ->orderBy('id')->get();
                foreach ($payments as $p) {
                    $rows[] = [
                        'reference' => $p->kind === RentalOrderPayment::KIND_CORRECTION ? __('Correction') : __('Advance'),
                        'customer' => (string) $p->order?->customer?->name,
                        'for' => (string) $p->order?->reference,
                        'url' => url('/app/rental/order/'.$p->order_id),
                        'method' => $method((string) $p->method, $options),
                        'amount' => (float) $p->amount,
                    ];
                }
            }
        }

        return $rows;
    }

    public function render(): View
    {
        $selected = $this->date !== '' ? $this->date : BusinessDay::of();
        $base = Carbon::parse($selected);

        // 7-day trend ending on the selected day (most recent first).
        $history = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $base->copy()->subDays($i);
            $history[] = [
                'date' => $day->toDateString(),
                'label' => $day->isoFormat('ddd, DD-MMM'),
                'totals' => $this->dayTotals($day->toDateString()),
            ];
        }

        return view('livewire.pages.daily-summary', [
            'today' => $this->dayTotals($selected),
            'dayLabel' => $base->isoFormat('dddd, D MMMM YYYY'),
            'dayStartsAt' => BusinessDay::startHour(),
            'sources' => [
                'pos' => Schema::hasTable('pos_orders') && Features::moduleAllowed('pos'),
                'limo' => $this->uses('limousine', 'limo_receipts'),
                'rental' => $this->uses('rental', 'rental_receipts'),
            ],
            'history' => $history,
            'detailRows' => $this->detail !== '' ? $this->detailRows() : [],
            'detailLabel' => $this->detail !== '' ? Carbon::parse($this->detailDate)->isoFormat('dddd, D MMMM YYYY') : '',
        ]);
    }
}
