<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Services\MoneyPayer;
use Modules\Limousine\Support\MoneyOwed;
use Modules\Limousine\Support\PayList;
use Modules\Limousine\Support\StartClean;
use Modules\Limousine\Support\YourMoney;

/**
 * Money to pay: one line for every name waiting for money from us (outside
 * drivers, other companies, people who brought a job), the one waiting
 * longest first. Trips that name someone but have no amount sit apart, as
 * "cannot be paid yet". A second tab lists every payment made, cancelled ones
 * included. A third lists every name the list knows, owed something or not,
 * with the way into its history. Each tab can be narrowed to one section:
 * Commissions, Drivers or Companies.
 *
 * For the owner and the accountant only. That is checked again in every
 * action, not only when the page opens.
 */
#[Layout('components.layouts.app')]
#[Title('Money to pay')]
final class MoneyToPay extends Component
{
    use WithPagination;

    /** The kinds the list can be narrowed to. */
    public const SHOW = ['all', LimoPayout::PAYEE_COMPANY, LimoPayout::PAYEE_DRIVER, LimoPayout::PAYEE_AGENT];

    #[Url(except: 'all')]
    public string $show = 'all';

    /** The tabs of the page. */
    public const TABS = ['waiting', 'paid', 'names'];

    /** waiting | paid | names */
    #[Url(except: 'waiting')]
    public string $tab = 'waiting';

    /** The name whose trips are open ("driver:12"). Set by the server after checking it. */
    #[Locked]
    public string $tripsOf = '';

    /** Whether the open trips are the ones with no amount. */
    #[Locked]
    public bool $tripsBlocked = false;

    /** The payment whose trips are open. */
    #[Locked]
    public ?int $payoutId = null;

    #[Locked]
    public ?int $cancellingId = null;

    public string $cancelReason = '';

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

