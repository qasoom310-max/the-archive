<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyClosing;
use Modules\Limousine\Models\LimoPettyLine;
use Modules\Limousine\Models\LimoPettyMove;
use Modules\Limousine\Services\PettyCash as PettyCashService;
use Modules\Limousine\Services\PettyDoubleBills;
use RuntimeException;

/**
 * One driver's petty cash on one page (the owner, 2026-12-15): the one figure
 * first (he holds / we owe him), then everything done for him from here: give
 * cash, decide his waiting bills, take cash back, close.
 *
 * Who does what:
 *  - give cash, change his limit: whoever runs the desk ({@see PettyCashService::mayManage()});
 *  - bills, cash returned, close: the accountant ({@see PettyCashService::mayConfirm()});
 *  - put back a bill marked "not from the cash we gave him": whoever marked it, or the owner;
 *  - not collected, undo a closing, remove a bill, void an entry: the owner only;
 *  - his opening balance (enter it, cancel it until his next closing): the
 *    owner and the accountant ({@see PettyCashService::mayEnterOpening()}).
 */
#[Layout('components.layouts.app')]
#[Title('Driver petty cash')]
final class PettyDriverAccount extends Component
{
    use GuardsModelAccess;

    #[Locked]
    public int $driverId = 0;

    /** Which dialog is open: give · returned · written_off · limit · close · opening, or empty. */
    public string $dialog = '';

    /** The opening balance dialog, which way: `held` he held our cash · `owed` we owed him. */
    public string $way = 'held';

    public string $amount = '';

    public string $date = '';

    public string $notes = '';

    /** Shown at the top after an action; a flash would be gone before Livewire redraws. */
    public string $notice = '';

    protected function accessModelKey(): string
    {
        return 'limousine.petty_cash';
    }

    public function mount(int $driver): void
    {
        $this->guardAccess(Permission::Read);
        abort_unless(LimoDriver::query()->whereKey($driver)->exists(), 404);
        $this->driverId = $driver;
    }

    private function me(): string
    {
        return (string) (Auth::user()->name ?? '');
    }

