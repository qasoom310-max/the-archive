<?php

declare(strict_types=1);

namespace Modules\Rental\Livewire;

use App\Erp\Views\ValueFormat;
use App\Livewire\Concerns\ScrollsToFirstError;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Rental\Models\CarFinance;
use Modules\Rental\Models\CarFinancePayment;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Services\CarInstallmentReminders;

/**
 * Car installments: every car the company owns, how it was bought (cash or
 * installments), what is still to pay, and the Paid button that closes one
 * installment with the bank's transaction number.
 *
 * For the owner and the accountant only, like Money to pay: the check runs when
 * the page opens and again on every button, because Livewire runs mount() once.
 *
 * The page stores what was typed and what was pressed. The payments left and
 * the balance are counted on each view ({@see CarFinance::installments()}).
 */
#[Layout('components.layouts.app')]
#[Title('Car installments')]
final class CarInstallments extends Component
{
    use ScrollsToFirstError;

    /** Also list the owned cars that are switched off. */
    public bool $showOff = false;

    // ── The "Cash or installments?" box ──
    #[Locked]
    public ?int $settingVehicleId = null;

    public string $kind = '';

    public string $payee = '';

    public string $monthly = '';

    public string $nextDue = '';

    public string $lastDue = '';

    public string $lastAmount = '';

    /** A payment is recorded, so the first payment followed can no longer move. */
    #[Locked]
    public bool $firstLocked = false;

    // ── The "Paid" box ──
    #[Locked]
    public ?int $payingId = null;

    public string $payAmount = '';

    public string $payDate = '';

    public string $payTxn = '';

    /** The amount the person was already asked about, because it is not the installment's. */
    #[Locked]
    public string $askedAbout = '';

    // ── The statement of one car ──
    #[Locked]
    public ?int $statementId = null;

    public function mount(): void
    {
        $this->guard();
    }

    /** The owner and the accountant, nobody else. */
    private function guard(): User
    {
        $user = Auth::user();
        if (! $user instanceof User || ! $user->canConfirmPayments()) {
            abort(403);
        }
        // A database the tables have not reached yet has no such page.
        abort_unless(Schema::hasTable('rental_car_finances'), 404);

        return $user;
    }

    /**
     * The cars this page follows: every car the company owns, and any car
     * still on installments here. A car ticked "outside" by mistake after its
     * installments were typed must not take the money owed on it out of sight.
     *
     * @return Builder<Vehicle>
     */
    private function cars(): Builder
    {
        $followed = CarFinance::query()->where('kind', CarFinance::KIND_INSTALLMENTS)->pluck('vehicle_id')->all();

        return Vehicle::query()->where(static function (Builder $q) use ($followed): void {
            $q->where('is_outside', false)->orWhereIn('id', $followed);
        });
    }

    /** An amount as it is typed: no thousands mark, no trailing zeros. */
    private static function plain(float $amount): string
    {
        $text = rtrim(rtrim(number_format($amount, 3, '.', ''), '0'), '.');

        return $text === '' ? '0' : $text;
    }

    // ─────────────────────────────────────────────── Cash or installments ──

    public function openSet(int $vehicleId): void
    {
        $this->guard();
        $vehicle = $this->cars()->find($vehicleId);
        if ($vehicle === null) {
            return;
        }

        $this->closeSet();
        $this->closePay();
        $this->settingVehicleId = $vehicle->id;

        $finance = CarFinance::query()->where('vehicle_id', $vehicle->id)->first();
        if ($finance !== null) {
            $this->kind = $finance->kind;
            $this->payee = (string) $finance->payee;
            $this->monthly = $finance->monthly_amount > 0 ? self::plain($finance->monthly_amount) : '';
            $this->nextDue = $finance->first_due_on?->toDateString() ?? '';
            $this->lastDue = $finance->last_due_on?->toDateString() ?? '';
            $this->lastAmount = $finance->last_amount !== null ? self::plain($finance->last_amount) : '';
            $this->firstLocked = $finance->payments()->whereNull('cancelled_at')->exists();
        }
    }

    public function closeSet(): void
    {
        $this->settingVehicleId = null;
        $this->firstLocked = false;
        $this->reset('kind', 'payee', 'monthly', 'nextDue', 'lastDue', 'lastAmount');
        $this->resetErrorBag();
    }