        return $user;
    }

    public function setShow(string $show): void
    {
        $this->guard();
        $this->show = in_array($show, self::SHOW, true) ? $show : 'all';
        // "Payments made" is in pages: another section starts at its first page.
        $this->resetPage();
    }

    public function setTab(string $tab): void
    {
        $this->guard();
        $this->tab = in_array($tab, self::TABS, true) ? $tab : 'waiting';
        $this->resetPage();
    }

    public function showTrips(string $id, bool $blocked = false): void
    {
        $this->guard();

        if (MoneyOwed::parseId($id) === null) {
            return;
        }

        $this->tripsOf = $id;
        $this->tripsBlocked = $blocked;
    }

    public function closeTrips(): void
    {
        $this->guard();
        $this->tripsOf = '';
        $this->tripsBlocked = false;
    }

    public function showPayout(int $id): void
    {
        $this->guard();
        $this->payoutId = LimoPayout::query()->whereKey($id)->exists() ? $id : null;
    }

    public function closePayout(): void
    {
        $this->guard();
        $this->payoutId = null;
    }

    /** Cancelling a payment is the owner's, as on Driver payments. */
    public function openCancel(int $id): void
    {
        $user = $this->guard();
        abort_unless($user->isSuperAdmin(), 403);

        $this->cancellingId = $id;
        $this->cancelReason = '';
        $this->resetValidation();
    }

    public function closeCancel(): void
    {
        $this->guard();
        $this->cancellingId = null;
    }

    /** A wrong payment is cancelled with a reason and stays in the list, crossed out. */
    public function confirmCancel(MoneyPayer $payer): void
    {
        $user = $this->guard();
        abort_unless($user->isSuperAdmin(), 403);

        $payout = $this->cancellingId !== null ? LimoPayout::query()->find($this->cancellingId) : null;
        if (! $payout instanceof LimoPayout || $payout->isCancelled()) {
            $this->cancellingId = null;

            return;
        }

        $this->validate(['cancelReason' => ['required', 'string', 'max:500']], ['cancelReason.required' => __('Say why the payment is cancelled.')]);

        $payer->cancel($user, $payout, $this->cancelReason);
        $this->cancellingId = null;
        session()->flash('toast', __('Payment :reference cancelled. Its trips are waiting again.', ['reference' => (string) $payout->reference]));
    }

    public function render(): View
    {
        $user = $this->guard();
        $money = app(MoneyOwed::class);

        // Both travel in the address, and the screen reads them straight
        // from the page: a value typed there that the page does not offer is
        // put right here, before anything is drawn from it.
        $show = $this->show = in_array($this->show, self::SHOW, true) ? $this->show : 'all';
        $tab = $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'waiting';

        $waiting = $money->waiting();
        $blocked = $money->blocked();

        $counts = ['all' => count($waiting)];
        foreach (LimoPayout::PAYEE_KINDS as $kind) {
            $counts[$kind] = count(array_filter($waiting, static fn (array $row): bool => $row['kind'] === $kind));
        }

        $narrow = static fn (array $rows): array => $show === 'all'
            ? $rows
            : array_values(array_filter($rows, static fn (array $row): bool => $row['kind'] === $show));

        // "Payments made", narrowed to the same section. There the figure on
        // each section is how many payments it lists, cancelled ones included.
        $payments = null;
        if ($tab === 'paid') {
            $made = LimoPayout::query()->toBase()
                ->selectRaw('payee_kind, count(*) as made')
                ->groupBy('payee_kind')
                ->pluck('made', 'payee_kind');
            $counts = ['all' => 0];
            foreach (LimoPayout::PAYEE_KINDS as $kind) {
                $counts[$kind] = (int) ($made[$kind] ?? 0);
                $counts['all'] += $counts[$kind];
            }

            $payments = LimoPayout::query()
                ->with(['recordedBy:id,name', 'cancelledBy:id,name'])
                ->withCount('trips')
                ->when($show !== 'all', static fn (Builder $query): Builder => $query->where('payee_kind', $show))
                ->orderByDesc('id')
                ->paginate(25);
        }

        // The trips panel: worked out again here, never carried from the browser.
        $trips = null;
        $parsed = $this->tripsOf !== '' ? MoneyOwed::parseId($this->tripsOf) : null;
        if ($parsed !== null) {
            if ($this->tripsBlocked) {
                foreach ($money->blocked(null, true) as $row) {
                    if ($row['id'] === $this->tripsOf) {
                        $trips = $row;
                        break;
                    }
                }
            } else {
                $trips = $money->find($parsed[0], $parsed[1]);
            }
        }

        $startClean = app(StartClean::class)->state($waiting);

        // "Start clean for this name" is offered only where it leads
        // somewhere: a name still to be asked, or one whose answer stands
        // and can be read there. A name owed only for trips after the list
        // started has nothing to answer.
        $cleanable = [];
        foreach ($startClean['pending'] as $pending) {
            $cleanable[$pending['id']] = true;
        }
        foreach ($startClean['answers'] as $answer) {
            if ($answer->isFinal()) {
                $cleanable[MoneyOwed::id($answer->payee_kind, $answer->payeeKey())] = true;
            }
        }

        // What Monday's pay list decided about each name: the owner's yes
        // (and for how much), or "wait until a day". Read from the same
        // list, so the two pages cannot disagree.
        $payListReady = PayList::tablesReady();
        $marks = [];
        if ($payListReady) {
            $picture = app(PayList::class)->picture(null, $waiting);
            foreach ($picture['approved'] as $row) {
                $marks[$row['id']] = [
                    'yes_at' => $row['yes_at'],
                    'in_parts' => $row['yes_at'] !== null && $row['yes_last'] !== null && ! $row['yes_at']->isSameDay($row['yes_last']),
                    'yes' => $row['amount'],
                    'until' => null,
                ];
            }
            foreach ($picture['held'] as $row) {
                $marks[$row['id']] = ['yes_at' => null, 'in_parts' => false, 'yes' => 0.0, 'until' => $row['wait']['until'] ?? null];
            }
        }

        $rows = $narrow($waiting);

        // "All names": everybody the list knows, owed something or not. There
        // the figure on each section is how many names it holds.
        $everyone = null;
        if ($tab === 'names') {
            $all = $money->names();
            $counts = ['all' => count($all)];
            foreach (LimoPayout::PAYEE_KINDS as $kind) {
                $counts[$kind] = count(array_filter($all, static fn (array $row): bool => $row['kind'] === $kind));
            }
            $everyone = $narrow($all);
        }

        return view('limousine::money-to-pay', [
            'payListReady' => $payListReady,
            // The owner's own page; nobody else is shown the way in.
            'yourMoneyReady' => $user->isSuperAdmin() && YourMoney::tablesReady(),
            'marks' => $marks,
            'show' => $show,
            'tab' => $tab,
            'rows' => $rows,
            'blocked' => $narrow($blocked),
            'counts' => $counts,
            'total' => round((float) array_sum(array_column($waiting, 'amount')), 3),
            'names' => count($waiting),
            // What the chosen section alone is waiting for. The headline above stays the whole figure.
            'sectionTotal' => round((float) array_sum(array_column($rows, 'amount')), 3),
            'trips' => $trips,
            'payments' => $payments,
            'everyone' => $everyone,
            'payout' => $this->payoutId !== null ? LimoPayout::query()->with(['trips.leg:id,legable_id,reference'])->find($this->payoutId) : null,
            'cancelling' => $this->cancellingId !== null ? LimoPayout::query()->find($this->cancellingId) : null,
            'isOwner' => $user->isSuperAdmin(),
            'startCleanLeft' => count($startClean['pending']),
            'cleanable' => $cleanable,
            'startCleanStarted' => $startClean['started'] !== null,
        ]);
    }
}
