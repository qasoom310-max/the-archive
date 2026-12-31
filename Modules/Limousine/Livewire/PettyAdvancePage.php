<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyCategory;
use Modules\Rental\Models\Vehicle;
use Modules\Limousine\Services\BillLookAlikes;
use Modules\Limousine\Services\PettyCash as PettyCashService;

/**
 * One cash given to a driver, and the bills filed under it. What the driver
 * holds or is owed is ONE figure across all his cash, on his own page
 * ({@see PettyDriverAccount}); nothing is settled here.
 *
 * The receipts are entered here line by line because that IS the control: a
 * lump "spent 84" proves nothing; five slips that add to 84, each with a
 * category and a photo, is something an owner can check.
 */
#[Layout('components.layouts.app')]
#[Title('Petty Cash')]
final class PettyAdvancePage extends Component
{
    use GuardsModelAccess;

    protected function accessModelKey(): string
    {
        return 'limousine.petty_cash';
    }

    /** The advance being worked — server-set; the browser must not repoint it. */
    #[Locked]
    public int $id = 0;

    public function mount(int $id): void
    {
        $this->guardAccess(Permission::Read);
        $this->id = $id;
        abort_unless(LimoPettyAdvance::query()->whereKey($id)->exists(), 404);

        // Arrived from a Delete button beside this cash on a driver's statement
        // or page: open the delete box at once (for who may delete, as everywhere).
        if (request()->query('delete') === '1' && PettyCashService::mayDeleteCash(Auth::user())) {
            $this->deleting = true;
        }
    }

    private function advance(): ?LimoPettyAdvance
    {
        return LimoPettyAdvance::query()->with(['driver', 'lines' => fn ($q) => $q->orderBy('date')->orderBy('id')])->find($this->id);
    }

    /**
     * Add ALL his bills already in Expenses to this cash in one press, oldest
     * first down to the newest (no ticking). Each is a receipt; no new expenses.
     */
    public function linkExpenses(PettyCashService $petty): void
    {
        $this->guardAccess(Permission::Write);

        $advance = $this->advance();
        if ($advance === null || $advance->isCleared()) {
            return;
        }

        $added = 0;
        foreach ($petty->unlinkedExpensesFor($advance) as $expense) {
            if ($petty->addExpenseAsReceipt($advance, $expense) !== null) {
                $added++;
            }
        }

        session()->flash('toast', __('Receipts added to this petty cash: :count', ['count' => $added]));
    }

    /** New receipt line. */
    public string $lineDate = '';

    public string $lineCategory = 'Fuel';

    public string $lineDescription = '';

    public string $lineAmount = '';

    public string $linePhoto = '';

    /** Which car the money was spent on — optional; feeding a driver has none. */
    public string $lineCarId = '';

    /**
     * The date and amount the "already entered" question was asked about; empty
     * when nothing is being asked. "Add it anyway" only counts for these exact
     * figures, so an answer never carries over to a different bill.
     */
    #[Locked]
    public string $askedAbout = '';

    public function updatedLineDate(): void
    {
        $this->askedAbout = '';
    }

    public function updatedLineAmount(): void
    {
        $this->askedAbout = '';
    }

    /**
     * Add the typed bill. When this driver already has a bill with the same
     * date and amount, nothing is saved: the page shows it and asks.
     */
    public function addLine(): void
    {
        $this->saveLine(false);
    }

    /** "Different bill: add it anyway", the answer to the question on screen. */
    public function addLineAnyway(): void
    {
        $this->saveLine(true);
    }

    /** "Same bill: do not add it": the typed bill is cleared, nothing is saved. */
    public function dropLine(): void
    {
        $this->guardAccess(Permission::Write);
        $this->clearLine();
    }

    private function clearLine(): void
    {
        $this->askedAbout = '';
        $this->lineDescription = '';
        $this->lineAmount = '';
        $this->linePhoto = '';
        $this->lineCarId = '';
        $this->resetErrorBag();
    }

    /** The typed date and amount as one value, to tell whether the figures changed. */
    private function lineFigures(): string
    {
        return Carbon::parse($this->lineDate)->toDateString() . '|' . number_format(round((float) $this->lineAmount, 3), 3, '.', '');
    }

