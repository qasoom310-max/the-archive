<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Views\ValueFormat;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Http\Controllers\PaymentProofController;
use Modules\Limousine\Models\LimoPayApproval;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Services\MoneyPayer;
use Modules\Limousine\Support\MoneyOwed;
use Modules\Limousine\Support\PayList;

/**
 * Pay one name from the Money to pay list: tick the trips being paid (all
 * ticked to begin with), say how and when, add the photo or file of the
 * transfer, save. The total follows the ticks; an unticked trip stays on the
 * list. There is no saving without the proof.
 *
 * For the owner and the accountant only, checked again in every action. The
 * amounts are worked out on the server from the trips as they stand when
 * Save is pressed.
 */
#[Layout('components.layouts.app')]
#[Title('Pay')]
final class MoneyPay extends Component
{
    /** Who is being paid. Read from the address when the page opens, never changed by the browser after that. */
    #[Locked]
    public string $kind = '';

    #[Locked]
    public string $key = '';

    /**
     * The lines being paid: line id ("t12", "rest") => ticked.
     *
     * @var array<string, bool>
     */
    public array $ticked = [];

    public string $method = 'transfer';

    public string $paidOn = '';

    public string $note = '';

    /** The uploaded proof, parked on the server under this token. */
    #[Locked]
    public string $proofToken = '';

    #[Locked]
    public string $proofName = '';

    /** The total last shown, in thousandths: saving another amount is refused. */
    #[Locked]
    public int $seenFils = 0;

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
        $this->paidOn = Carbon::today()->toDateString();

        // Everything waiting is ticked to begin with. Once the owner has said
        // yes on Monday's pay list, only what that yes covers is: a trip that
        // came after it is left for the next list, unless it is ticked here.
        $covered = $this->yes()['lines'] ?? [];
        foreach (app(MoneyOwed::class)->find($this->kind, $this->key)['lines'] ?? [] as $line) {
            $this->ticked[$line['id']] = $covered === [] || isset($covered[$line['id']]);
        }
    }

    /**
     * What the owner's yes on Monday's pay list covers for this name: the
     * amount, the day, and each line with how much of it. Null: no yes stands.
     *
     * @return array{amount: float, at: Carbon|null, in_parts: bool, lines: array<string, float>}|null
     */
    private function yes(): ?array
    {
        if (! PayList::tablesReady()) {
            return null;
        }

        $part = app(PayList::class)->part($this->kind, $this->key, PayList::APPROVED);
        if ($part === null) {
            return null;
        }

        $lines = [];
        foreach ($part['lines'] as $line) {
            $lines[$line['id']] = $line['amount'];
        }

        return [
            'amount' => $part['amount'],
            'at' => $part['yes_at'],
            // The yes came on more than one day: the day shown is the first one.
            'in_parts' => $part['yes_at'] !== null && $part['yes_last'] !== null && ! $part['yes_at']->isSameDay($part['yes_last']),
            'lines' => $lines,
        ];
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

    /** The upload finished: keep its token. The file itself never passes through the browser's hands again. */
    public function attachProof(string $token): void
    {
        $user = $this->guard();

        $held = PaymentProofController::parked($token, (int) $user->id);
        if ($held === null) {
            $this->addError('proof', __('The file did not arrive. Add it again.'));

            return;
        }

        // A proof that is replaced before saving belongs to no payment.
        if ($this->proofToken !== '' && $this->proofToken !== $token) {
            PaymentProofController::discard($this->proofToken, (int) $user->id);
        }

        $this->proofToken = $token;
        $this->proofName = $held['name'] !== '' ? $held['name'] : __('File added');
        $this->resetValidation('proof');
    }

    public function removeProof(): void
    {
        $user = $this->guard();

        if ($this->proofToken !== '') {
            PaymentProofController::discard($this->proofToken, (int) $user->id);
        }
        $this->proofToken = '';
        $this->proofName = '';
    }

    public function save(MoneyPayer $payer): void
    {
        $user = $this->guard();
        $this->resetValidation();

        $proof = $this->proofToken !== '' ? PaymentProofController::parked($this->proofToken, (int) $user->id) : null;
        if ($proof === null) {
            $this->proofToken = '';
            $this->proofName = '';
            $this->addError('proof', __('Add a photo or file of the transfer first. No proof, no payment.'));

            return;
        }

        $this->validate([
            'method' => ['required', 'in:' . implode(',', LimoPayout::METHODS)],
            'paidOn' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'method.required' => __('Choose how it was paid.'),
            'method.in' => __('Choose how it was paid.'),
            'paidOn.required' => __('Choose the day it was paid.'),
            'paidOn.date_format' => __('Choose the day it was paid.'),
            'paidOn.before_or_equal' => __('A payment cannot be dated in the future.'),
        ]);

        $payout = $payer->pay($user, $this->kind, $this->key, $this->tickedIds(), $this->seenFils, [
            'method' => $this->method,
            'paid_on' => $this->paidOn,
            'proof_path' => $proof['path'],
            'proof_name' => $proof['name'],
            'proof_mime' => $proof['mime'],
            'note' => $this->note,
        ]);

        // The file now belongs to the payment; the parked token is spent.
        Cache::forget(PaymentProofController::cacheKey($this->proofToken));

        session()->flash('toast', __('Payment :reference saved: :amount to :name.', [
            'reference' => (string) $payout->reference,
            'amount' => ValueFormat::money($payout->amount),
            'name' => $payout->payee_name,
        ]));
        $this->redirect(url('/app/limousine/money_to_pay'), navigate: true);
    }

    /**
     * @return list<string>
     */
    private function tickedIds(): array
    {
        $ids = [];
        foreach ($this->ticked as $id => $on) {
            if ($on === true && is_string($id) && preg_match('/^(t\d+|' . MoneyOwed::REST . ')$/', $id) === 1) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function render(): View
    {
        $this->guard();

        $payee = app(MoneyOwed::class)->find($this->kind, $this->key);

        // A line that is no longer waiting (paid a moment ago from another
        // window) cannot stay ticked: it would be refused at every Save.
        $open = [];
        foreach ($payee['lines'] ?? [] as $line) {
            $open[$line['id']] = true;
        }
        $this->ticked = array_intersect_key($this->ticked, $open);

        $ticked = array_flip($this->tickedIds());
        $total = 0;
        $count = 0;
        foreach ($payee['lines'] ?? [] as $line) {
            if (isset($ticked[$line['id']])) {
                $total += MoneyOwed::fils($line['amount']);
                $count++;
            }
        }
        $this->seenFils = $total;

        $yes = $this->yes();

        return view('limousine::money-pay', [
            'payee' => $payee,
            'total' => MoneyOwed::bd($total),
            'count' => $count,
            'methods' => LimoPayout::METHODS,
            // Monday's pay list: the wait the owner asked for (no payment
            // while it stands), and what his yes covers.
            'wait' => PayList::waitFor($this->kind, $this->key),
            'yes' => $yes,
            // Said only once the pay list is in use: before the first yes
            // ever, "no yes yet" would be on every name and mean nothing.
            'noYesYet' => $yes === null && PayList::tablesReady() && LimoPayApproval::query()->exists(),
        ]);
    }
}
