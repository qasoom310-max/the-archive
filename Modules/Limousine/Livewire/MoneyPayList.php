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
use Modules\Limousine\Services\PayListWriter;
use Modules\Limousine\Support\MoneyOwed;
use Modules\Limousine\Support\PayList;

/**
 * Monday's pay list: once a week the owner reads three figures (in the bank
 * today, to pay, left after paying) and gives one yes to the names waiting.
 * After the yes the accountant pays each name from here, with its proof.
 *
 * The owner can hold one name back with "Wait until a day" and a reason.
 * The bank amount is typed by the owner or the accountant; the system does
 * not see the bank.
 *
 * For the owner and the accountant only, checked again in every action. The
 * yes and the wait are the owner's alone.
 */
#[Layout('components.layouts.app')]
#[Title("Monday's pay list")]
final class MoneyPayList extends Component
{
    /** The mark of the list this page last showed as waiting for the yes: a yes to any other list is refused. */
    #[Locked]
    public string $seen = '';

    public bool $typingBank = false;

    public string $bankAmount = '';

    /** The name being asked to wait ("driver:12"). Set by the server after checking it. */
    #[Locked]
    public string $waitFor = '';

    public string $waitUntil = '';

    public string $waitReason = '';

    /** The name whose trips are open, and the group it was opened from. */
    #[Locked]
    public string $tripsOf = '';

    #[Locked]
    public string $tripsGroup = '';

    /** What was just kept, said back in one line. */
    public string $message = '';

    public function mount(): void
    {
        $this->guard();

        // A deploy copies the code before it adds the tables.
        abort_unless(PayList::tablesReady(), 404);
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

    /** The yes and the wait are the owner's. */
    private function owner(): User
    {
        $user = $this->guard();
        abort_unless($user->isSuperAdmin(), 403);

        return $user;
    }

    public function openBank(): void
    {
        $this->guard();
        $this->typingBank = true;
        $this->bankAmount = '';
        $this->message = '';
        $this->resetValidation();
    }

    public function closeBank(): void
    {
        $this->guard();
        $this->typingBank = false;
        $this->bankAmount = '';
        $this->resetValidation();
    }

    public function saveBank(PayListWriter $writer): void
    {
        $user = $this->guard();
        $this->resetValidation();

        $row = $writer->typeBank($user, $this->bankAmount);

        $this->typingBank = false;
        $this->bankAmount = '';
        $this->message = __('Bank amount kept: :amount.', ['amount' => ValueFormat::money($row->amount)]);
    }

    public function sayYes(PayListWriter $writer): void
    {
        $user = $this->owner();
        $this->resetValidation();

        $approval = $writer->sayYes($user, $this->seen);

        $this->message = $approval->names === 1
            ? __('Yes kept for 1 name, :amount. The accountant can pay it now.', ['amount' => ValueFormat::money($approval->total)])
            : __('Yes kept for :count names, :amount. The accountant can pay them now.', ['count' => $approval->names, 'amount' => ValueFormat::money($approval->total)]);
    }

    public function openWait(string $id): void
    {
        $this->owner();

        if (MoneyOwed::parseId($id) === null) {
            return;
        }

        $this->waitFor = $id;
        $this->waitUntil = '';
        $this->waitReason = '';
        $this->message = '';
        $this->resetValidation();
    }

    public function closeWait(): void
    {
        $this->guard();
        $this->waitFor = '';
        $this->waitUntil = '';
        $this->waitReason = '';
        $this->resetValidation();
    }

    public function saveWait(PayListWriter $writer): void
    {
        $user = $this->owner();
        $this->resetValidation();

        $parsed = MoneyOwed::parseId($this->waitFor);
        if ($parsed === null) {
            $this->waitFor = '';

            return;
        }

        $wait = $writer->wait($user, $parsed[0], $parsed[1], $this->waitUntil, $this->waitReason);

        $this->waitFor = '';
        $this->waitUntil = '';
        $this->waitReason = '';
        $this->message = __(':name waits until :day.', ['name' => $wait->payee_name, 'day' => $wait->until->translatedFormat('D j M')]);
    }

    public function stopWaiting(int $waitId, PayListWriter $writer): void
    {
        $user = $this->owner();

        $wait = $writer->stopWaiting($user, $waitId);
        $this->message = $wait !== null
            ? __(':name is back on the list, waiting for your yes.', ['name' => $wait->payee_name])
            : '';
    }

    public function showTrips(string $id, string $group): void
    {
        $this->guard();

        if (MoneyOwed::parseId($id) === null || ! in_array($group, PayList::GROUPS, true)) {
            return;
        }

        $this->tripsOf = $id;
        $this->tripsGroup = $group;
    }

    public function closeTrips(): void
    {
        $this->guard();
        $this->tripsOf = '';
        $this->tripsGroup = '';
    }

    public function render(): View
    {
        $user = $this->guard();
        $list = app(PayList::class);

        $picture = $list->picture();

        // The yes lands on what is on screen now, nothing else.
        $this->seen = $picture['to_pay_mark'];

        // The trips panel and the wait form: worked out again here, never carried from the browser.
        $trips = null;
        $parsed = $this->tripsOf !== '' ? MoneyOwed::parseId($this->tripsOf) : null;
        if ($parsed !== null) {
            $trips = $list->part($parsed[0], $parsed[1], $this->tripsGroup);
        }

        $waitRow = null;
        if ($this->waitFor !== '') {
            foreach ([...$picture['to_pay'], ...$picture['approved']] as $row) {
                if ($row['id'] === $this->waitFor) {
                    $waitRow = $row;
                    break;
                }
            }
            if ($waitRow === null) {
                // Paid or held a moment ago from another window: nothing left to ask about.
                $this->waitFor = '';
            }
        }

        return view('limousine::money-pay-list', [
            'picture' => $picture,
            'isOwner' => $user->isSuperAdmin(),
            'trips' => $trips,
            'waitRow' => $waitRow,
            // Said back in words, so a slip of the finger is seen before saving.
            'waitDay' => $waitRow !== null ? PayListWriter::day($this->waitUntil)?->translatedFormat('l j F') : null,
        ]);
    }
}
