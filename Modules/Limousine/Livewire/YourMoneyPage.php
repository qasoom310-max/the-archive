<?php

declare(strict_types=1);

namespace Modules\Limousine\Livewire;

use App\Erp\Views\ValueFormat;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Limousine\Services\PayListWriter;
use Modules\Limousine\Services\YourMoneyWriter;
use Modules\Limousine\Support\KeptLastWeek;
use Modules\Limousine\Support\MoneyOwed;
use Modules\Limousine\Support\YourMoney;

/**
 * Your money: what the owner may take out of the business today. One figure
 * ("Yours to spend today"), the five lines it is made of, and what is missing
 * while there is no figure yet. "May I spend ...?" answers for one amount and
 * saves nothing. Under it, the second answer: "The business kept last week".
 *
 * For the owner only, checked again in every action. The bank amount and the
 * safety money are typed here; everything else is read from the pages that
 * own it.
 */
#[Layout('components.layouts.app')]
#[Title('Your money')]
final class YourMoneyPage extends Component
{
    public bool $typingBank = false;

    public string $bankAmount = '';

    public bool $settingSafety = false;

    public string $safetyAmount = '';

    public string $askAmount = '';

    /** The amount asked about, in thousandths of a dinar, once it was read as a number. */
    #[Locked]
    public ?int $asked = null;

    /** What was just kept, said back in one line. */
    public string $message = '';

    public function mount(): void
    {
        $this->owner();

        // A deploy copies the code before it adds the tables.
        abort_unless(YourMoney::tablesReady(), 404);
    }

    /** The owner, nobody else. */
    private function owner(): User
    {
        $user = Auth::user();
        if (! $user instanceof User || ! $user->isSuperAdmin()) {
            abort(403);
        }

        return $user;
    }

    public function openBank(): void
    {
        $this->owner();
        $this->typingBank = true;
        $this->bankAmount = '';
        $this->message = '';
        $this->resetValidation();
    }

    public function closeBank(): void
    {
        $this->owner();
        $this->typingBank = false;
        $this->bankAmount = '';
        $this->resetValidation();
    }

    public function saveBank(PayListWriter $writer): void
    {
        $user = $this->owner();
        $this->resetValidation();

        $row = $writer->typeBank($user, $this->bankAmount);

        $this->typingBank = false;
        $this->bankAmount = '';
        $this->message = __('Bank amount kept: :amount.', ['amount' => ValueFormat::money($row->amount)]);
    }

    public function openSafety(): void
    {
        $this->owner();
        $this->settingSafety = true;
        $this->safetyAmount = '';
        $this->message = '';
        $this->resetValidation();
    }

    public function closeSafety(): void
    {
        $this->owner();
        $this->settingSafety = false;
        $this->safetyAmount = '';
        $this->resetValidation();
    }

    public function saveSafety(YourMoneyWriter $writer): void
    {
        $user = $this->owner();
        $this->resetValidation();

        $row = $writer->setSafety($user, $this->safetyAmount);

        $this->settingSafety = false;
        $this->safetyAmount = '';
        $this->message = __('Safety money kept: :amount.', ['amount' => ValueFormat::money($row->amount)]);
    }

    public function clearAsk(): void
    {
        $this->owner();
        $this->askAmount = '';
        $this->asked = null;
        $this->resetValidation();
    }

    /** "May I spend this?": the amount is read here, the answer is worked out on every draw. */
    public function ask(): void
    {
        $this->owner();
        $this->resetValidation();
        $this->asked = null;

        $amount = PayListWriter::amount($this->askAmount);
        if ($amount === null || $amount <= 0 || $amount > YourMoney::MAX_SAFETY) {
            throw ValidationException::withMessages(['askAmount' => __('Type the amount in numbers only, like 300 or 300.500.')]);
        }

        $this->asked = MoneyOwed::fils($amount);
    }

    public function render(): View
    {
        $this->owner();

        $picture = app(YourMoney::class)->picture();

        return view('limousine::your-money', [
            'picture' => $picture,
            // Against the page as it stands now, never a figure carried from the browser.
            'answer' => $this->asked !== null ? YourMoney::maySpend($picture, $this->asked) : null,
            'kept' => app(KeptLastWeek::class)->read(),
        ]);
    }
}
