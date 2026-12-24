<?php

declare(strict_types=1);

namespace App\Erp\Reports;

use App\Erp\Business\Features;
use App\Erp\Hr\PayrollCalculator;
use App\Erp\Vat\VatReturn;
use App\Models\Employee;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyMove;
use Modules\Limousine\Support\DriverBalances;
use Modules\Limousine\Support\TripCommissions;
use Modules\Rental\Models\RentalMaintenance;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalOrderPayment;
use Modules\Rental\Models\RentalReceipt;
use Modules\Rental\Support\CarInstallmentsMoney;
use Throwable;

/**
 * Money that really moved in a month, for a limousine / rent a car business:
 * what came in and what went out, each counted on the day it moved. Not
 * invoices and not the value of trips. It sits beside {@see MonthlyFinancials}
 * (the shop's sales-and-stock figures), which it never touches.
 *
 * Three rules shape every figure:
 *
 *  1. A line whose book has never been used in this database has NO amount
 *     (null), never 0. Nobody writing a cost down is not the same as the cost
 *     being nothing, so the page prints "not counted yet" for it. A book that
 *     is in use but has nothing this month is a true 0.
 *  2. Cash changing hands is not a cost. Petty-cash top-ups, cash given to a
 *     driver and cash handed back are never added: only the bills are.
 *  3. A bill is counted once. A petty-cash bill that already stands in the
 *     expense book is counted there and not a second time.
 *
 * Every module table is checked for existence as well as for its app being
 * on: the main database holds every module's tables, and a database can be a
 * few migrations behind. A missing table blanks a line; it never breaks the
 * page.
 *
 * The class returns keys and numbers only. Every word the owner reads lives
 * in the page, so it can be translated.
 *
 * @phpstan-type Line array{key: string, amount: float|null}
 * @phpstan-type OwedRow array{key: string, amount: float|null, state: string}
 */
final class MonthlyMoneyMoved
{
    /** A figure. */
    public const COUNTED = 'counted';

    /** The book behind the line has never been used here: nobody writes it down. */
    public const UNUSED = 'unused';

    /** The record that would hold it is still being built. */
    public const PENDING = 'pending';

    /** This viewer may not see the figure. */
    public const HIDDEN = 'hidden';

    /** It could not be worked out just now. */
    public const FAILED = 'failed';

    /**
     * Money typed on a rental order carries a date only since 23 Nov 2026, so
     * a month before this one reads too low and the page says so.
     */
    private const ORDER_MONEY_COMPLETE_FROM = '2026-12';

    /** @var array<string, bool> */
    private array $tables = [];

    /** @var array<string, bool> */
    private array $columns = [];

    private ?CarInstallmentsMoney $carMoney = null;

    private readonly OtherCompanyPayments $otherCompanies;

    /**
     * `$otherCompanies` is left out until somebody binds a reader for it in
     * the container (see {@see OtherCompanyPayments}): the line then reads
     * "not counted yet".
     */
    public function __construct(private readonly PayrollCalculator $payroll, ?OtherCompanyPayments $otherCompanies = null)
    {
        $this->otherCompanies = $otherCompanies ?? new NoOtherCompanyPayments();
    }

    /**
     * Which halves this database shows. The app must be on AND its tables
     * here: with no business type chosen every app reads as on, and the main
     * database holds every module's tables. So a database that never chose a
     * type counts as a car business only once it holds a booking or an order;
     * otherwise a shop on the old settings would be shown the car lines.
     *
     * @return array{limousine: bool, rental: bool, shop: bool}
     */
    public function sections(): array
    {
        return [
            'limousine' => Features::moduleAllowed('limousine') && $this->chosenOrUsed('limo_bookings'),
            'rental' => Features::moduleAllowed('rental') && $this->chosenOrUsed('rental_orders'),
            'shop' => Features::moduleAllowed('pos') && $this->has('pos_orders'),
        ];
    }

    /** The app's table is here, and the business chose its type or has used the app. */
    private function chosenOrUsed(string $table): bool
    {
        if (! $this->has($table)) {
            return false;
        }

        return Features::configuredType() !== null || DB::table($table)->exists();
    }

    /** Whether this database runs cars at all (so the block belongs on its page). */
    public function applies(): bool
    {
        $sections = $this->sections();

        return $sections['limousine'] || $sections['rental'];
    }

