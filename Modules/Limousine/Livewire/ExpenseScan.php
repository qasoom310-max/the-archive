<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Money\ExchangeRateService;
use App\Erp\Security\Permission;
use App\Livewire\Concerns\GuardsModelAccess;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Limousine\Http\Controllers\ExpenseBillController;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoDriverBill;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Services\BillScanner;
use Modules\Limousine\Services\BillLookAlikes;
use Modules\Limousine\Services\ScannedBillDuplicates;
use Modules\Limousine\Support\BillDateCheck;

/**
 * Scan a bill: take a photo, check what was read, save it as an expense.
 *
 * The reading is a suggestion. Every figure lands in an ordinary box that can
 * be corrected, the photo stays on screen beside them, and nothing becomes an
 * expense until Save is pressed.
 */
#[Layout('components.layouts.app')]
#[Title('Scan a bill')]
final class ExpenseScan extends Component
{
    use GuardsModelAccess;

    /** The scan being reviewed. Set by the server from the upload, never by the browser. */
    #[Locked]
    public string $token = '';

    /**
     * Things the reader was unsure of, to look at twice.
     *
     * @var list<string>
     */
    #[Locked]
    public array $check = [];

    /**
     * A driver's photographed bill is saved only with its ORIGINAL paper in the
     * office: the VAT authority asks for the originals at the year end.
     */
    public bool $originalReceived = false;

    /** A bill a driver sent through his trip link, being checked. Server-set only. */
    #[Locked]
    public int $billId = 0;

    /** The expense "Save and scan next" just saved, to confirm it on the next screen. */
    #[Locked]
    public string $savedReference = '';

    /**
     * The saved bill the last scan turned out to be, when the person said
     * "same bill" or the very same photo was refused: shown on the first
     * screen, so its number can be written on the paper. Server-set only.
     *
     * @var list<array{reference: string, url: string, date: string, payee: string, purpose: string, amount: float}>
     */
    #[Locked]
    public array $alreadyThere = [];

    /** No driver: an office bill. */
    public const NO_DRIVER = 'none';

    /**
     * Whose bills are being scanned: a driver's id, NO_DRIVER for office
     * bills, or empty while nothing is chosen yet. Chosen once, then kept for
     * every bill until it is changed, so a driver's pile goes in one run.
     */
    #[Url(as: 'driver', except: '')]
    public string $driver = '';

    /** Not paid from the driver's petty cash. */
    public const NO_ADVANCE = 'none';

    /**
     * Was this bill paid from the cash the driver was given? An open petty-cash
     * advance of THIS driver (its id), NO_ADVANCE, or empty while unanswered.
     * Kept for the whole run, like the driver.
     */
    public string $advance = '';

    /** Bills saved for this driver in this run, and what they add up to (BHD). */
    #[Locked]
    public int $savedCount = 0;

    #[Locked]
    public float $savedTotal = 0.0;

    public string $date = '';

    public string $category = 'other';

    public string $payee = '';

    /** The currency the bill is in. The expense itself is always saved in BHD. */
    public string $currency = 'BHD';

    /** BHD value of one unit of the bill's currency; 1 for a BHD bill. */
    public string $exchange_rate = '1';

    /** The amount before VAT, in the bill's currency. */
    public string $net_amount = '';

    public string $vat_rate = '0';

    public string $notes = '';

    /** The number printed on the bill, as read; can be corrected. */
    public string $bill_no = '';

    /**
     * The person looked at the saved bill with the same supplier, date and
     * total and says this one is a different bill. Not enough for the same
     * photo or the same bill number: those are never saved twice.
     */
    public bool $notDuplicate = false;

    /**
     * The person looked at the paper and says its date really is this old
     * ({@see BillDateCheck}). Withdrawn whenever the date changes.
     */
    public bool $dateConfirmed = false;

    /**
     * The reader could not read this bill's date for sure, so the date box
     * started empty: said beside the box until a date is typed. Server-set only.
     */
    #[Locked]
    public bool $dateUnread = false;

