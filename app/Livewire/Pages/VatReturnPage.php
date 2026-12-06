<?php

declare(strict_types=1);

namespace App\Livewire\Pages;

use App\Erp\Vat\VatReturn;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The quarterly VAT return for the accountant: the company's figures on the
 * lines of the Bahrain NBR return form, read-only, in BHD, with what needs a
 * look before filing. Corrections (16) and the credit carried forward (17)
 * are typed here only to work out the net VAT due (18); nothing is saved.
 */
#[Layout('components.layouts.app')]
#[Title('VAT return')]
final class VatReturnPage extends Component
{
    #[Url]
    public int $year = 0;

    #[Url]
    public int $quarter = 0;

    /** Line 16, typed by the accountant (own errors under BHD 5,000). */
    public string $corrections = '';

    /** Line 17, typed by the accountant. */
    public string $carriedForward = '';

    /** The return line or attention group whose documents are open. */
    public string $open = '';

    private function guard(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->seesReportPage('vat_return'), 403);
    }

    public function mount(): void
    {
        $this->guard();
        request()->attributes->set('breadcrumb_terminal_label', __('VAT return'));
        [$this->year, $this->quarter] = self::clamp($this->year, $this->quarter);
    }

    public function setQuarter(int $year, int $quarter): void
    {
        $this->guard();
        [$this->year, $this->quarter] = self::clamp($year, $quarter);
        $this->open = '';
    }

    public function toggle(string $key): void
    {
        $this->guard();
        $this->open = $this->open === $key ? '' : mb_substr($key, 0, 64);
    }

    /**
     * A quarter nobody could mean becomes the one today falls in.
     *
     * @return array{0: int, 1: int}
     */
    public static function clamp(int $year, int $quarter): array
    {
        $now = VatReturn::current();

        return $year >= 2020 && $year <= $now->year + 1 && $quarter >= 1 && $quarter <= 4
            ? [$year, $quarter]
            : [$now->year, $now->quarter];
    }

    /** A typed amount, or 0 when blank or not a number. */
    public static function amount(string $value): float
    {
        $value = trim(str_replace(',', '', $value));

        return is_numeric($value) ? round((float) $value, 3) : 0.0;
    }

    public function render(): View
    {
        $this->guard();
        [$year, $quarter] = self::clamp($this->year, $this->quarter);
        $return = new VatReturn($year, $quarter);
        $report = $return->report();
        $corrections = self::amount($this->corrections);
        $carried = self::amount($this->carriedForward);

        return view('livewire.pages.vat-return', [
            'return' => $return,
            'report' => $report,
            'shownYear' => $year,
            'shownQuarter' => $quarter,
            'years' => range(2022, VatReturn::current()->year),
            'correctionsValue' => $corrections,
            'carriedValue' => $carried,
            'netDue' => VatReturn::netDue($report['totals']['vat_due'], $corrections, $carried),
            'correctionsTooBig' => abs($corrections) >= 5000,
        ]);
    }
}