    /**
     * @return array{
     *   period: string,
     *   sections: array{limousine: bool, rental: bool, shop: bool},
     *   in: list<Line>,
     *   out: list<Line>,
     *   total_in: float|null,
     *   total_out: float|null,
     *   left: float|null,
     *   missing_in: list<string>,
     *   missing_out: list<string>,
     *   unconfirmed: float|null,
     *   rental_in: array{receipts: float, typed: float, early: bool},
     *   other_companies: array{trips: int, cost: float, no_amount: int, orders: int, order_cost: float, orders_no_amount: int},
     *   other_companies_pending: bool,
     *   bill_types: list<array{key: string, amount: float}>,
     *   warnings: list<array{key: string, bills: float, line: float}>,
     *   refunds: array{count: int, amount: float}|null,
     *   paid_no_receipt: array{count: int, shortfall: float}|null,
     *   undated: array{in_count: int, in_amount: float, out_count: int, out_amount: float},
     *   car_bills_have_no_page: bool,
     *   cars_not_answered: int,
     *   since: array<string, string|null>,
     *   set_up: array{salaries: bool, monthly_bills: bool}
     * }
     */
    public function forMonth(string $period): array
    {
        $sections = $this->sections();
        $start = Carbon::parse($period . '-01')->startOfMonth();
        $first = $start->toDateString();
        $last = $start->copy()->endOfMonth()->toDateString();

        $in = [];
        $out = [];
        $unconfirmed = null;
        $rentalIn = ['receipts' => 0.0, 'typed' => 0.0, 'early' => false];
        $billTypes = [];

        if ($sections['limousine']) {
            $limousine = $this->limousineIn($first, $last);
            $unconfirmed = $limousine['unconfirmed'];
            $in[] = ['key' => 'limousine', 'amount' => $limousine['amount']];
        }

        if ($sections['rental']) {
            $rental = $this->rentalIn($first, $last);
            $rentalIn = [
                'receipts' => $rental['receipts'],
                'typed' => $rental['typed'],
                'early' => $period < self::ORDER_MONEY_COMPLETE_FROM,
            ];
            $in[] = ['key' => 'rental', 'amount' => $rental['amount']];
        }

        if ($sections['limousine']) {
            $out[] = ['key' => 'drivers', 'amount' => $this->driversPaid($first, $last)];
        }

        $out[] = ['key' => 'other_companies', 'amount' => $this->paidToOtherCompanies($first, $last)];

        if ($sections['limousine']) {
            $bills = $this->bills($first, $last);
            $billTypes = $bills['types'];
            $out[] = ['key' => 'bills', 'amount' => $bills['amount']];
        }

        // The fleet is shared: a limousine-only business keeps its garage jobs
        // in the same book. Shown there once the book holds a counted job, so
        // a cost somebody typed is never left off the page.
        $maintenance = $this->maintenance($first, $last);
        if ($sections['rental'] || $maintenance !== null) {
            $out[] = ['key' => 'maintenance', 'amount' => $maintenance];
        }

        // Car installments (2026-12-24): what the Car installments page holds
        // as paid, by the day each was paid. While no car is on installments
        // there but owned cars still wait for their answer, the line has no
        // figure: installments may be leaving the bank unseen. With every car
        // answered "cash" there is no such cost, and no line.
        $cars = $this->carInstallments();
        $carsNotAnswered = 0;
        if ($cars !== null) {
            if ($cars->inUse()) {
                $out[] = ['key' => 'car_installments', 'amount' => $cars->paidBetween($first, $last)];
            } elseif (($carsNotAnswered = $cars->unanswered()) > 0) {
                $out[] = ['key' => 'car_installments', 'amount' => null];
            }
        }

        $out[] = ['key' => 'salaries', 'amount' => $this->salaries($period)];
        $out[] = ['key' => 'monthly_bills', 'amount' => $this->monthlyBills($period)];

        // The first month each of these books has a record in. An earlier
        // month was not written down here, so its line is "not counted yet"
        // and never a 0: the money moved, only not through this book.
        $since = [
            'drivers' => $sections['limousine'] ? $this->firstDriverPaymentMonth() : null,
            'salaries' => $this->firstPeriod('payslips'),
            'monthly_bills' => $this->firstPeriod('expense_payments'),
            'car_installments' => $cars !== null && $cars->inUse() ? $cars->firstMonth() : null,
        ];
        foreach ($out as $index => $line) {
            $from = $since[$line['key']] ?? null;
            if ($from !== null && $period < $from) {
                $out[$index]['amount'] = null;
            }
        }

        $totalIn = $this->total($in);
        $totalOut = $this->total($out);

        return [
            'period' => $period,
            'sections' => $sections,
            'in' => $in,
            'out' => $out,
            // Each over the lines that have a figure; null when none has.
            'total_in' => $totalIn,
            'total_out' => $totalOut,
            // With no figure on either side there is nothing to take from
            // anything, so it is not a 0 either.
            'left' => $totalIn === null && $totalOut === null ? null : round(($totalIn ?? 0.0) - ($totalOut ?? 0.0), 3),
            'missing_in' => $this->missing($in),
            'missing_out' => $this->missing($out),
            'unconfirmed' => $unconfirmed,
            'rental_in' => $rentalIn,
            'other_companies' => $this->otherCompanyWork($sections, $first, $last),
            // True while no payment record is plugged in at all, so the page
            // can say "being built" then and "never used" afterwards.
            'other_companies_pending' => $this->otherCompanies instanceof NoOtherCompanyPayments,
            'bill_types' => $billTypes,
            'warnings' => $this->warnings($period, $billTypes, array_column([...$in, ...$out], 'amount', 'key')),
            'refunds' => $sections['limousine'] ? $this->refundsDecided($first, $last) : null,
            'paid_no_receipt' => $sections['limousine'] ? $this->paidWithNoReceipt($first, $last) : null,
            'undated' => $this->undated($sections),
            // Rent A Car has a book for garage jobs only: fuel and washing of
            // its cars have nowhere to be typed unless Limousine is also run.
            'car_bills_have_no_page' => $sections['rental'] && ! $sections['limousine'],
            // Owned cars nobody has answered on the Car installments page, when
            // that is why the line has no figure.
            'cars_not_answered' => $carsNotAnswered,
            'since' => $since,
            // Set up, but nothing in it was ever marked paid: the page says
            // exactly that, instead of "nobody is set up".
            'set_up' => [
                'salaries' => $this->has('employees') && DB::table('employees')->exists(),
                'monthly_bills' => $this->has('expenses') && DB::table('expenses')->exists(),
            ],
        ];
    }