    protected function accessModelKey(): string
    {
        return 'limousine.expense';
    }

    public function mount(): void
    {
        $this->guardAccess(Permission::Create);

        request()->attributes->set('breadcrumb_terminal_label', __('Scan a bill'));

        // The driver rides in the address, so a refresh keeps the run going.
        // Anything that is not a real driver is dropped.
        if ($this->driver !== self::NO_DRIVER && $this->driverId() === null) {
            $this->driver = '';
        }
        $this->defaultAdvance();

        // A bill a driver sent: opened from "Bills from drivers".
        $bill = request()->query('bill');
        if (is_string($bill) && ctype_digit($bill)) {
            $this->openDriverBill((int) $bill);

            return;
        }

        // A scan can be reopened by its address while it is still parked
        // (the same owner-only check as review() applies).
        $token = request()->query('scan');
        if (is_string($token) && $token !== '' && $this->scan($token) !== null) {
            $this->review($token);
        }
    }

    /** Load the reading the upload just produced. */
    public function review(string $token): void
    {
        $this->guardAccess(Permission::Create);

        $scan = $this->scan($token);
        if ($scan === null) {
            $this->addError('scan', __('That scan has expired. Take the photo again.'));

            return;
        }

        // A date nobody read is never shown as if it had been.
        $draft = BillScanner::withoutGuessedDate($scan['draft']);
        $plain = static fn (float $v): string => $v > 0.0 ? rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.') : '';

        $this->token = $token;
        $this->savedReference = '';
        $this->alreadyThere = [];
        $this->check = array_values($draft['check']);
        $this->date = self::readDate($draft);
        $this->dateUnread = $this->date === '';
        $this->category = (string) $draft['category'];
        $this->currency = $this->knownCurrency((string) $draft['currency']);
        $this->exchange_rate = $this->rateFor($this->currency);
        $this->payee = (string) $draft['payee'];
        $this->net_amount = $plain((float) $draft['net_amount']);
        $this->vat_rate = (string) $draft['vat_rate'];
        $this->notes = (string) $draft['notes'];
        $this->bill_no = (string) ($draft['bill_no'] ?? '');
        $this->notDuplicate = false;
        $this->dateConfirmed = false;
        $this->resetValidation();
    }

    public string $rejectReason = '';

    /** Reject the driver's bill with the reason; it waits for the accountant to tell him in person. */
    public function rejectBill(): void
    {
        $this->guardAccess(Permission::Create);
        if ($this->billId <= 0) {
            return;
        }

        $this->validate(['rejectReason' => ['required', 'string', 'max:500']], ['rejectReason.required' => __('Say why the bill is rejected.')]);

        $bill = LimoDriverBill::query()->find($this->billId);
        if ($bill === null || ! $bill->reject($this->rejectReason, Auth::id() !== null ? (int) Auth::id() : null)) {
            $this->addError('scan', __('That bill was already checked.'));

            return;
        }

        session()->flash('toast', __('Bill rejected. It waits under his name until you tell him.'));
        $this->redirect(url('/app/limousine/expense/driver-bills'), navigate: true);
    }