    public function saveSet(): void
    {
        $user = $this->guard();
        $vehicle = $this->settingVehicleId !== null ? $this->cars()->find($this->settingVehicleId) : null;
        if ($vehicle === null) {
            $this->closeSet();

            return;
        }

        $this->validateFocusing(
            ['kind' => 'required|in:' . CarFinance::KIND_CASH . ',' . CarFinance::KIND_INSTALLMENTS],
            ['kind.required' => __('Choose Cash or Installments.'), 'kind.in' => __('Choose Cash or Installments.')],
        );

        if ($this->kind === CarFinance::KIND_INSTALLMENTS) {
            $this->validateFocusing([
                'payee' => 'required|string|max:150',
                'monthly' => 'required|numeric|gt:0|max:999999',
                'nextDue' => 'required|date',
                'lastDue' => 'required|date',
                'lastAmount' => 'nullable|numeric|gt:0|max:9999999',
            ], [
                'payee.required' => __('Type who we pay: the bank or the company.'),
                'monthly.required' => __('Type the monthly payment.'),
                'monthly.gt' => __('The monthly payment must be more than zero.'),
                'nextDue.required' => __('Type the date of the next payment.'),
                'lastDue.required' => __('Type the date of the last payment.'),
                'lastAmount.gt' => __('The last payment must be more than zero, or leave it empty.'),
            ]);
        }

        DB::transaction(function () use ($vehicle, $user): void {
            $finance = CarFinance::query()->where('vehicle_id', $vehicle->id)->lockForUpdate()->first();
            $lastPaid = $finance?->payments()->whereNull('cancelled_at')->max('due_on');
            $hasPayments = $lastPaid !== null;

            if ($this->kind === CarFinance::KIND_CASH) {
                if ($hasPayments) {
                    throw ValidationException::withMessages([
                        'kind' => __('This car has installments marked paid, so it cannot be changed to Cash.'),
                    ]);
                }
                $values = [
                    'kind' => CarFinance::KIND_CASH, 'payee' => null, 'monthly_amount' => 0,
                    'last_amount' => null, 'first_due_on' => null, 'last_due_on' => null,
                ];
            } else {
                // Once a payment is recorded the first payment followed stays put:
                // moving it would shift every month already paid.
                $first = $hasPayments && $finance->first_due_on !== null
                    ? $finance->first_due_on->copy()
                    : Carbon::parse($this->nextDue)->startOfDay();
                $last = Carbon::parse($this->lastDue)->startOfDay();

                if ($last->lt($first)) {
                    throw ValidationException::withMessages(['lastDue' => __('The last payment cannot be before the next payment.')]);
                }
                if ($last->format('Y-m') === $first->format('Y-m') && ! $last->equalTo($first)) {
                    throw ValidationException::withMessages(['lastDue' => __('When one payment is left, type the same date in both boxes.')]);
                }
                if ($hasPayments && $last->format('Y-m') < Carbon::parse((string) $lastPaid)->format('Y-m')) {
                    throw ValidationException::withMessages(['lastDue' => __('A later month is already marked paid. The last payment cannot be before it.')]);
                }
                if ($first->diffInMonths($last) >= CarFinance::MAX_INSTALLMENTS) {
                    throw ValidationException::withMessages(['lastDue' => __('That is more than 20 years of payments. Check the two dates.')]);
                }

                $monthly = round((float) $this->monthly, 3);
                $lastAmount = trim($this->lastAmount) === '' ? null : round((float) $this->lastAmount, 3);
                $values = [
                    'kind' => CarFinance::KIND_INSTALLMENTS,
                    'payee' => trim($this->payee),
                    'monthly_amount' => $monthly,
                    'last_amount' => $lastAmount !== null && abs($lastAmount - $monthly) >= 0.0005 ? $lastAmount : null,
                    'first_due_on' => $first->toDateString(),
                    'last_due_on' => $last->toDateString(),
                ];
            }

            if ($finance === null) {
                CarFinance::query()->create($values + ['vehicle_id' => $vehicle->id, 'created_by_user_id' => $user->id]);
            } else {
                $finance->update($values + ['updated_by_user_id' => $user->id]);
            }
        });

        session()->flash('car_installments_status', __('Saved for :car.', ['car' => $vehicle->displayName()]));
        $this->closeSet();
    }

    // ───────────────────────────────────────────────────────────── Paid ──

    public function openPay(int $financeId): void
    {
        $this->guard();
        $finance = CarFinance::query()->with('payments')->find($financeId);
        $next = $finance?->nextDue();
        if ($finance === null || $next === null) {
            return;
        }

        $this->closeSet();
        $this->closePay();
        $this->payingId = $finance->id;
        $this->payAmount = self::plain($next['amount']);
        $this->payDate = Carbon::now()->toDateString();
    }

