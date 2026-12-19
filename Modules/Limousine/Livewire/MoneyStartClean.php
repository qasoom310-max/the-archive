<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Views\ValueFormat;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Models\LimoStartCleanAnswer;
use Modules\Limousine\Services\MoneyPayer;
use Modules\Limousine\Support\MoneyOwed;
use Modules\Limousine\Support\StartClean;

/**
 * Start clean, done once: for each name the list shows as waiting, say what
 * is true today. "All paid", "Still waiting" an amount, or "Not sure, ask him
 * first". The answer is kept as money paid before the list started, with who
 * answered and when. Nothing is deleted or overwritten, and a name can be
 * answered again.
 *
 * For the owner and the accountant only, checked again in every action.
 */
#[Layout('components.layouts.app')]
#[Title('Start clean')]
final class MoneyStartClean extends Component
{
    /**
     * One name only ("driver:12"), when the page was opened from that name's
     * three-dots menu. Empty: every name in turn.
     */
    #[Locked]
    public string $who = '';

    /**
     * The name being asked. Chosen by the server when the page is drawn, so
     * the answer lands on the name that was on screen.
     */
    #[Locked]
    public string $current = '';

    /** all_paid | still_waiting | not_sure */
    public string $answer = '';

    public string $stillWaiting = '';

    /** What was just kept, said back in one line. */
    public string $message = '';

    public function mount(): void
    {
        $this->guard();

        $who = request()->query('who');
        if (is_string($who) && MoneyOwed::parseId($who) !== null) {
            $this->who = $who;
        }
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

    /** "Next name": keep the answer for the name on screen and move on. */
    public function save(MoneyPayer $payer): void
    {
        $user = $this->guard();
        $this->resetValidation();

        $parsed = MoneyOwed::parseId($this->current);
        if ($parsed === null) {
            return;
        }

        $amount = null;
        if ($this->answer === LimoStartCleanAnswer::STILL_WAITING) {
            $this->validate(
                ['stillWaiting' => ['required', 'numeric', 'gt:0', 'max:1000000']],
                [
                    'stillWaiting.required' => __('Type the amount still waiting. If nothing is waiting, choose "All paid".'),
                    'stillWaiting.numeric' => __('Type the amount still waiting. If nothing is waiting, choose "All paid".'),
                    'stillWaiting.gt' => __('Type the amount still waiting. If nothing is waiting, choose "All paid".'),
                ],
            );
            $amount = round((float) $this->stillWaiting, 3);
        }

        $row = $payer->answer($user, $parsed[0], $parsed[1], $this->answer, $amount);

        $this->message = match ($row->answer) {
            LimoStartCleanAnswer::ALL_PAID => __('Kept for :name: all paid.', ['name' => $row->payee_name]),
            LimoStartCleanAnswer::STILL_WAITING => __('Kept for :name: still waiting :amount.', ['name' => $row->payee_name, 'amount' => ValueFormat::money((float) $row->still_waiting)]),
            default => __('Kept for :name: not sure yet. This name is asked again later.', ['name' => $row->payee_name]),
        };
        $this->answer = '';
        $this->stillWaiting = '';
    }

    /** Take an answer back, so the name can be answered again. The old answer stays on file. */
    public function answerAgain(int $answerId): void
    {
        $user = $this->guard();

        $row = LimoStartCleanAnswer::query()->whereKey($answerId)->whereNull('withdrawn_at')->first();
        if (! $row instanceof LimoStartCleanAnswer) {
            return;
        }

        app(MoneyPayer::class)->withdrawAnswer($user, $row);

        $this->who = MoneyOwed::id($row->payee_kind, $row->payeeKey());
        $this->message = __('The old answer for :name is set aside. Answer again below.', ['name' => $row->payee_name]);
        $this->answer = '';
        $this->stillWaiting = '';
        $this->resetValidation();
    }

    /** Back from one name to every name in turn. */
    public function everyName(): void
    {
        $this->guard();
        $this->who = '';
        $this->message = '';
        $this->answer = '';
        $this->stillWaiting = '';
        $this->resetValidation();
    }

    public function render(): View
    {
        $this->guard();

        $money = app(MoneyOwed::class);
        $waiting = $money->waiting();
        $state = app(StartClean::class)->state($waiting);

        // The name to ask now, with its trips.
        $payee = null;
        $standing = null;
        if ($this->who !== '') {
            $parsed = MoneyOwed::parseId($this->who);
            if ($parsed !== null) {
                $payee = $money->find($parsed[0], $parsed[1]);
                $standing = $state['answers']->first(
                    fn (LimoStartCleanAnswer $a): bool => $a->isFinal() && MoneyOwed::id($a->payee_kind, $a->payeeKey()) === $this->who,
                );
            }
        } elseif ($state['pending'] !== []) {
            $first = $state['pending'][0];
            $payee = $money->find($first['kind'], $first['key']);
        }

        // An answered name is shown with its answer, not asked a second time.
        $this->current = $payee !== null && $standing === null ? $payee['id'] : '';

        return view('limousine::money-start-clean', [
            'payee' => $payee,
            'standing' => $standing,
            'state' => $state,
            'waitingTotal' => round((float) array_sum(array_column($waiting, 'amount')), 3),
            'single' => $this->who !== '',
        ]);
    }
}