    private static function isOwner(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    /** The permission each dialog needs; also the list of dialogs that exist. */
    private function guardDialog(string $dialog): void
    {
        $this->guardAccess(Permission::Write);
        $allowed = match ($dialog) {
            'give', 'limit' => PettyCashService::mayManage(Auth::user()),
            'returned', 'close' => PettyCashService::mayConfirm(Auth::user()),
            'written_off' => self::isOwner(),
            'opening' => PettyCashService::mayEnterOpening(Auth::user()),
            default => false,
        };
        abort_unless($allowed, 403);
    }

    public function open(string $dialog, PettyCashService $petty): void
    {
        $this->guardDialog($dialog);
        $account = $petty->driverAccount($this->driverId);
        $this->dialog = $dialog;
        // An opening balance is from the day before his first cash here.
        $this->date = $dialog === 'opening' ? $petty->openingDay($this->driverId) : now()->format('Y-m-d');
        $this->way = 'held';
        $this->notes = '';
        $this->notice = '';
        $this->amount = match ($dialog) {
            // Whatever he holds is the usual answer for both; it can be changed.
            'returned', 'written_off' => $account['holds'] > 0 ? (string) $account['holds'] : '',
            'limit' => (string) $account['limit'],
            default => '',
        };
        $this->resetErrorBag();
    }

    public function closeDialog(): void
    {
        $this->dialog = '';
    }

    public function save(PettyCashService $petty): void
    {
        $dialog = $this->dialog;
        $this->guardDialog($dialog);
        $driver = LimoDriver::query()->findOrFail($this->driverId);
        $money = static fn (float $v): string => \App\Erp\Views\ValueFormat::money($v);

        if ($dialog === 'close') {
            $this->validate(['notes' => ['nullable', 'string', 'max:1000']]);
            $closing = $petty->close($this->driverId, $this->me(), $this->notes);
            $this->dialog = '';
            $this->notice = $closing === null
                ? __('Nothing new to close.')
                : __('Closed as :number. Everything before it is locked.', ['number' => $closing->number()]);

            return;
        }

        if ($dialog === 'opening') {
            $this->validate([
                'way' => ['required', 'in:held,owed'],
                'amount' => ['required', 'numeric', 'min:0.001', 'max:100000'],
                'date' => ['required', 'date'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ], [], ['amount' => __('Amount'), 'date' => __('Date'), 'notes' => __('Note')]);

            $amount = (float) $this->amount;
            $problem = $petty->openingProblem($this->driverId, $amount, $this->date);
            if ($problem !== null || $petty->enterOpening($this->driverId, $this->way === 'held', $amount, $this->date, $this->notes, $this->me()) === null) {
                $this->addError('amount', $problem ?? __('This opening balance could not be saved. Check the amount.'));

                return;
            }
            $this->dialog = '';
            $this->notice = ($this->way === 'held'
                ? __('Opening balance saved: :driver held :amount before we started here.', ['driver' => $driver->name, 'amount' => $money($amount)])
                : __('Opening balance saved: we owed :driver :amount before we started here.', ['driver' => $driver->name, 'amount' => $money($amount)]))
                . ' ' . __('The office cash is not changed.');

            return;
        }

        $this->validate([
            'amount' => ['required', 'numeric', $dialog === 'limit' ? 'min:0' : 'min:0.001', 'max:100000'],
            'date' => ['required', 'date'],
            'notes' => [$dialog === 'written_off' ? 'required' : 'nullable', 'string', 'max:1000'],
        ], [], ['amount' => __('Amount'), 'date' => __('Date'), 'notes' => $dialog === 'written_off' ? __('Reason') : __('Note')]);

        $amount = (float) $this->amount;

        if ($dialog === 'limit') {
            $petty->setLimit($this->driverId, $amount, $this->me());
            $this->notice = __(':driver may now hold up to :amount.', ['driver' => $driver->name, 'amount' => $money($amount)]);
        } elseif ($dialog === 'give') {
            $problem = $petty->issueProblem($driver, $amount);
            if ($problem !== null || $petty->issue($driver, $amount, $this->date, $this->notes !== '' ? mb_substr($this->notes, 0, 255) : null, $this->me()) === null) {
                $this->addError('amount', $problem ?? __('This cash could not be given. Check the amount.'));

                return;
            }
            $this->notice = __(':amount given to :driver.', ['amount' => $money($amount), 'driver' => $driver->name]);
        } else {
            $move = $dialog === 'returned'
                ? $petty->recordReturn($this->driverId, $amount, $this->date, $this->notes, $this->me())
                : $petty->writeOff($this->driverId, $amount, $this->date, $this->notes, $this->me());
            if ($move === null) {
                $this->addError('amount', __('That is more than he holds.'));

                return;
            }
            $this->notice = $dialog === 'returned'
                ? __(':amount received back from :driver. It is in the office cash.', ['amount' => $money($amount), 'driver' => $driver->name])
                : __(':amount will not be collected from :driver. It is not deducted from his salary.', ['amount' => $money($amount), 'driver' => $driver->name]);
        }

        $this->dialog = '';
    }

    private function guardBills(): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless(PettyCashService::mayConfirm(Auth::user()), 403);
    }

    /** A bill of this driver, or null when it is not his. The service refuses one that is not waiting any more. */
    private function waitingBill(int $expenseId): ?LimoExpense
    {
        return LimoExpense::query()->whereKey($expenseId)->where('driver_id', $this->driverId)->first();
    }

    /** This waiting bill was paid from the cash we gave him. `$paper`: "I hold the paper" said now. */
    public function countBill(int $expenseId, bool $paper, PettyCashService $petty): void
    {
        $this->guardBills();
        $expense = $this->waitingBill($expenseId);
        $this->notice = $expense !== null && $petty->countWaitingBill($expense, $this->me(), $paper) !== null
            ? __('Bill :reference now counts as paid from the cash we gave him.', ['reference' => (string) $expense->reference])
            : __('That bill could not be added. The office must hold its original paper.');
    }

    /** The office paid this one: it is not from the cash we gave him. It stays listed, with a way back. */
    public function excludeBill(int $expenseId, PettyCashService $petty): void
    {
        $this->guardBills();
        $expense = $this->waitingBill($expenseId);
        $this->notice = $expense !== null && $petty->excludeExpense($expense, $this->me())
            ? __('Bill :reference is marked: not from the cash we gave him. Pressed by mistake? Press Put back in the list below.', ['reference' => (string) $expense->reference])
            : __('That bill is not waiting to be decided any more.');
    }

    /**
     * Who may take "not from the cash we gave him" back: whoever said it, or
     * the owner. So a slip is undone by the person who made it, and a bill the
     * owner took off his cash is not put back behind the owner's back.
     */
    private function mayPutBack(LimoExpense $expense): bool
    {
        $by = (string) $expense->getAttribute('petty_excluded_by');

        return self::isOwner() || ($by !== '' && $by === $this->me());
    }

    /** The way back: the bill is not marked any more and waits to be decided again. Nothing is counted. */
    public function putBackBill(int $expenseId, PettyCashService $petty): void
    {
        $this->guardBills();
        $expense = $this->waitingBill($expenseId);
        if ($expense === null || $expense->getAttribute('petty_excluded_at') === null) {
            $this->notice = __('That bill is not in this list any more.');

            return;
        }
        abort_unless($this->mayPutBack($expense), 403);

        $petty->putBackExpense($expense);
        $this->notice = __('Bill :reference is back with the bills to decide.', ['reference' => (string) $expense->reference]);
    }

    /** Every waiting bill whose paper the office holds, in one press. */
    public function addAllBills(PettyCashService $petty): void
    {
        $this->guardBills();
        $this->notice = __('Bills now counted as paid from the cash we gave him: :count', ['count' => $petty->addDriverBills($this->driverId, $this->me())]);
    }

    /**
     * An open bill comes off his cash: the owner, and the accountant. With
     * `$andExpense` the bill is deleted from Expenses too: the owner, and for
     * now the accountant ({@see PettyCashService::mayDeleteBill()}).
     */
    public function removeBill(int $lineId, bool $andExpense, PettyCashService $petty): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless($andExpense ? PettyCashService::mayDeleteBill(Auth::user()) : PettyCashService::mayRemoveBill(Auth::user()), 403);

        $line = LimoPettyLine::query()->whereKey($lineId)
            ->whereIn('advance_id', LimoPettyAdvance::query()->where('driver_id', $this->driverId)->select('id'))->first();
        $this->notice = $line !== null && $petty->removeBill($line, $this->me(), $andExpense)
            ? __('The bill is off his cash.')
            : __('That bill is locked by a closing. Undo the closing first.');
    }