    /** A driver's bill, waiting: load what was read, the driver and his cash. */
    private function openDriverBill(int $id): void
    {
        $bill = LimoDriverBill::query()->where('status', LimoDriverBill::STATUS_NEW)->find($id);
        if ($bill === null) {
            $this->addError('scan', __('That bill was already checked.'));

            return;
        }

        $this->billId = (int) $bill->id;
        $this->driver = (string) $bill->driver_id;
        $this->advance = '';
        $this->defaultAdvance();

        // A date nobody read is never shown as if it had been.
        $draft = BillScanner::withoutGuessedDate(is_array($bill->draft) ? $bill->draft : []);
        $plain = static fn (float $v): string => $v > 0.0 ? rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.') : '';
        $this->check = array_values(array_filter(is_array($draft['check'] ?? null) ? $draft['check'] : [], 'is_string'));
        if ($draft === []) {
            $this->check[] = __('This bill could not be read. Type the figures from the photo.');
        }
        // The duplicate guard: say so before it is saved a second time.
        foreach (app(\Modules\Limousine\Services\DriverBillDuplicates::class)->lookalikes($bill) as $line) {
            $this->check[] = __('Looks like a bill already sent:') . ' ' . $line;
        }
        // No reading, no date: it is typed from the photo, never today's by default.
        $this->date = self::readDate($draft);
        $this->dateUnread = $this->date === '';
        $this->category = (string) ($draft['category'] ?? 'other');
        $this->currency = $this->knownCurrency((string) ($draft['currency'] ?? 'BHD'));
        $this->exchange_rate = $this->rateFor($this->currency);
        $this->payee = (string) ($draft['payee'] ?? '');
        $this->net_amount = $plain((float) ($draft['net_amount'] ?? 0));
        $this->vat_rate = (string) ($draft['vat_rate'] ?? '0');
        $this->notes = (string) ($draft['notes'] ?? '');
        $this->bill_no = (string) ($draft['bill_no'] ?? '');
        $this->notDuplicate = false;
        $this->dateConfirmed = false;
        $this->resetValidation();
    }

    /** Throw the scan away and start again; its photo goes with it. */
    public function discard(): void
    {
        // A driver's bill is not thrown away here: it is rejected with a reason.
        if ($this->billId > 0) {
            return;
        }

        $scan = $this->token !== '' ? $this->scan($this->token) : null;
        if ($scan !== null) {
            Storage::disk(BillScanner::DISK)->delete($scan['path']);
            Cache::forget(ExpenseBillController::cacheKey($this->token));
        }

        $this->clear();
    }

    /**
     * The person compared the two: the bill on screen IS the one already
     * saved. Nothing is saved and the new photo is dropped; the first screen
     * then shows the saved number, to write on the paper.
     */
    public function sameBill(): void
    {
        $this->guardAccess(Permission::Create);

        // A driver's photo is answered with a reason (Reject), never dropped here.
        if ($this->billId > 0 || $this->token === '') {
            return;
        }

        $matches = $this->duplicates($this->currentHash());
        if ($matches === []) {
            return;
        }

        $saved = array_map(static fn (array $m): array => self::savedLine($m['expense']), $matches);
        $this->discard();
        $this->alreadyThere = $saved;
    }

    /**
     * The upload refused the very same photo: show which expense it already
     * is, as large as after "same bill", instead of one line of red text.
     */
    public function samePhoto(int $expense): void
    {
        $this->guardAccess(Permission::Create);

        $saved = $this->mayAccess(Permission::Read) ? LimoExpense::query()->find($expense) : null;
        if ($saved === null) {
            return;
        }

        $this->savedReference = '';
        $this->alreadyThere = [self::savedLine($saved)];
    }

    /**
     * A saved bill as the scan screen names it.
     *
     * @return array{reference: string, url: string, date: string, payee: string, purpose: string, amount: float}
     */
    private static function savedLine(LimoExpense $expense): array
    {
        return [
            'reference' => (string) $expense->reference,
            'url' => url('/app/limousine/expense/' . $expense->id),
            'date' => (string) $expense->date?->format('j-M-y'),
            'payee' => (string) ($expense->payee ?? ''),
            'purpose' => BillLookAlikes::purpose($expense),
            'amount' => (float) $expense->amount,
        ];
    }

    /** Back to the first screen, ready for a photo. Touches nothing on disk. */
    private function clear(): void
    {
        $this->alreadyThere = [];
        $this->reset(['token', 'check', 'date', 'payee', 'net_amount', 'notes', 'currency', 'exchange_rate', 'bill_no', 'notDuplicate', 'dateConfirmed', 'dateUnread']);
        $this->category = 'other';
        $this->vat_rate = '0';
        $this->resetValidation();
    }