    public function closePay(): void
    {
        $this->payingId = null;
        $this->askedAbout = '';
        $this->reset('payAmount', 'payDate', 'payTxn');
        $this->resetErrorBag();
    }

    public function savePay(): void
    {
        $user = $this->guard();
        if ($this->payingId === null) {
            return;
        }

        $this->payTxn = trim($this->payTxn);
        $this->validateFocusing([
            'payAmount' => 'required|numeric|gt:0|max:9999999',
            'payDate' => 'required|date|before_or_equal:' . Carbon::now()->toDateString(),
            'payTxn' => 'required|string|max:100',
        ], [
            'payAmount.required' => __('Type the amount that was paid.'),
            'payAmount.gt' => __('The amount must be more than zero.'),
            'payDate.required' => __('Type the day it was paid.'),
            'payDate.before_or_equal' => __('The day it was paid cannot be after today.'),
            'payTxn.required' => __('Type the transaction number from the bank.'),
        ]);

        // A typing slip here lands in Profit & Expenses and only the owner can
        // take a payment back, so an amount that is not the installment's is
        // asked about once before it is saved.
        $expected = CarFinance::query()->with('payments')->find($this->payingId)?->nextDue();
        if ($expected !== null && abs((float) $this->payAmount - $expected['amount']) >= 0.0005 && $this->askedAbout !== $this->payAmount) {
            $this->askedAbout = $this->payAmount;
            throw ValidationException::withMessages([
                'payAmount' => __('This installment is :amount. If :typed is what was really paid, press Paid again.', [
                    'amount' => ValueFormat::money($expected['amount']),
                    'typed' => ValueFormat::money((float) $this->payAmount),
                ]),
            ]);
        }

        $car = DB::transaction(function () use ($user): string {
            // Locked, and counted again inside the lock: two people pressing
            // Paid together close two different installments only if both
            // really mean to, never the same one twice.
            $finance = CarFinance::query()->lockForUpdate()->find($this->payingId);
            $finance?->load('payments', 'vehicle');
            $next = $finance?->nextDue();
            if ($finance === null || $next === null) {
                throw ValidationException::withMessages(['payTxn' => __('Nothing is left to pay on this car.')]);
            }

            $used = $finance->payments
                ->first(fn (CarFinancePayment $p): bool => $p->cancelled_at === null && mb_strtolower($p->transaction_no) === mb_strtolower($this->payTxn));
            if ($used !== null) {
                throw ValidationException::withMessages([
                    'payTxn' => __('This transaction number is already on this car, for :month. One transfer pays one installment.', [
                        'month' => $used->due_on->isoFormat('MMM YYYY'),
                    ]),
                ]);
            }

            CarFinancePayment::query()->create([
                'car_finance_id' => $finance->id,
                'due_on' => $next['due_on']->toDateString(),
                'amount' => round((float) $this->payAmount, 3),
                'paid_on' => Carbon::parse($this->payDate)->toDateString(),
                'transaction_no' => $this->payTxn,
                'confirmed_by_user_id' => $user->id,
                'confirmed_at' => Carbon::now(),
            ]);

            return (string) $finance->vehicle?->displayName();
        });

        session()->flash('car_installments_status', __('Marked paid for :car.', ['car' => $car]));
        $this->closePay();
    }

    // ──────────────────────────────────────────────────────── Statement ──

    public function openStatement(int $financeId): void
    {
        $this->guard();
        if (CarFinance::query()->whereKey($financeId)->exists()) {
            $this->statementId = $financeId;
        }
    }

    public function closeStatement(): void
    {
        $this->statementId = null;
    }

    /** Take a payment back. The owner only; the row stays, marked cancelled. */
    public function cancelPayment(int $paymentId): void
    {
        $user = $this->guard();
        abort_unless($user->isSuperAdmin(), 403);

        $payment = CarFinancePayment::query()->whereNull('cancelled_at')->find($paymentId);
        if ($payment === null) {
            return;
        }

        $payment->update(['cancelled_at' => Carbon::now(), 'cancelled_by_user_id' => $user->id]);
        session()->flash('car_installments_status', __('The payment was taken back. That month is to pay again.'));
    }

    /**
     * Who the reminder reaches, by name, and who it cannot reach.
     *
     * @return array{reached: list<string>, no_email: list<string>}
     */
    private function reminderPeople(): array
    {
        $people = ['reached' => [], 'no_email' => []];
        foreach (app(CarInstallmentReminders::class)->people() as $person) {
            $email = trim((string) $person->email);
            $people[$email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? 'reached' : 'no_email'][] = (string) $person->name;
        }

        return $people;
    }