    /**
     * The second entry of a bill listed as entered twice is deleted, from his
     * cash and from Expenses. The line is looked up among the listed pairs
     * again, so nothing else can be deleted through here.
     */
    public function deleteDouble(int $lineId, PettyDoubleBills $doubles): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless(PettyCashService::mayDeleteBill(Auth::user()), 403);

        $this->notice = $doubles->removeExtra($this->driverId, $lineId, $this->me())
            ?? __('The second entry is deleted. The first one stays.');
    }

    /** Every second entry that is sure, in one go. */
    public function deleteAllDoubles(PettyDoubleBills $doubles): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless(PettyCashService::mayDeleteBill(Auth::user()), 403);

        try {
            $done = $doubles->removeSure($this->driverId, $this->me());
        } catch (RuntimeException) {
            $this->notice = __('This bill could not be deleted.') . ' ' . __('Nothing was deleted.');

            return;
        }
        $this->notice = $done > 0
            ? trans_choice('{1} :count second entry is deleted. The first one stays.|[2,*] :count second entries are deleted. The first ones stay.', $done, ['count' => $done])
            : __('Nothing here is sure to be entered twice.');
    }

    /** "They are two different bills": it is not listed as entered twice again. */
    public function notDouble(int $lineId, PettyDoubleBills $doubles): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless(PettyCashService::mayRemoveBill(Auth::user()), 403);

        $this->notice = $doubles->notDouble($this->driverId, $lineId, $this->me())
            ?? __('Noted: they are two different bills.');
    }

    /**
     * The owner takes back a cash-returned or not-collected entry made by
     * mistake. An opening balance: the owner, and the accountant.
     */
    public function voidMove(int $moveId, PettyCashService $petty): void
    {
        $this->guardAccess(Permission::Write);

        $move = LimoPettyMove::query()->whereKey($moveId)->where('driver_id', $this->driverId)->first();
        abort_unless($move?->isOpening() ? PettyCashService::mayEnterOpening(Auth::user()) : self::isOwner(), 403);

        $this->notice = $move !== null && $petty->voidMove($move, $this->me())
            ? __('The entry is cancelled and no longer counts.')
            : __('That entry is locked by a closing. Undo the closing first.');
    }

    /** The owner undoes the latest closing. */
    public function undoClosing(int $closingId, PettyCashService $petty): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless(self::isOwner(), 403);

        $closing = LimoPettyClosing::query()->whereKey($closingId)->where('driver_id', $this->driverId)->first();
        $this->notice = $closing !== null && $petty->reverseClosing($closing, $this->me())
            ? __('Closing :number is undone. Its cash and bills are open again.', ['number' => $closing->number()])
            : __('Only the latest closing can be undone.');
    }

    public function render(PettyCashService $petty, PettyDoubleBills $doubles): View
    {
        $driver = LimoDriver::query()->findOrFail($this->driverId);
        $write = $this->mayAccess(Permission::Write);
        $last = $petty->lastClosing($this->driverId);
        $canBills = $write && PettyCashService::mayConfirm(Auth::user());
        $marked = $petty->excludedExpensesForDriver($this->driverId);

        return view('limousine::petty-driver-account', [
            'driver' => $driver,
            'account' => $petty->driverAccount($this->driverId),
            'officeCash' => $petty->floatBalance(),
            'plan' => $petty->closingPlan($this->driverId),
            'waiting' => $petty->unlinkedExpensesForDriver($this->driverId),
            'marked' => $marked,
            // The marked bills this person may put back (the others are shown without the button).
            'putBack' => $canBills ? $marked->filter(fn (LimoExpense $e): bool => $this->mayPutBack($e))->modelKeys() : [],
            'open' => $petty->openItems($this->driverId),
            // Bills that are on his cash twice: the same paper entered on two different days.
            'doubles' => $doubles->forDriver($this->driverId),
            'closings' => LimoPettyClosing::query()->where('driver_id', $this->driverId)->orderByDesc('id')->limit(50)->get(),
            'lastClosingId' => $last?->id,
            'canGive' => $write && PettyCashService::mayManage(Auth::user()),
            'canBills' => $canBills,
            'isOwner' => $write && self::isOwner(),
            // His opening balance: the owner and the accountant enter it, once.
            'canOpening' => $write && PettyCashService::mayEnterOpening(Auth::user()),
            'openingEntry' => $petty->openingFor($this->driverId),
            // Delete beside a cash given: the owner and the accountant.
            'canDeleteCash' => PettyCashService::mayDeleteCash(Auth::user()),
            // Taking a bill off his cash: the owner and the accountant.
            'canRemoveBill' => PettyCashService::mayRemoveBill(Auth::user()),
            // Deleting it from Expenses too: the owner, and for now the accountant.
            'canDeleteBill' => PettyCashService::mayDeleteBill(Auth::user()),
        ]);
    }
}