    /** A new choice starts a new run: the count belongs to one driver. */
    public function updatedDriver(): void
    {
        if ($this->driverId() === null && $this->driver !== self::NO_DRIVER) {
            $this->driver = '';
        }

        $this->savedCount = 0;
        $this->savedTotal = 0.0;
        $this->savedReference = '';
        $this->alreadyThere = [];
        $this->resetValidation('driver');
        $this->advance = '';
        $this->defaultAdvance();
    }

    /**
     * The driver's petty-cash advances still open (given, not yet settled),
     * oldest first: the cash his receipts are spent from.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, LimoPettyAdvance>
     */
    private function openAdvances(): \Illuminate\Database\Eloquent\Collection
    {
        $driverId = $this->driverId();
        if ($driverId === null || ! \Illuminate\Support\Facades\Schema::hasColumn('limo_petty_lines', 'expense_id')) {
            return new \Illuminate\Database\Eloquent\Collection();
        }

        $open = LimoPettyAdvance::query()
            ->where('driver_id', $driverId)
            ->whereIn('status', [LimoPettyAdvance::STATUS_ISSUED, LimoPettyAdvance::STATUS_CONFIRMED])
            ->orderBy('date')
            ->orderBy('id')
            ->get();
        if ($open->isNotEmpty()) {
            return $open;
        }

        // All his petty cash is closed, but his account runs on: the bill is
        // filed under his newest one and counts until his next closing.
        $latest = app(\Modules\Limousine\Services\PettyCash::class)->filingAdvance($driverId);

        return new \Illuminate\Database\Eloquent\Collection($latest !== null ? [$latest] : []);
    }

    /**
     * The driver's oldest open cash is the answer unless someone says
     * otherwise (the owner: bills come off by themselves). Can be changed,
     * or set to "No, not from petty cash".
     */
    private function defaultAdvance(): void
    {
        if ($this->advance !== '') {
            return;
        }

        $first = $this->openAdvances()->first();
        if ($first !== null) {
            $this->advance = (string) $first->id;
        }
    }

    /** Finished with this driver: back to choosing whose bills come next. */
    public function changeDriver(): void
    {
        $this->driver = '';
        $this->updatedDriver();
    }

    /** The chosen driver's id, only if that driver exists. */
    private function driverId(): ?int
    {
        if ($this->driver === '' || ! ctype_digit($this->driver)) {
            return null;
        }

        return LimoDriver::query()->whereKey((int) $this->driver)->exists() ? (int) $this->driver : null;
    }

    /** A changed date is a new question: the earlier "it is right" no longer stands. */
    public function updatedDate(): void
    {
        $this->dateConfirmed = false;
        $this->resetValidation(['date', 'dateConfirmed']);
    }

    /** One press on a date the screen offered in place of one that looks wrong. */
    public function useDate(string $date): void
    {
        if (in_array($date, BillDateCheck::fixes($this->date), true)) {
            $this->date = $date;
            $this->updatedDate();
        }
    }

    /** Choosing another currency looks up its rate; the rate box stays editable. */
    public function updatedCurrency(): void
    {
        $this->currency = $this->knownCurrency($this->currency);
        $this->exchange_rate = $this->rateFor($this->currency);
        $this->resetValidation('exchange_rate');
    }

    private function knownCurrency(string $code): string
    {
        $code = strtoupper(trim($code));

        return array_key_exists($code, LimoExpense::BILL_CURRENCIES) ? $code : 'BHD';
    }

    /**
     * BHD value of one unit: today's rate when it can be fetched, otherwise
     * the standard figure, so a lookup that fails never blocks an expense.
     */
    private function rateFor(string $currency): string
    {
        if ($currency === 'BHD') {
            return '1';
        }

        $rate = app(ExchangeRateService::class)->rate($currency, 'BHD');
        if ($rate === null || $rate <= 0.0) {
            $rate = LimoExpense::BILL_CURRENCIES[$currency];
        }

        return rtrim(rtrim(number_format($rate, 6, '.', ''), '0'), '.');
    }