    /**
     * What is owed as of TODAY (not of a chosen month): money already spoken
     * for, which must not be spent. Each figure comes from the class its own
     * page uses, so two pages never show two totals.
     *
     * @return array{
     *   as_of: string,
     *   period: string,
     *   with_vat: bool,
     *   rows: list<OwedRow>,
     *   total: float|null,
     *   deposits: array{count: int, due_count: int, due: float},
     *   vat_periods: array<string, array{from: string, to: string, due_on: string}>
     * }
     */
    public function owedToday(bool $withVat = true): array
    {
        $now = Carbon::now();

        $rows = [];
        if ($this->sections()['limousine']) {
            $rows[] = ['key' => 'drivers'] + $this->owedToDrivers($now);
            $rows[] = ['key' => 'agents'] + $this->owedToAgents($now);
        }

        $aside = $this->asideToday($withVat, $now);
        $rows = [...$rows, ...$aside['rows']];

        $rows[] = ['key' => 'other_companies'] + $this->owedToOtherCompanies();

        return [
            'as_of' => $now->toDateString(),
            'period' => $aside['period'],
            'with_vat' => $withVat,
            'rows' => $rows,
            'total' => $this->total($rows),
            'deposits' => $aside['deposits'],
            // The dates of each VAT row above, by the row's key.
            'vat_periods' => $aside['vat_periods'],
        ];
    }

    /**
     * The part of {@see owedToday()} that is money to keep aside for what is
     * coming: customers' deposits, VAT, and this month's bills and salaries.
     * The names waiting for money are left out: the Money to pay page totals
     * those, trip by trip. Read by the owner's "Your money" page, from the
     * same sources as the block on this page, so the two cannot disagree.
     *
     * @return array{
     *   period: string,
     *   rows: list<OwedRow>,
     *   deposits: array{count: int, due_count: int, due: float},
     *   vat_periods: array<string, array{from: string, to: string, due_on: string}>
     * }
     */
    public function asideToday(bool $withVat = true, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $period = $now->format('Y-m');

        $rows = [];
        $deposits = ['count' => 0, 'due_count' => 0, 'due' => 0.0];
        if ($this->sections()['rental']) {
            $held = $this->depositsToGiveBack($now);
            $deposits = $held['detail'];
            $rows[] = ['key' => 'deposits', 'amount' => $held['amount'], 'state' => $held['state']];
        }

        $vat = $this->vatOwed($withVat, $now);
        $rows = [...$rows, ...$vat['rows']];
        $rows[] = ['key' => 'monthly_bills'] + $this->monthlyBillsNotPaid($period);
        $rows[] = ['key' => 'salaries'] + $this->salariesNotPaid($period);

        // Car installments not paid yet that fall due up to the end of this
        // month, the late ones included: the same figure as "To pay this
        // month" on the Car installments page.
        $cars = $this->carInstallments();
        if ($cars !== null && $cars->inUse()) {
            $rows[] = [
                'key' => 'car_installments',
                'amount' => round($cars->dueFils($now->copy()->endOfMonth()) / 1000, 3),
                'state' => self::COUNTED,
            ];
        }

        return ['period' => $period, 'rows' => $rows, 'deposits' => $deposits, 'vat_periods' => $vat['periods']];
    }

    /**
     * The bills and the garage jobs dated between two days (both included),
     * by the same rules a month is read with. For a page that looks at a
     * week: the owner's "The business kept last week".
     *
     * @return array{bills: array{amount: float|null, types: list<array{key: string, amount: float}>}, maintenance: float|null}
     */
    public function costsBetween(string $first, string $last): array
    {
        return [
            'bills' => $this->sections()['limousine'] ? $this->bills($first, $last) : ['amount' => null, 'types' => []],
            'maintenance' => $this->maintenance($first, $last),
        ];
    }

    /**
     * What one month costs in salaries and in monthly bills, paid or not: the
     * sources behind "this month's ... not paid" in {@see asideToday()},
     * before anything is marked paid. The part of the monthly bills filed as
     * "Salaries" is given apart, so salaries can stand on one line.
     *
     * @return array{
     *   salaries: array{amount: float|null, state: string},
     *   bills: array{amount: float|null, salaries: float, state: string}
     * }
     */
    public function usualMonth(string $period): array
    {
        $bills = ['amount' => null, 'salaries' => 0.0, 'state' => self::UNUSED];
        if ($this->monthlyBillsInUse()) {
            $active = static fn (): Builder => DB::table('expenses')->where('active', true);
            $bills = [
                'amount' => round((float) $active()->sum('amount'), 3),
                'salaries' => round((float) $active()->where('category', 'salaries')->sum('amount'), 3),
                'state' => self::COUNTED,
            ];
        }

        return ['salaries' => $this->salariesFor($period, false), 'bills' => $bills];
    }