    /**
     * Bills already entered for this driver with the typed date and amount.
     *
     * @return list<array{key: string, reference: string, url: string, date: string, purpose: string, same_purpose: bool, details: string, amount: float, cash: string, reason: string}>
     */
    private function lookAlikes(LimoPettyAdvance $advance): array
    {
        return app(BillLookAlikes::class)->forDriver(
            (int) $advance->driver_id,
            Carbon::parse($this->lineDate)->toDateString(),
            round((float) $this->lineAmount, 3),
            $this->lineCategory,
        );
    }

    private function saveLine(bool $different): void
    {
        $this->guardAccess(Permission::Write);

        $advance = $this->advance();
        if ($advance === null || $advance->isCleared()) {
            return;
        }

        $this->validate([
            'lineDate' => ['required', 'date'],
            // Against the owner's list, not a hardcoded one.
            'lineCategory' => ['required', \Illuminate\Validation\Rule::exists('limo_petty_categories', 'name')],
            'lineDescription' => ['nullable', 'string', 'max:255'],
            'lineAmount' => ['required', 'numeric', 'min:0.001'],
            'linePhoto' => ['nullable', 'string', 'max:500'],
            'lineCarId' => ['nullable', 'integer'],
        ]);

        $figures = $this->lineFigures();
        if (! ($different && $this->askedAbout === $figures) && $this->lookAlikes($advance) !== []) {
            $this->askedAbout = $figures;

            return;
        }

        // Label snapshotted beside the ref, like the queue's legs: the slip
        // keeps saying which car even after the car is renamed or sold.
        $car = $this->lineCarId !== '' ? Vehicle::query()->find((int) $this->lineCarId) : null;

        $advance->lines()->create([
            'date' => $this->lineDate,
            'category' => $this->lineCategory,
            'description' => $this->lineDescription !== '' ? $this->lineDescription : null,
            'amount' => round((float) $this->lineAmount, 3),
            'photo_path' => $this->linePhoto !== '' ? $this->linePhoto : null,
            'car_id' => $car?->id,
            'vehicle' => $car?->displayName(),
        ]);

        $this->clearLine();
    }

    /**
     * Take a receipt off this petty cash: the owner, and since his word of
     * 2026-12-22 the accountant. With `$andExpense` the bill is deleted from
     * Expenses too, for a bill that was simply wrong or entered twice: the
     * owner, and for now the accountant ({@see PettyCashService::mayDeleteBill()}).
     * A bill locked by a closing stays as it was closed.
     */
    public function removeLine(int $lineId, bool $andExpense = false): void
    {
        $this->guardAccess(Permission::Write);
        abort_unless($andExpense ? PettyCashService::mayDeleteBill(Auth::user()) : PettyCashService::mayRemoveBill(Auth::user()), 403);

        $line = $this->advance()?->lines()->whereKey($lineId)->first();
        if ($line === null) {
            return;
        }

        // Refused once a closing has locked the bill.
        app(PettyCashService::class)->removeBill($line, (string) (Auth::user()->name ?? ''), $andExpense);
    }

    /** Inline "new category" box, open when set. */
    public bool $addingCategory = false;

    public string $newCategory = '';

    public function openCategory(): void
    {
        $this->guardCategory();
        $this->newCategory = '';
        $this->addingCategory = true;
    }

    public function closeCategory(): void
    {
        $this->addingCategory = false;
    }

    /** Growing the spending list: an administrator or the supervisor accountant. */
    private function guardCategory(): void
    {
        abort_unless(PettyCashService::mayManage(Auth::user()), 403);
    }

    public function saveCategory(): void
    {
        $this->guardCategory();

        $this->validate([
            'newCategory' => ['required', 'string', 'max:60', \Illuminate\Validation\Rule::unique('limo_petty_categories', 'name')],
        ]);

        // No expense slot: an invented category files under "other" in the
        // ledger, carrying its own name in the notes.
        LimoPettyCategory::query()->create(['name' => trim($this->newCategory)]);

        $this->lineCategory = trim($this->newCategory);
        $this->addingCategory = false;
    }

    /** The delete dialog: open or not, and why the cash is deleted. */
    public bool $deleting = false;