    /** The rate in force for the maths: always 1 for BHD, whatever the box says. */
    private function rate(): float
    {
        if ($this->knownCurrency($this->currency) === 'BHD') {
            return 1.0;
        }

        return is_numeric($this->exchange_rate) ? max(0.0, (float) $this->exchange_rate) : 0.0;
    }

    public function save(): void
    {
        $expense = $this->store();
        if ($expense === null) {
            return;
        }

        session()->flash('toast', __('Expense :ref saved from the scanned bill.', ['ref' => (string) $expense->reference]));
        if ($this->billId > 0) {
            $this->redirect(url('/app/limousine/expense/driver-bills'), navigate: true);

            return;
        }
        $this->redirect(url('/app/limousine/expense/' . $expense->id), navigate: true);
    }

    /**
     * Save this bill and go straight back to the camera for the next one, for
     * working through a pile of bills on a phone without leaving the page.
     */
    public function saveAndNext(): void
    {
        $expense = $this->store();
        if ($expense === null) {
            return;
        }

        // A driver's bill: back to the list for the next one.
        if ($this->billId > 0) {
            session()->flash('toast', __('Expense :ref saved from the scanned bill.', ['ref' => (string) $expense->reference]));
            $this->redirect(url('/app/limousine/expense/driver-bills'), navigate: true);

            return;
        }

        $this->clear();
        $this->savedReference = (string) $expense->reference;
    }

