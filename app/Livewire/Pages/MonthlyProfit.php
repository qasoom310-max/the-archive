<?php

declare(strict_types=1);

namespace App\Livewire\Pages;

use App\Erp\Reports\MonthlyFinancials;
use App\Erp\Reports\MonthlyMoneyMoved;
use App\Events\ExpensePaid;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Attributes\Locked;

/**
 * Monthly Profit & Expenses — the owner's real P&L: Sales − COGS = Gross
 * Profit, minus operating expenses (the recurring bills tracked here) = Net
 * Profit. Recurring bills (Rent, EWA, SIO, LMRA…) are defined once and marked
 * paid each month with their actual amount. Admin-only.
 *
 * A limousine / rent a car business has no shop sales, so for it the page
 * shows the money that really came in and went out instead
 * ({@see MonthlyMoneyMoved}); a database that runs both shows both.
 */
#[Layout('components.layouts.app')]
#[Title('Profit & Expenses')]
final class MonthlyProfit extends Component
{
    /** Selected month as 'YYYY-MM'. */
    #[Url(except: '')]
    public string $month = '';

    /** Add-recurring-bill form. */
    public bool $addingBill = false;

    /** @var array<string, string> */
    public array $newBill = ['name' => '', 'category' => 'other', 'amount' => '', 'due_day' => ''];

    /** Mark-paid inline editor: which bill + the actual amount/date. */
    #[Locked]
    public ?int $payingExpenseId = null;

    public string $payAmount = '';

    public string $payDate = '';

    /**
     * "Still owed today, do not spend". It does not change with the month and
     * reading it means the VAT return and every driver's balance, so it is
     * worked out once per visit, and again after a bill here is added,
     * removed, marked or unmarked.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $owedToday = null;

    /**
     * Payroll and company expenses are admin-only. Re-checked on EVERY action:
     * mount() runs once and Livewire then dispatches straight to methods, so a
     * mount-only gate leaves a page that is already open fully usable by someone
     * who has since been demoted.
     */
    private function guardAdmin(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User && $user->seesReportPage('profit'), 403);

        return $user;
    }

    public function mount(): void
    {
        $this->guardAdmin();

        if ($this->month === '') {
            $this->month = Carbon::now()->format('Y-m');
        }
    }

    public function openAddBill(): void
    {
        $this->guardAdmin();
        $this->newBill = ['name' => '', 'category' => 'other', 'amount' => '', 'due_day' => ''];
        $this->resetValidation();
        $this->addingBill = true;
    }

    public function addBill(): void
    {
        $this->guardAdmin();
        $this->validate([
            'newBill.name' => ['required', 'string', 'max:255'],
            'newBill.category' => ['required', 'string', 'max:50'],
            'newBill.amount' => ['nullable', 'numeric', 'min:0'],
            'newBill.due_day' => ['nullable', 'integer', 'min:1', 'max:31'],
        ]);

        Expense::query()->create([
            'name' => trim($this->newBill['name']),
            'category' => $this->newBill['category'],
            'amount' => $this->newBill['amount'] === '' ? 0 : round((float) $this->newBill['amount'], 3),
            'due_day' => $this->newBill['due_day'] === '' ? null : (int) $this->newBill['due_day'],
        ]);

        $this->addingBill = false;
        $this->owedToday = null;
    }

    public function removeBill(int $expenseId): void
    {
        $this->guardAdmin();
        Expense::query()->whereKey($expenseId)->delete();
        $this->owedToday = null;
    }

    public function openPay(int $expenseId): void
    {
        $this->guardAdmin();
        $expense = Expense::query()->find($expenseId);
        if ($expense === null) {
            return;
        }

        // Prefill with this month's existing payment if any, else the template.
        $existing = $expense->paymentForPeriod($this->month);

        $this->payingExpenseId = $expenseId;
        $this->payAmount = (string) ($existing !== null ? $existing->amount : $expense->amount);
        $this->payDate = ($existing !== null ? $existing->paid_on->toDateString() : Carbon::now()->toDateString());
        $this->resetValidation();
    }

    public function closePay(): void
    {
        $this->payingExpenseId = null;
        $this->payAmount = '';
        $this->payDate = '';
    }

    public function savePay(): void
    {
        $this->guardAdmin();
        if ($this->payingExpenseId === null) {
            return;
        }

        $this->validate([
            'payAmount' => ['required', 'numeric', 'min:0'],
            'payDate' => ['required', 'date'],
        ]);

        $expense = Expense::query()->find($this->payingExpenseId);
        if ($expense === null) {
            $this->closePay();

            return;
        }

        $amount = round((float) $this->payAmount, 3);

        ExpensePayment::query()->updateOrCreate(
            ['expense_id' => $expense->id, 'period' => $this->month],
            [
                'name' => $expense->name,
                'amount' => $amount,
                'paid_on' => $this->payDate,
            ],
        );

        // Book it (Dr Operating Expenses / Cr Bank) if Accounting is installed.
        event(new ExpensePaid(
            expenseId: (int) $expense->id,
            name: (string) $expense->name,
            period: $this->month,
            amount: $amount,
            paidOn: (string) $this->payDate,
        ));

        $this->owedToday = null;
        $this->closePay();
    }

    public function unmarkPaid(int $expenseId): void
    {
        $this->guardAdmin();
        ExpensePayment::query()
            ->where('expense_id', $expenseId)
            ->where('period', $this->month)
            ->delete();
        $this->owedToday = null;
    }

    public function render(): View
    {
        // Every round trip draws the figures again (changing the month is one),
        // so the page is refused here too once the person has lost it.
        $user = $this->guardAdmin();

        $month = $this->month !== '' ? $this->month : Carbon::now()->format('Y-m');

        $bills = Expense::query()
            ->where('active', true)
            ->orderBy('sequence')
            ->orderBy('name')
            ->with(['payments' => fn ($q) => $q->where('period', $month)])
            ->get();

        // A business that runs cars gets the money that really moved. The
        // shop's cards stay wherever the shop is on, and also where neither
        // applies, so such a database sees the page as it always was.
        $report = app(MonthlyMoneyMoved::class);
        $cars = $report->applies();
        $moved = $cars ? $report->forMonth($month) : null;

        if ($cars) {
            // Company VAT is not every admin's to see: the figure is shown to
            // the people the VAT return page lets in.
            $withVat = $user->seesReportPage('vat_return');
            $fresh = $this->owedToday !== null
                && ($this->owedToday['with_vat'] ?? null) === $withVat
                && ($this->owedToday['as_of'] ?? null) === Carbon::now()->toDateString();
            if (! $fresh) {
                $this->owedToday = $report->owedToday($withVat);
            }
        }

        return view('livewire.pages.monthly-profit', [
            'financials' => app(MonthlyFinancials::class)->forMonth($month),
            'bills' => $bills,
            'monthLabel' => Carbon::parse($month . '-01')->isoFormat('MMMM YYYY'),
            'categories' => Expense::CATEGORIES,
            'moved' => $moved,
            'owed' => $cars ? $this->owedToday : null,
            'showShop' => $moved === null || $moved['sections']['shop'],
            // Payroll opens for the people who see the owner's reports only.
            'mayOpenPayroll' => $user->seesOwnerReports(),
        ]);
    }
}