    /**
     * Send the reminder email, now, to the person pressing: the way to see
     * that the ERP's email reaches them before a payment day depends on it.
     */
    public function sendTestReminder(CarInstallmentReminders $reminders): void
    {
        $user = $this->guard();
        $this->resetErrorBag('reminder');

        $email = trim((string) $user->email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->addError('reminder', __('Your account has no email address. Add one on your Profile page first.'));

            return;
        }

        $key = 'car-installments-test:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 3)) {
            $this->addError('reminder', __('Three test emails were just sent. Wait ten minutes before the next one.'));

            return;
        }
        RateLimiter::hit($key, 600);

        if (! $reminders->sendTest($user)) {
            $this->addError('reminder', __('The test email could not be sent. The reminder will not arrive either: tell IT that the ERP email is not working.'));

            return;
        }

        // Said inside the Reminder box, beside the button: the box is at the
        // bottom of the page and the notice at the top would be out of sight.
        session()->flash('car_installments_test', __('A test email was sent to :email. If it is not there in a few minutes, look in the spam folder.', ['email' => $email]));
    }

    public function render(): View
    {
        $user = $this->guard();
        $today = Carbon::now()->startOfDay();
        $monthEnd = $today->copy()->endOfMonth()->toDateString();

        $finances = CarFinance::query()->with('payments')->get()->keyBy('vehicle_id');
        $vehicles = $this->cars()->orderBy('name')->orderBy('plate_no')->get();

        $groups = ['unanswered' => [], 'installments' => [], 'cash' => [], 'finished' => []];
        $hiddenOff = 0;
        $dueThisMonthFils = 0;
        $balanceFils = 0;
        $late = 0;

        foreach ($vehicles as $vehicle) {
            /** @var CarFinance|null $finance */
            $finance = $finances->get($vehicle->id);
            $running = $finance !== null && $finance->isInstallments() && ! $finance->isFinished();

            // A switched-off car stays out of sight unless money is still owed on it.
            if (! $vehicle->active && ! $running && ! $this->showOff) {
                $hiddenOff++;

                continue;
            }

            $row = ['vehicle' => $vehicle, 'finance' => $finance, 'next' => null, 'left' => 0, 'balance' => 0.0, 'late' => 0];

            if ($finance === null) {
                $groups['unanswered'][] = $row;
            } elseif ($finance->isCash()) {
                $groups['cash'][] = $row;
            } elseif ($running) {
                $unpaid = $finance->unpaid();
                $row['next'] = $unpaid[0];
                $row['left'] = count($unpaid);
                $row['balance'] = $finance->balance();
                $row['late'] = $finance->lateCount($today);
                $late += $row['late'];
                $balanceFils += $finance->balanceFils();
                foreach ($unpaid as $installment) {
                    if ($installment['due_on']->toDateString() <= $monthEnd) {
                        $dueThisMonthFils += (int) round($installment['amount'] * 1000);
                    }
                }
                $groups['installments'][] = $row;
            } else {
                $groups['finished'][] = $row;
            }
        }

        // The payment that comes first is on top; a late one is the oldest date.
        usort($groups['installments'], static fn (array $a, array $b): int => $a['next']['due_on']->getTimestamp() <=> $b['next']['due_on']->getTimestamp());

        $setting = $this->settingVehicleId !== null ? $vehicles->firstWhere('id', $this->settingVehicleId) : null;
        /** @var CarFinance|null $paying */
        $paying = $this->payingId !== null ? $finances->firstWhere('id', $this->payingId) : null;
        /** @var CarFinance|null $statement */
        $statement = $this->statementId !== null ? $finances->firstWhere('id', $this->statementId) : null;
        $statement?->load('payments.confirmedBy:id,name', 'payments.cancelledBy:id,name', 'vehicle');

        return view('rental::car-installments', [
            'groups' => $groups,
            'hiddenOff' => $hiddenOff,
            'dueThisMonth' => (float) ($dueThisMonthFils / 1000),
            'balance' => (float) ($balanceFils / 1000),
            'late' => $late,
            'today' => $today,
            'setting' => $setting,
            'paying' => $paying,
            'payingNext' => $paying?->nextDue(),
            'statement' => $statement,
            'isOwner' => $user->isSuperAdmin(),
            'reminderPeople' => $this->reminderPeople(),
        ]);
    }
}