    /** Check the boxes and write the expense. Null when something stopped it. */
    private function store(): ?LimoExpense
    {
        $this->guardAccess(Permission::Create);

        $bill = $this->billId > 0
            ? LimoDriverBill::query()->where('status', LimoDriverBill::STATUS_NEW)->find($this->billId)
            : null;
        $scan = $bill !== null
            ? ['user' => Auth::id(), 'path' => $bill->photo_path, 'hash' => $bill->photo_hash, 'draft' => []]
            : ($this->token !== '' ? $this->scan($this->token) : null);
        if ($scan === null) {
            $this->addError('scan', $this->billId > 0 ? __('That bill was already checked.') : __('That scan has expired. Take the photo again.'));

            return null;
        }

        if ($bill !== null && ! $this->originalReceived) {
            $this->addError('originalReceived', __('Save it only when the original paper bill has reached the office. Tick the box when you hold it.'));

            return null;
        }

        // Whose bill it is has to be said, even if the answer is "nobody's".
        if ($this->driver !== self::NO_DRIVER && $this->driverId() === null) {
            $this->addError('driver', __('Choose the driver these bills belong to, or choose "Office bill, no driver".'));

            return null;
        }

        // A driver who still holds petty cash: say whether this bill came out of it.
        $open = $this->openAdvances();
        $advance = null;
        if ($open->isNotEmpty()) {
            if ($this->advance === self::NO_ADVANCE) {
                $advance = null;
            } else {
                $advance = $open->firstWhere('id', (int) $this->advance);
                if ($advance === null) {
                    $this->addError('advance', __('Say whether this bill was paid from the cash this driver was given.'));

                    return null;
                }
            }
        }

        $this->validate([
            'date' => ['required', 'date'],
            'category' => ['required', 'in:' . implode(',', array_column(LimoExpense::categoryOptions(), 'value'))],
            'payee' => ['nullable', 'string', 'max:190'],
            'currency' => ['required', 'in:' . implode(',', array_keys(LimoExpense::BILL_CURRENCIES))],
            'exchange_rate' => ['required', 'numeric', 'gt:0', 'lt:1000'],
            'net_amount' => ['required', 'numeric', 'gt:0'],
            'vat_rate' => ['required', 'in:' . implode(',', LimoExpense::VAT_RATES)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'bill_no' => ['nullable', 'string', 'max:60'],
        ], [
            // An empty date box is on purpose: nothing is filled in for the person.
            'date.required' => __('Type the date from the paper: day, month and year.'),
        ], [
            'date' => __('Date'), 'category' => __('Category'), 'payee' => __('Paid to'),
            'net_amount' => __('Amount before VAT'), 'vat_rate' => __('VAT'), 'notes' => __('Notes'),
            'currency' => __('Currency'), 'exchange_rate' => __('Exchange rate'), 'bill_no' => __('Bill number'),
        ]);

        // A date that looks wrong (the year read a year back, the day and the
        // month swapped) is settled before anything is compared or saved.
        $dateProblem = BillDateCheck::problem($this->date);
        if ($dateProblem === BillDateCheck::FUTURE) {
            $this->addError('date', __('The date is after today. Correct it from the paper.'));

            return null;
        }
        if ($dateProblem === BillDateCheck::OLD && ! $this->dateConfirmed) {
            $this->addError('dateConfirmed', __('Check the date first: change it, or tick the box if the paper really says this date.'));

            return null;
        }

        // The same bill twice: the same photo or bill number is never saved
        // again; the same supplier, date and total needs a person's word.
        $matches = $this->duplicates($scan['hash']);
        if (ScannedBillDuplicates::blocks($matches)) {
            $this->addError('duplicate', __('This bill has already been scanned.'));

            return null;
        }
        if ($this->pileStop($matches) > 0) {
            $this->addError('duplicate', __('Not saved: this pile of his bills was entered before.'));

            return null;
        }
        if ($matches !== [] && ! $this->notDuplicate) {
            $this->addError('notDuplicate', __('A bill with the same date and total is already saved. Open it and compare. Tick the box only if this is a different bill.'));

            return null;
        }

        $expense = new LimoExpense();
        // This screen asked the petty-cash question itself.
        $expense->countOnPettyCash = false;
        $expense->fill([
            'date' => $this->date,
            'category' => $this->category,
            'payee' => trim($this->payee) !== '' ? trim($this->payee) : null,
            // Always BHD: the bill's amount at the rate shown on screen.
            'net_amount' => round((float) $this->net_amount * $this->rate(), 3),
            'vat_rate' => (int) $this->vat_rate,
            'notes' => trim($this->notes) !== '' ? trim($this->notes) : null,
            'driver_id' => $this->driverId(),
        ]);
        // From the server's own record of the upload, not from the page.
        $expense->setAttribute('bill_path', $scan['path']);
        // What tells this bill apart, so it is recognised if it comes again.
        ScannedBillDuplicates::stamp($expense, $scan['hash'], $this->bill_no);
        if ($this->currency !== 'BHD') {
            // What the paper said, kept beside the BHD figures.
            $expense->setAttribute('bill_currency', $this->currency);
            $expense->setAttribute('bill_amount', round((float) $this->net_amount, 3));
            $expense->setAttribute('bill_rate', $this->rate());
        }
        $expense->save();

        if ($bill !== null) {
            // Who holds the paper, for the VAT authority's year-end questions.
            $expense->forceFill([
                'original_received_at' => now(),
                'original_received_by' => (string) (Auth::user()->name ?? ''),
            ])->saveQuietly();

            $bill->forceFill([
                'status' => LimoDriverBill::STATUS_SAVED,
                'expense_id' => $expense->id,
                'handled_by_user_id' => Auth::id(),
                'handled_at' => now(),
            ])->save();
        } else {
            Cache::forget(ExpenseBillController::cacheKey($this->token));
            // Scanned in the office: whoever scanned it holds the paper.
            $expense->forceFill([
                'original_received_at' => now(),
                'original_received_by' => (string) (Auth::user()->name ?? ''),
            ])->saveQuietly();
        }

        if ($advance instanceof LimoPettyAdvance) {
            $this->countAgainst($advance, $expense);
        } elseif ($open->isNotEmpty()) {
            // Answered "not from his cash": remembered, so it is never swept onto it later.
            app(\Modules\Limousine\Services\PettyCash::class)->excludeExpense($expense, (string) (Auth::user()->name ?? ''));
        }

        $this->savedCount++;
        $this->savedTotal = round($this->savedTotal + (float) $expense->amount, 3);

        return $expense->refresh();
    }

    /**
     * Put the bill on the driver's petty-cash advance as one of his receipts,
     * pointing at the expense, so the cash he holds goes down now and settling
     * the advance does not write the expense a second time.
     */
    private function countAgainst(LimoPettyAdvance $advance, LimoExpense $expense): void
    {
        app(\Modules\Limousine\Services\PettyCash::class)->addExpenseAsReceipt($advance, $expense);
    }

    /**
     * The parked scan for a token, only if it belongs to the signed-in user.
     *
     * @return array{user: int|string|null, path: string, hash: string|null, draft: array<string, mixed>}|null
     */
    private function scan(string $token): ?array
    {
        if (preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return null;
        }

        $scan = Cache::get(ExpenseBillController::cacheKey($token));

        return is_array($scan) && ($scan['user'] ?? null) === Auth::id() && is_string($scan['path'] ?? null) && is_array($scan['draft'] ?? null)
            ? ['user' => $scan['user'], 'path' => $scan['path'], 'hash' => is_string($scan['hash'] ?? null) ? $scan['hash'] : null, 'draft' => $scan['draft']]
            : null;
    }

    /** The photo fingerprint of the bill on screen, from the server's own record. */
    private function currentHash(): ?string
    {
        if ($this->billId > 0) {
            $hash = LimoDriverBill::query()->whereKey($this->billId)->value('photo_hash');

            return is_string($hash) && $hash !== '' ? $hash : null;
        }

        return $this->token !== '' ? ($this->scan($this->token)['hash'] ?? null) : null;
    }

    /** What the boxes on screen add up to in BHD, VAT included, as the expense would save it. */
    private function bhdTotal(): float
    {
        $net = is_numeric($this->net_amount) ? round(max(0.0, (float) $this->net_amount) * $this->rate(), 3) : 0.0;
        $rate = in_array((int) $this->vat_rate, LimoExpense::VAT_RATES, true) ? (int) $this->vat_rate : 0;

        return round($net + round($net * $rate / 100, 3), 3);
    }

    /**
     * Saved expenses the bill on screen would be a second copy of.
     *
     * @return list<array{kind: string, expense: LimoExpense}>
     */
    private function duplicates(?string $hash): array
    {
        return app(ScannedBillDuplicates::class)->find($hash, $this->payee, $this->bill_no, $this->date, $this->bhdTotal(), null, $this->driverId());
    }

    /**
     * A pile entered again: how many bills saved for this driver today
     * already repeat older bills of his, when that is a pile and the bill on
     * screen is one more of them. Then a tick is not enough: only the owner
     * saves it. 0 when nothing stops this bill.
     *
     * @param  list<array{kind: string, expense: LimoExpense}>  $matches
     */
    private function pileStop(array $matches): int
    {
        $driverId = $this->driverId();
        $user = Auth::user();
        if ($driverId === null || $matches === [] || ! ScannedBillDuplicates::repeatsAnEarlierDay($matches)
            || ($user instanceof User && $user->isSuperAdmin())) {
            return 0;
        }
        $repeats = app(ScannedBillDuplicates::class)->repeatsToday($driverId);

        return $repeats >= ScannedBillDuplicates::PILE ? $repeats : 0;
    }

    /**
     * The date a draft carries, only when it is a real day (Y-m-d); otherwise
     * '' and the box stays empty for a person to fill.
     *
     * @param array<string, mixed> $draft
     */
    private static function readDate(array $draft): string
    {
        $date = is_string($draft['date'] ?? null) ? $draft['date'] : '';
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1) {
            return '';
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $date : '';
    }

    /** A date as a person reads it, with the year in full: 24 October 2025. */
    private static function dateWords(string $date): string
    {
        try {
            return $date !== '' ? Carbon::parse($date)->translatedFormat('j F Y') : '';
        } catch (\Throwable) {
            return $date;
        }
    }

    public function render(): View
    {
        $net = is_numeric($this->net_amount) ? max(0.0, (float) $this->net_amount) : 0.0;
        $rate = in_array((int) $this->vat_rate, LimoExpense::VAT_RATES, true) ? (int) $this->vat_rate : 0;

        // Already entered? Worked out from the boxes as they stand, so a
        // corrected supplier, number, date or amount updates the warning.
        $matches = ($this->token !== '' || $this->billId > 0) ? $this->duplicates($this->currentHash()) : [];
        $pile = $this->pileStop($matches);

        return view('limousine::expense-scan', [
            'duplicates' => array_map(static fn (array $m): array => self::savedLine($m['expense']) + [
                'reason' => ScannedBillDuplicates::reason($m['kind']),
            ], $matches),
            'duplicateBlocks' => ScannedBillDuplicates::blocks($matches) || $pile > 0,
            // A pile of his papers is being entered a second time: how many repeats were saved today.
            'duplicatePile' => $pile,
            'available' => BillScanner::isAvailable(),
            'drivers' => LimoDriver::query()->where('active', true)->orWhere('id', (int) $this->driver)->orderBy('name')->get(['id', 'name']),
            'driverChosen' => $this->driver === self::NO_DRIVER || $this->driverId() !== null,
            'openAdvances' => $this->openAdvances()->map(static fn (LimoPettyAdvance $a): array => [
                'id' => (int) $a->id,
                'reference' => (string) $a->reference,
                'date' => $a->date?->format('j-M') ?? '',
                'amount' => (float) $a->amount,
                'left' => round((float) $a->amount - $a->linesTotal(), 3),
            ])->all(),
            'driverName' => $this->driver === self::NO_DRIVER
                ? __('Office bill, no driver')
                : (string) (LimoDriver::query()->whereKey((int) $this->driver)->value('name') ?? ''),
            'reviewing' => $this->token !== '' || $this->billId > 0,
            // A date that looks wrong, and the dates the paper most likely says.
            'dateProblem' => ($this->token !== '' || $this->billId > 0) ? BillDateCheck::problem($this->date) : null,
            'dateWords' => self::dateWords($this->date),
            'dateFixes' => array_map(static fn (string $fix): array => ['date' => $fix, 'words' => self::dateWords($fix)], BillDateCheck::fixes($this->date)),
            // Once the date is typed, the note that the box was left empty has done its work.
            'checkLines' => array_values(array_filter($this->check, fn (string $line): bool => trim($this->date) === '' || ! BillScanner::isDateNote($line))),
            // The date box is empty: it has to be typed from the paper.
            'dateMissing' => ($this->token !== '' || $this->billId > 0) && trim($this->date) === '',
            'billPhoto' => $this->billId > 0 ? url('/app/limousine/expense/driver-bill/' . $this->billId . '/photo') : null,
            // The number this bill will get, to write on the paper.
            'nextReference' => $this->token !== '' ? LimoExpense::nextReference() : '',
            'categories' => LimoExpense::categoryOptions(),
            'vatOptions' => LimoExpense::vatOptions(),
            'currencies' => array_keys(LimoExpense::BILL_CURRENCIES),
            'foreign' => $this->knownCurrency($this->currency) !== 'BHD',
            'shownCurrency' => $this->knownCurrency($this->currency),
            // In the bill's currency…
            'vatAmount' => round($net * $rate / 100, 3),
            'total' => round($net + $net * $rate / 100, 3),
            // …and what will be saved, in BHD.
            'bhdNet' => $bhd = round($net * $this->rate(), 3),
            'bhdVat' => round($bhd * $rate / 100, 3),
            'bhdTotal' => round($bhd + round($bhd * $rate / 100, 3), 3),
        ]);
    }
}