    public string $deleteReason = '';

    public function openDelete(): void
    {
        abort_unless(PettyCashService::mayDeleteCash(Auth::user()), 403);
        $this->deleting = true;
        $this->deleteReason = '';
        $this->resetErrorBag();
    }

    public function closeDelete(): void
    {
        $this->deleting = false;
    }

    /**
     * Delete this cash given (the owner or the accountant, with a reason). Its bills are
     * not deleted: they move to his other cash. What was deleted, by whom and
     * why stays in the activity log.
     */
    public function deleteCash(PettyCashService $petty): void
    {
        $this->guardAccess(Permission::Write);
        $user = Auth::user();
        abort_unless(PettyCashService::mayDeleteCash($user), 403);

        $this->validate(['deleteReason' => ['required', 'string', 'min:3', 'max:200']], [], ['deleteReason' => __('Reason')]);

        $advance = $this->advance();
        if ($advance === null) {
            return;
        }

        $driverId = (int) $advance->driver_id;
        $what = sprintf('%s · %s · %s · %s', (string) $advance->reference, (string) ($advance->driver->name ?? '—'),
            $advance->date?->toDateString() ?? '', number_format((float) $advance->amount, 3, '.', ''));

        $moved = null;
        $refused = $petty->deleteAdvance($advance, (string) ($user->name ?? ''), trim($this->deleteReason), $moved);
        if ($refused !== null) {
            $this->addError('deleteReason', $refused);

            return;
        }

        // The log keeps where its bills went, beside what was deleted and why.
        if ($moved !== null) {
            $what .= sprintf(' · %d bills (%s) moved to %s', $moved['count'], number_format($moved['total'], 3, '.', ''), $moved['to']);
        }
        app(\App\Erp\Activity\ActivityLogger::class)->log('petty_cash_deleted', $what, trim($this->deleteReason));
        session()->flash('toast', $moved === null
            ? __(':reference was deleted.', ['reference' => (string) $advance->reference])
            : trans_choice('{1} :reference was deleted. Its bill moved to :to and still counts on his cash.|[2,*] :reference was deleted. Its :count bills moved to :to and still count on his cash.', $moved['count'], ['reference' => (string) $advance->reference, 'count' => $moved['count'], 'to' => $moved['to']]));

        $this->redirect(url('/app/limousine/petty_cash/driver/' . $driverId), navigate: true);
    }

    public function render(): View
    {
        $advance = $this->advance();
        abort_if($advance === null, 404);

        $linesTotal = $advance->linesTotal();
        $difference = round((float) $advance->amount - $linesTotal, 3);

        if ($this->lineDate === '') {
            $this->lineDate = now()->format('Y-m-d');
        }

        return view('limousine::petty-advance', [
            'advance' => $advance,
            'linesTotal' => $linesTotal,
            'difference' => $difference,
            'categories' => LimoPettyCategory::query()->orderBy('id')->pluck('name')->all(),
            // The question before a bill that looks already entered is added.
            'lookAlikes' => $this->askedAbout !== '' ? $this->lookAlikes($advance) : [],
            'canAddCategory' => PettyCashService::mayManage(Auth::user()),
            'cars' => Vehicle::query()->orderBy('name')->get(['id', 'name', 'plate_no']),
            'canEdit' => ! $advance->isCleared() && $this->mayAccess(Permission::Write),
            // Taking a bill off: the owner and the accountant, only while no closing locked it.
            'canRemove' => PettyCashService::mayRemoveBill(Auth::user()),
            // Deleting the bill from Expenses as well: the owner, and for now the accountant.
            'canDeleteBill' => PettyCashService::mayDeleteBill(Auth::user()),
            'unlinked' => app(PettyCashService::class)->unlinkedExpensesFor($advance),
            // Deleting cash given: the owner and the accountant.
            'canDelete' => PettyCashService::mayDeleteCash(Auth::user()),
            // Said in the delete box before he presses: where its bills go
            // (his other cash), or null when this is his only cash given.
            'billsHome' => $this->deleting && $advance->lines->isNotEmpty()
                ? app(PettyCashService::class)->filingAdvance((int) $advance->driver_id, (int) $advance->id)
                : null,
        ]);
    }
}
