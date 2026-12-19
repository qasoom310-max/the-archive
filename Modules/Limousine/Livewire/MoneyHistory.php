<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Limousine\Support\MoneyOwed;
use Modules\Limousine\Support\PayeeHistory;
use Modules\Limousine\Support\PayList;

/**
 * The history of one name on Money to pay: what its trips came to, what was
 * paid and what is still owed, then its trips day by day for a period and
 * every payment made to it, on whichever page the payment was recorded.
 *
 * Nothing is changed here: paying is done on the Pay page, cancelling on
 * Money to pay. For the owner and the accountant only, checked in every
 * action.
 */
#[Layout('components.layouts.app')]
#[Title('History')]
final class MoneyHistory extends Component
{
    /** Whose history. Read from the address when the page opens, never changed by the browser after that. */
    #[Locked]
    public string $kind = '';

    #[Locked]
    public string $key = '';

    /** Y-m. Empty with no From/To: the page chooses the period itself. */
    #[Url(except: '')]
    public string $month = '';

    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    public function mount(): void
    {
        $this->guard();

        // ?who=driver:12 — a company's key is free text, so it travels in the
        // query string, not in the path.
        $who = request()->query('who');
        $parsed = is_string($who) ? MoneyOwed::parseId($who) : null;
        if ($parsed === null) {
            abort(404);
        }

        [$this->kind, $this->key] = $parsed;
    }

    /** The owner and the accountant, nobody else. */
    private function guard(): User
    {
        $user = Auth::user();
        if (! $user instanceof User || ! $user->canConfirmPayments()) {
            abort(403);
        }

        return $user;
    }

    /** Typed dates take over from a picked month. */
    public function updatedFrom(): void
    {
        $this->guard();
        $this->month = '';
    }

    public function updatedTo(): void
    {
        $this->guard();
        $this->month = '';
    }

    /**
     * One month back or forward: from the month of the typed dates, else
     * from the picked month, else (the page's own choice) from this month.
     */
    public function shiftMonth(int $by): void
    {
        $this->guard();

        $by = max(-1, min(1, $by));
        $base = ($this->date($this->from) ?? $this->date($this->to))?->startOfMonth() ?? $this->pickedMonth() ?? Carbon::now()->startOfMonth();
        $this->month = $base->addMonthsNoOverflow($by)->format('Y-m');
        $this->from = '';
        $this->to = '';
    }

    /** Back to the page's own choice: everything still waiting, up to the end of this month. */
    public function showWaiting(): void
    {
        $this->guard();

        $this->month = '';
        $this->from = '';
        $this->to = '';
    }

    public function render(): View
    {
        $this->guard();

        [$from, $to] = $this->window();
        $history = app(PayeeHistory::class)->of($this->kind, $this->key, $from, $to);

        return view('limousine::money-history', [
            'history' => $history,
            // The page chose the period itself (nothing typed, no month picked).
            'chosen' => $from === null,
            'isMonth' => $from !== null && $this->from === '' && $this->to === '',
            // A name the owner asked to wait with on Monday's pay list is not offered Pay.
            'refusal' => $history !== null && PayList::tablesReady() ? PayList::refusal($this->kind, $this->key) : null,
        ]);
    }

    /**
     * The typed From/To when either is set, else the picked month, else
     * nothing: the history then chooses the period itself.
     *
     * @return array{0: Carbon|null, 1: Carbon|null}
     */
    private function window(): array
    {
        $from = $this->date($this->from);
        $to = $this->date($this->to);

        if ($from === null && $to === null) {
            $month = $this->pickedMonth();

            return $month === null ? [null, null] : [$month, $month->copy()->endOfMonth()];
        }

        $from ??= ($to ?? Carbon::now())->copy()->startOfMonth();
        $to ??= Carbon::now();
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        return [$from->copy()->startOfDay(), $to->copy()->endOfDay()];
    }

    /** The first day of the picked month; null when none is picked, or it is not a real month. */
    private function pickedMonth(): ?Carbon
    {
        if (preg_match('/^(2\d{3})-(0[1-9]|1[0-2])$/', $this->month, $m) !== 1) {
            return null;
        }

        return Carbon::create((int) $m[1], (int) $m[2], 1)?->startOfDay();
    }

    /** A typed day; null when it is empty or not a real date (the address can carry anything). */
    private function date(string $value): ?Carbon
    {
        if (preg_match('/^(2\d{3})-(\d{2})-(\d{2})$/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return Carbon::create((int) $m[1], (int) $m[2], (int) $m[3])?->startOfDay();
    }
}