    /**
     * Paid to other companies for their cars in the month. The figure comes
     * from whoever holds that payment record ({@see OtherCompanyPayments}, the
     * one place to plug it in); with nobody there it is null and the page
     * prints "not counted yet" beside what the trips say.
     */
    private function paidToOtherCompanies(string $first, string $last): ?float
    {
        try {
            $paid = $this->otherCompanies->paidBetween($first, $last);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return $paid === null ? null : round($paid, 3);
    }

    /**
     * @return array{amount: float|null, state: string}
     */
    private function owedToOtherCompanies(): array
    {
        try {
            $owed = $this->otherCompanies->owedToday();
        } catch (Throwable $e) {
            report($e);

            return ['amount' => null, 'state' => self::FAILED];
        }

        if ($owed === null) {
            // No record plugged in yet, or one that has never been used.
            return ['amount' => null, 'state' => $this->otherCompanies instanceof NoOtherCompanyPayments ? self::PENDING : self::UNUSED];
        }

        return ['amount' => round($owed, 3), 'state' => self::COUNTED];
    }

    /**
     * Limousine receipts by their date. No receipt is ever "cancelled" (a wrong
     * one is deleted), so every row counts. `unconfirmed` is the part Accounts
     * has not yet confirmed; null where this database does not record that.
     *
     * @return array{amount: float|null, unconfirmed: float|null}
     */
    private function limousineIn(string $first, string $last): array
    {
        if (! $this->has('limo_receipts') || ! DB::table('limo_receipts')->exists()) {
            return ['amount' => null, 'unconfirmed' => null];
        }

        $month = fn (): Builder => $this->within(DB::table('limo_receipts'), 'date', $first, $last);

        return [
            'amount' => round((float) $month()->sum('amount'), 3),
            'unconfirmed' => $this->hasColumns('limo_receipts', ['confirmed_at'])
                ? round((float) $month()->whereNull('confirmed_at')->sum('amount'), 3)
                : null,
        ];
    }

    /**
     * Rent A Car money: the NEW money each receipt brought, plus money typed
     * on an order (a payment, or a correction, which is negative). A coupon and
     * the line a receipt leaves on its order are not money a second time. Only
     * orders that still exist, as the Daily Summary counts them.
     *
     * @return array{amount: float|null, receipts: float, typed: float}
     */
    private function rentalIn(string $first, string $last): array
    {
        $hasReceipts = $this->has('rental_receipts');
        $hasTyped = $this->has('rental_order_payments');
        $typed = static fn (): Builder => DB::table('rental_order_payments')
            ->whereIn('kind', RentalOrderPayment::MONEY_KINDS)
            ->whereIn('order_id', DB::table('rental_orders')->select('id'));

        $used = ($hasReceipts && DB::table('rental_receipts')->exists()) || ($hasTyped && $typed()->exists());
        if (! $used) {
            return ['amount' => null, 'receipts' => 0.0, 'typed' => 0.0];
        }

        $receiptsTotal = $hasReceipts
            ? round((float) $this->within(DB::table('rental_receipts'), 'date', $first, $last)->sum(RentalReceipt::countedSql()), 3)
            : 0.0;
        $typedTotal = $hasTyped
            ? round((float) $this->within($typed(), 'date', $first, $last)->sum('amount'), 3)
            : 0.0;

        return ['amount' => round($receiptsTotal + $typedTotal, 3), 'receipts' => $receiptsTotal, 'typed' => $typedTotal];
    }

    /** Drivers paid per trip: payments not cancelled, by the day they were paid. */
    private function driversPaid(string $first, string $last): ?float
    {
        if (! $this->has('limo_driver_payments')) {
            return null;
        }

        $live = static fn (): Builder => DB::table('limo_driver_payments')->whereNull('cancelled_at');
        if (! $live()->exists()) {
            return null;
        }

        return round((float) $this->within($live(), 'paid_on', $first, $last)->sum('amount'), 3);
    }

    /**
     * Bills: the expense book by the bill's date, plus petty-cash bills not yet
     * in that book, plus petty cash the owner decided not to collect.
     *
     * Never added: petty top-ups, cash given to a driver, cash handed back.
     * Those are cash changing hands.
     *
     * @return array{amount: float|null, types: list<array{key: string, amount: float}>}
     */
    private function bills(string $first, string $last): array
    {
        $hasExpenses = $this->has('limo_expenses');
        $petty = $this->openPettyBills();
        $writtenOff = $this->has('limo_petty_moves')
            ? static fn (): Builder => DB::table('limo_petty_moves')->where('kind', LimoPettyMove::KIND_WRITTEN_OFF)->whereNull('voided_at')
            : null;

        $used = ($hasExpenses && DB::table('limo_expenses')->exists())
            || ($petty !== null && $petty()->exists())
            || ($writtenOff !== null && $writtenOff()->exists());
        if (! $used) {
            return ['amount' => null, 'types' => []];
        }

        $known = array_column(LimoExpense::categoryOptions(), 'value');
        /** @var array<string, float> $totals */
        $totals = [];
        $add = static function (string $category, float $amount) use (&$totals, $known): void {
            $key = in_array($category, $known, true) ? $category : 'other';
            $totals[$key] = ($totals[$key] ?? 0.0) + $amount;
        };

        if ($hasExpenses) {
            $rows = $this->within(DB::table('limo_expenses'), 'date', $first, $last)
                ->selectRaw('category, SUM(amount) as total')->groupBy('category')->get();
            foreach ($rows as $row) {
                $add((string) $row->category, (float) $row->total);
            }
        }

        if ($petty !== null) {
            // A petty bill carries the NAME of its category; the closing files
            // it under that name's slot in the expense book. The same slot is
            // used here, so a bill sits under one type before and after.
            $slots = $this->has('limo_petty_categories')
                ? DB::table('limo_petty_categories')->pluck('expense_category', 'name')->all()
                : [];
            $rows = $this->within($petty(), 'pl.date', $first, $last)
                ->selectRaw('pl.category as category, SUM(pl.amount) as total')->groupBy('pl.category')->get();
            foreach ($rows as $row) {
                $add((string) ($slots[(string) $row->category] ?? ''), (float) $row->total);
            }
        }

        $lost = $writtenOff !== null ? (float) $this->within($writtenOff(), 'date', $first, $last)->sum('amount') : 0.0;

        $types = [];
        foreach ($known as $key) {
            if (abs($totals[$key] ?? 0.0) >= 0.0005) {
                $types[] = ['key' => $key, 'amount' => round($totals[$key], 3)];
            }
        }
        if (abs($lost) >= 0.0005) {
            $types[] = ['key' => 'written_off', 'amount' => round($lost, 3)];
        }

        return ['amount' => round(array_sum($totals) + $lost, 3), 'types' => $types];
    }

    /**
     * Petty-cash bills that are NOT yet in the expense book, as a query maker
     * (null when the petty cash tables are not here).
     *
     * A bill counts here only while BOTH hold:
     *  - no live expense stands behind it (a scanned bill, or one the closing
     *    already wrote, is counted in the expense book), and
     *  - its petty cash is still open. Closing a petty cash writes every one of
     *    its bills into the expense book. Before 23 Nov 2026 it did so without
     *    noting the expense on the bill, so those bills look unlinked while
     *    their money is already in the book: counting them would count
     *    September to November twice. A petty cash imported as already closed
     *    carries one made-up bill for its old receipts total, dated the day of
     *    the import, which belongs to no month.
     *
     * The closing writes the expense with the bill's own date and amount, so a
     * month reads the same before and after it.
     *
     * @return (Closure(): Builder)|null
     */
    private function openPettyBills(): ?Closure
    {
        if (! $this->has('limo_petty_lines') || ! $this->has('limo_petty_advances')) {
            return null;
        }

        $linked = $this->has('limo_expenses') && $this->hasColumns('limo_petty_lines', ['expense_id']);

        return static function () use ($linked): Builder {
            $query = DB::table('limo_petty_lines as pl')
                ->join('limo_petty_advances as pa', 'pa.id', '=', 'pl.advance_id')
                ->where('pa.status', '!=', LimoPettyAdvance::STATUS_CLEARED);

            if ($linked) {
                $query->leftJoin('limo_expenses as e', 'e.id', '=', 'pl.expense_id')->whereNull('e.id');
            }

            return $query;
        };
    }

    /**
     * What this month's work says about other companies' cars: not a payment,
     * only what was typed on the trips and orders. Limousine: booking trips,
     * not cancelled, run in another company's car, by the trip's date. Rent A
     * Car: orders not cancelled, by their start date, with a cost typed for a
     * car rented in.
     *
     * @param  array{limousine: bool, rental: bool, shop: bool}  $sections
     * @return array{trips: int, cost: float, no_amount: int, orders: int, order_cost: float, orders_no_amount: int}
     */
    private function otherCompanyWork(array $sections, string $first, string $last): array
    {
        $work = ['trips' => 0, 'cost' => 0.0, 'no_amount' => 0, 'orders' => 0, 'order_cost' => 0.0, 'orders_no_amount' => 0];

        if ($sections['limousine'] && $this->hasColumns('limo_legs', ['legable_type', 'status', 'car_id', 'outside_company', 'start_at'])) {
            $trips = fn (): Builder => $this->within(
                $this->bookingLegs()
                    ->where('status', '!=', LimoLeg::STATUS_CANCELLED)
                    ->whereNull('car_id')
                    ->whereRaw("TRIM(COALESCE(outside_company, '')) <> ''"),
                'start_at',
                $first,
                $last,
            );

            $work['trips'] = (int) $trips()->count();
            $work['no_amount'] = $work['trips'];
            if ($this->hasColumns('limo_legs', ['outside_cost'])) {
                $priced = fn (): Builder => $trips()->where('outside_cost', '>', 0);
                $work['cost'] = round((float) $priced()->sum('outside_cost'), 3);
                $work['no_amount'] = $work['trips'] - (int) $priced()->count();
            }
        }

        if ($sections['rental'] && $this->hasColumns('rental_orders', ['state', 'start_date', 'outside_cost'])) {
            $orders = fn (): Builder => $this->within(
                DB::table('rental_orders')->where('state', '!=', RentalOrder::STATE_CANCELLED),
                'start_date',
                $first,
                $last,
            );

            $work['orders'] = (int) $orders()->where('outside_cost', '>', 0)->count();
            $work['order_cost'] = round((float) $orders()->where('outside_cost', '>', 0)->sum('outside_cost'), 3);

            if ($this->hasColumns('rental_orders', ['vehicle_id']) && $this->hasColumns('rental_vehicles', ['is_outside'])) {
                $work['orders_no_amount'] = (int) $orders()
                    ->whereIn('vehicle_id', DB::table('rental_vehicles')->where('is_outside', true)->select('id'))
                    ->where(static function (Builder $query): void {
                        $query->whereNull('outside_cost')->orWhere('outside_cost', '<=', 0);
                    })
                    ->count();
            }
        }

        return $work;
    }

    /**
     * Garage jobs by their date, once the work is in progress or done. A job
     * still waiting, declined or cancelled has cost nothing yet. Approximate:
     * the book has no "paid" mark.
     */
    private function maintenance(string $first, string $last): ?float
    {
        if (! $this->has('rental_maintenance')) {
            return null;
        }

        $counted = static fn (): Builder => DB::table('rental_maintenance')
            ->whereIn('status', [RentalMaintenance::STATUS_IN_PROGRESS, RentalMaintenance::STATUS_DONE]);
        if (! $counted()->exists()) {
            return null;
        }

        return round((float) $this->within($counted(), 'date', $first, $last)->sum('cost'), 3);
    }

    /**
     * Salary slips of the month (a slip exists only once the salary is marked
     * paid). With no slip ever, nobody marks salaries paid here, staff set up
     * or not: salaries paid by hand would read as 0, so there is no figure.
     */
    private function salaries(string $period): ?float
    {
        if (! $this->has('payslips') || ! DB::table('payslips')->exists()) {
            return null;
        }

        return round((float) DB::table('payslips')->where('period', $period)->sum('net'), 3);
    }

    /**
     * Monthly bills marked paid for the month, as the table under the block
     * reads them. No figure until one bill has ever been marked paid.
     */
    private function monthlyBills(string $period): ?float
    {
        if (! $this->has('expense_payments') || ! DB::table('expense_payments')->exists()) {
            return null;
        }

        return round((float) DB::table('expense_payments')->where('period', $period)->sum('amount'), 3);
    }

    /** The first month ('Y-m') a salary or a monthly bill was marked paid in; null when none ever was. */
    private function firstPeriod(string $table): ?string
    {
        if (! $this->has($table)) {
            return null;
        }

        $first = DB::table($table)->min('period');

        return is_string($first) && strlen($first) >= 7 ? substr($first, 0, 7) : null;
    }

    /**
     * The reader of the Car installments page; null in a database its tables
     * have not reached.
     */
    private function carInstallments(): ?CarInstallmentsMoney
    {
        if (! $this->has('rental_car_finances') || ! $this->has('rental_car_finance_payments') || ! $this->has('rental_vehicles')) {
            return null;
        }

        return $this->carMoney ??= new CarInstallmentsMoney();
    }

    /** The month of the first payment to a driver that was not cancelled; null when there is none. */
    private function firstDriverPaymentMonth(): ?string
    {
        if (! $this->has('limo_driver_payments')) {
            return null;
        }

        $first = DB::table('limo_driver_payments')->whereNull('cancelled_at')->min('paid_on');

        return is_string($first) && strlen($first) >= 7 ? substr($first, 0, 7) : null;
    }

    /**
     * Places where the same money may have been typed twice. Shown as plain
     * warnings; nothing is taken off on a guess.
     *
     * @param  list<array{key: string, amount: float}>  $billTypes
     * @param  array<string, float|null>  $lines  every line's amount by its key
     * @return list<array{key: string, bills: float, line: float}>
     */
    private function warnings(string $period, array $billTypes, array $lines): array
    {
        $types = array_column($billTypes, 'amount', 'key');
        $warnings = [];

        // A type inside Bills whose money also has a line of its own.
        foreach (['driver_pay' => 'drivers', 'salaries' => 'salaries', 'rent' => 'monthly_bills'] as $type => $line) {
            $inBills = (float) ($types[$type] ?? 0.0);
            if ($inBills > 0.0005 && ($lines[$line] ?? null) !== null) {
                $warnings[] = ['key' => $type, 'bills' => round($inBills, 3), 'line' => (float) $lines[$line]];
            }
        }

        // A garage bill can sit in the maintenance book and in Bills.
        $garage = (float) ($types['maintenance'] ?? 0.0) + (float) ($types['spare_parts'] ?? 0.0);
        $jobs = (float) ($lines['maintenance'] ?? 0.0);
        if ($garage > 0.0005 && $jobs > 0.0005) {
            $warnings[] = ['key' => 'maintenance', 'bills' => round($garage, 3), 'line' => $jobs];
        }

        // A monthly bill filed as "Salaries" beside salary slips.
        $slips = (float) ($lines['salaries'] ?? 0.0);
        if ($slips > 0.0005 && $this->has('expenses') && $this->has('expense_payments')) {
            $salaryBills = round((float) DB::table('expense_payments as p')
                ->join('expenses as x', 'x.id', '=', 'p.expense_id')
                ->where('p.period', $period)
                ->where('x.category', 'salaries')
                ->sum('p.amount'), 3);
            if ($salaryBills > 0.0005) {
                $warnings[] = ['key' => 'salary_bill', 'bills' => $salaryBills, 'line' => $slips];
            }
        }

        return $warnings;
    }

    /**
     * Refunds DECIDED in the month (a trip cancelled with the money to go
     * back). Whether the money was really handed back is recorded nowhere.
     *
     * @return array{count: int, amount: float}|null
     */
    private function refundsDecided(string $first, string $last): ?array
    {
        if (! $this->hasColumns('limo_legs', ['legable_type', 'refund_outcome', 'refund_amount', 'cancelled_at'])) {
            return null;
        }

        $decided = fn (): Builder => $this->within(
            $this->bookingLegs()->where('refund_outcome', LimoLeg::REFUND_REFUNDED),
            'cancelled_at',
            $first,
            $last,
        );

        return ['count' => (int) $decided()->count(), 'amount' => round((float) $decided()->sum('refund_amount'), 3)];
    }

    /**
     * Limousine bookings of the month marked paid while the money recorded for
     * them is less than their price: "Mark paid" sets the flag and writes no
     * receipt, so that money is in no figure above. Read with the booking's
     * own rule for what it has received. Null when it cannot be read here.
     *
     * @return array{count: int, shortfall: float}|null
     */
    private function paidWithNoReceipt(string $first, string $last): ?array
    {
        if (! $this->hasColumns('limo_bookings', ['payment_status', 'status', 'fare', 'advance', 'pickup_at'])
            || ! $this->has('limo_invoices') || ! $this->has('limo_coupon_redemptions') || ! $this->has('limo_legs')) {
            return null;
        }

        try {
            $received = LimoBooking::receivedSql('limo_bookings');
            $row = $this->within(DB::table('limo_bookings'), 'pickup_at', $first, $last)
                ->where('payment_status', LimoBooking::PAYMENT_PAID)
                ->where('status', '!=', LimoBooking::STATUS_CANCELLED)
                ->where('fare', '>', 0)
                ->whereRaw("{$received} + 0.0005 < limo_bookings.fare")
                ->selectRaw("COUNT(*) as bookings, COALESCE(SUM(limo_bookings.fare - {$received}), 0) as short")
                ->first();
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return ['count' => (int) ($row->bookings ?? 0), 'shortfall' => round((float) ($row->short ?? 0.0), 3)];
    }

    /**
     * Records with no date at all: they fall in no month, so they are in no
     * figure of any month. Counted over all time, so they can be found.
     *
     * @param  array{limousine: bool, rental: bool, shop: bool}  $sections
     * @return array{in_count: int, in_amount: float, out_count: int, out_amount: float}
     */
    private function undated(array $sections): array
    {
        $undated = ['in_count' => 0, 'in_amount' => 0.0, 'out_count' => 0, 'out_amount' => 0.0];

        if ($sections['limousine'] && $this->has('limo_receipts')) {
            $undated['in_count'] += (int) DB::table('limo_receipts')->whereNull('date')->count();
            $undated['in_amount'] += (float) DB::table('limo_receipts')->whereNull('date')->sum('amount');
        }
        if ($sections['rental'] && $this->has('rental_receipts')) {
            $undated['in_count'] += (int) DB::table('rental_receipts')->whereNull('date')->count();
            $undated['in_amount'] += (float) DB::table('rental_receipts')->whereNull('date')->sum(RentalReceipt::countedSql());
        }
        if ($sections['limousine'] && $this->has('limo_expenses')) {
            $undated['out_count'] += (int) DB::table('limo_expenses')->whereNull('date')->count();
            $undated['out_amount'] += (float) DB::table('limo_expenses')->whereNull('date')->sum('amount');
        }
        if ($this->has('rental_maintenance')) {
            $jobs = static fn (): Builder => DB::table('rental_maintenance')
                ->whereIn('status', [RentalMaintenance::STATUS_IN_PROGRESS, RentalMaintenance::STATUS_DONE])
                ->whereNull('date');
            $undated['out_count'] += (int) $jobs()->count();
            $undated['out_amount'] += (float) $jobs()->sum('cost');
        }

        $undated['in_amount'] = round($undated['in_amount'], 3);
        $undated['out_amount'] = round($undated['out_amount'], 3);

        return $undated;
    }

    /**
     * Drivers: every balance above zero, as the Driver payments page totals
     * them. A driver paid ahead does not lower what the others are owed.
     *
     * @return array{amount: float|null, state: string}
     */
    private function owedToDrivers(Carbon $now): array
    {
        if (! $this->hasColumns('limo_legs', ['legable_type', 'driver_id', 'driver_payment']) || ! $this->has('rental_drivers')) {
            return ['amount' => null, 'state' => self::UNUSED];
        }

        $typed = $this->bookingLegs()->whereNotNull('driver_id')->whereNotNull('driver_payment')->exists();
        $paid = $this->has('limo_driver_payments') && DB::table('limo_driver_payments')->whereNull('cancelled_at')->exists();
        if (! $typed && ! $paid) {
            return ['amount' => null, 'state' => self::UNUSED];
        }

        try {
            $owed = 0.0;
            foreach (app(DriverBalances::class)->all($now) as $balance) {
                $owed += max(0.0, $balance['owed']);
            }
        } catch (Throwable $e) {
            report($e);

            return ['amount' => null, 'state' => self::FAILED];
        }

        return ['amount' => round($owed, 3), 'state' => self::COUNTED];
    }

    /**
     * People who brought jobs: the trips the Commissions page would pay now.
     *
     * @return array{amount: float|null, state: string}
     */
    private function owedToAgents(Carbon $now): array
    {
        if (! $this->hasColumns('limo_legs', ['legable_type', 'agent_id', 'agent_commission', 'agent_paid_at'])) {
            return ['amount' => null, 'state' => self::UNUSED];
        }

        if (! $this->bookingLegs()->whereNotNull('agent_id')->where('agent_commission', '>', 0)->exists()) {
            return ['amount' => null, 'state' => self::UNUSED];
        }

        try {
            $owed = (float) TripCommissions::owedQuery($now)->sum('agent_commission');
        } catch (Throwable $e) {
            report($e);

            return ['amount' => null, 'state' => self::FAILED];
        }

        return ['amount' => round($owed, 3), 'state' => self::COUNTED];
    }

    /**
     * Customers' deposits to give back: the orders the "Deposits to refund"
     * page lists (a deposit still held on a car that is out or back), and the
     * part already due back (the car came back more than the hold days ago).
     *
     * @return array{amount: float|null, state: string, detail: array{count: int, due_count: int, due: float}}
     */
    private function depositsToGiveBack(Carbon $now): array
    {
        $detail = ['count' => 0, 'due_count' => 0, 'due' => 0.0];

        if (! $this->hasColumns('rental_orders', ['deposit', 'deposit_status', 'returned_at', 'state'])
            || ! DB::table('rental_orders')->where('deposit', '>', 0)->exists()) {
            return ['amount' => null, 'state' => self::UNUSED, 'detail' => $detail];
        }

        $held = static fn (): Builder => DB::table('rental_orders')
            ->where('deposit', '>', 0)
            ->where('deposit_status', RentalOrder::DEPOSIT_HELD)
            ->where(static function (Builder $query): void {
                $query->whereNotNull('returned_at')->orWhere('state', RentalOrder::STATE_ACTIVE);
            });
        $dueLine = $now->copy()->subDays(RentalOrder::DEPOSIT_HOLD_DAYS)->toDateString();
        $due = static fn (): Builder => $held()->whereNotNull('returned_at')->whereDate('returned_at', '<=', $dueLine);

        $detail = [
            'count' => (int) $held()->count(),
            'due_count' => (int) $due()->count(),
            'due' => round((float) $due()->sum('deposit'), 3),
        ];

        return ['amount' => round((float) $held()->sum('deposit'), 3), 'state' => self::COUNTED, 'detail' => $detail];
    }

    /**
     * VAT owed, from the same class as the VAT return page: the period
     * running now (`vat`), and before it the period that just ended
     * (`vat_before`) for as long as its payment day has not passed. Nothing
     * here records that a return was paid, so until that day the page must
     * not let that money look free. Never below zero: money the government
     * owes back is not money owed.
     *
     * @return array{rows: list<OwedRow>, periods: array<string, array{from: string, to: string, due_on: string}>}
     */
    private function vatOwed(bool $withVat, Carbon $now): array
    {
        if (! $withVat) {
            return ['rows' => [['key' => 'vat', 'amount' => null, 'state' => self::HIDDEN]], 'periods' => []];
        }

        $rows = [];
        $periods = [];

        try {
            $current = VatReturn::current();
            $before = $current->quarter > 1
                ? new VatReturn($current->year, $current->quarter - 1)
                : new VatReturn($current->year - 1, 4);

            $returns = $before->dueDate()->toDateString() >= $now->toDateString()
                ? ['vat_before' => $before, 'vat' => $current]
                : ['vat' => $current];

            foreach ($returns as $key => $return) {
                $rows[] = [
                    'key' => $key,
                    'amount' => round(max(0.0, (float) $return->report()['totals']['vat_due']), 3),
                    'state' => self::COUNTED,
                ];
                $periods[$key] = [
                    'from' => $return->from->toDateString(),
                    'to' => $return->to->toDateString(),
                    'due_on' => $return->dueDate()->toDateString(),
                ];
            }
        } catch (Throwable $e) {
            report($e);

            return ['rows' => [['key' => 'vat', 'amount' => null, 'state' => self::FAILED]], 'periods' => []];
        }

        return ['rows' => $rows, 'periods' => $periods];
    }

    /**
     * This month's monthly bills not marked paid: the usual amount of every
     * bill in use with no payment for the month.
     *
     * @return array{amount: float|null, state: string}
     */
    private function monthlyBillsNotPaid(string $period): array
    {
        if (! $this->monthlyBillsInUse()) {
            return ['amount' => null, 'state' => self::UNUSED];
        }

        $paid = DB::table('expense_payments')->where('period', $period)->whereNotNull('expense_id')->select('expense_id');

        return [
            'amount' => round((float) DB::table('expenses')->where('active', true)->whereNotIn('id', $paid)->sum('amount'), 3),
            'state' => self::COUNTED,
        ];
    }

    /**
     * This month's salaries not paid: for staff in work with no slip for the
     * month, what the Payroll page works out for them.
     *
     * @return array{amount: float|null, state: string}
     */
    private function salariesNotPaid(string $period): array
    {
        return $this->salariesFor($period, true);
    }

    /**
     * What the Payroll page works out for the staff in work, for one month:
     * everyone, or only those with no slip for the month yet.
     *
     * @return array{amount: float|null, state: string}
     */
    private function salariesFor(string $period, bool $onlyNotPaid): array
    {
        if (! $this->has('employees') || ! $this->has('payslips') || ! DB::table('employees')->exists()) {
            return ['amount' => null, 'state' => self::UNUSED];
        }

        try {
            $total = 0.0;
            foreach (Employee::query()->where('active', true)->get() as $employee) {
                if (! $onlyNotPaid || $employee->payslipForPeriod($period) === null) {
                    $total += $this->payroll->compute($employee, $period)['net'];
                }
            }
        } catch (Throwable $e) {
            report($e);

            return ['amount' => null, 'state' => self::FAILED];
        }

        return ['amount' => round($total, 3), 'state' => self::COUNTED];
    }

    /** The monthly bills list has ever been used here: a bill is on it, or one was marked paid. */
    private function monthlyBillsInUse(): bool
    {
        return $this->has('expenses') && $this->has('expense_payments')
            && (DB::table('expenses')->exists() || DB::table('expense_payments')->exists());
    }

    /** Trips of bookings only: quotations keep their trips in the same table. */
    private function bookingLegs(): Builder
    {
        return DB::table('limo_legs')->where('legable_type', (new LimoBooking())->getMorphClass());
    }

    /**
     * Keep the rows of one month. A date is stored as "Y-m-d 00:00:00" in
     * SQLite, so a plain string compare would drop the month's last day.
     */
    private function within(Builder $query, string $column, string $first, string $last): Builder
    {
        return $query->whereDate($column, '>=', $first)->whereDate($column, '<=', $last);
    }

    /**
     * The lines that have a figure, added up. Null when none has one: nothing
     * written down is not a total of 0.
     *
     * @param  list<array{key: string, amount: float|null, state?: string}>  $lines
     */
    private function total(array $lines): ?float
    {
        $figures = [];
        foreach ($lines as $line) {
            if ($line['amount'] !== null) {
                $figures[] = $line['amount'];
            }
        }

        return $figures === [] ? null : round(array_sum($figures), 3);
    }

    /**
     * The lines with no figure.
     *
     * @param  list<Line>  $lines
     * @return list<string>
     */
    private function missing(array $lines): array
    {
        return array_values(array_map(
            static fn (array $line): string => $line['key'],
            array_filter($lines, static fn (array $line): bool => $line['amount'] === null),
        ));
    }

    private function has(string $table): bool
    {
        return $this->tables[$table] ??= Schema::hasTable($table);
    }

    /**
     * @param  list<string>  $columns
     */
    private function hasColumns(string $table, array $columns): bool
    {
        if (! $this->has($table)) {
            return false;
        }

        foreach ($columns as $column) {
            if (! ($this->columns[$table . '.' . $column] ??= Schema::hasColumn($table, $column))) {
                return false;
            }
        }

        return true;
    }
}
