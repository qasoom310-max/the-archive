<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Erp\Money\Currencies;
use App\Erp\Money\DisplayCurrency;
use App\Erp\Money\ExchangeRateService;
use App\Erp\Money\ExchangeRateUnavailable;
use Livewire\Attributes\Url;

/**
 * A "Currency" picker beside a list's downloads: every download link on the
 * screen (CSV, Excel, PDF, Print and each row's own document) then carries
 * `currency=XXX`, and {@see \App\Http\Middleware\ConvertDocumentCurrency}
 * prints its amounts in that currency. The screen itself never converts.
 *
 * Blank means the database's own currency, which is what every link does
 * without the picker.
 */
trait PicksDocumentCurrency
{
    #[Url(as: 'currency', except: '')]
    public string $currency = '';

    public function updatedCurrency(): void
    {
        $code = strtoupper(trim($this->currency));
        $this->currency = DisplayCurrency::offered($code) ? $code : '';
    }

    /**
     * What a download link appends: '' for the database's own currency, else
     * "?currency=SAR" (or "&currency=SAR" after an existing query).
     */
    public function currencyQuery(string $glue = '?'): string
    {
        return $this->pickedCurrency() === '' ? '' : $glue . 'currency=' . $this->pickedCurrency();
    }

    /**
     * For the picker: the choices, and the rate a download would use now, so
     * nobody is surprised by the figures in the file.
     *
     * @return array{options: array<string, string>, base: string, rate: string|null, unavailable: bool}
     */
    public function documentCurrencyView(): array
    {
        $rate = null;
        $unavailable = false;

        if ($this->pickedCurrency() !== '') {
            try {
                $rate = DisplayCurrency::for($this->pickedCurrency(), app(ExchangeRateService::class))?->rateLabel();
            } catch (ExchangeRateUnavailable) {
                $unavailable = true;
            }
        }

        return [
            'options' => DisplayCurrency::options(),
            'base' => Currencies::active()->code,
            'rate' => $rate,
            'unavailable' => $unavailable,
        ];
    }

    /** The picked code, re-checked: a stale or hand-typed URL value is ignored. */
    private function pickedCurrency(): string
    {
        $code = strtoupper(trim($this->currency));

        return DisplayCurrency::offered($code) ? $code : '';
    }
}
