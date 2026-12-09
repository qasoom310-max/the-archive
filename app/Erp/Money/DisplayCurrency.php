<?php

declare(strict_types=1);

namespace App\Erp\Money;

use Carbon\CarbonImmutable;

/**
 * "Show these amounts in another currency": the database's own currency, the
 * one picked for a download, and the rate between them.
 *
 * Only the PRINTED figures change. Nothing stored is converted: an invoice is
 * still issued, owed and paid in the database's own currency, and every
 * converted document says so with the original total next to it.
 *
 * The rate is today's (the live lookup, cached for hours), not the rate on the
 * document's date: the free source only knows today. When the lookup fails
 * and the database runs in Bahraini Dinar, the currencies pegged to the US
 * dollar (as the dinar is) fall back to their fixed rate, so a download never
 * fails for SAR, AED, QAR, OMR or USD.
 */
final class DisplayCurrency
{
    /** One BHD in each currency pegged to the US dollar (BHD 0.376 per USD). */
    private const BHD_PEGS = [
        'USD' => 2.659574,
        'SAR' => 9.973404,
        'AED' => 9.767287,
        'QAR' => 9.680851,
        'OMR' => 1.022606,
    ];

    public function __construct(
        public readonly Currency $from,
        public readonly Currency $to,
        public readonly float $rate,
        public readonly CarbonImmutable $asOf,
    ) {}

    /**
     * The conversion for a picked code, or null when there is nothing to do
     * (blank, unknown, or the database's own currency).
     *
     * @throws ExchangeRateUnavailable when no rate can be had for it today
     */
    public static function for(string $code, ExchangeRateService $rates): ?self
    {
        $from = Currencies::active();
        $to = self::offered($code) ? Currencies::find($code) : null;
        if ($to === null) {
            return null;
        }

        $rate = $rates->rate($from->code, $to->code)
            ?? ($from->code === 'BHD' ? (self::BHD_PEGS[$to->code] ?? null) : null);

        if ($rate === null || $rate <= 0.0) {
            throw new ExchangeRateUnavailable($to->code);
        }

        return new self($from, $to, $rate, CarbonImmutable::now());
    }

    /** Whether a code can be picked: a currency we carry, other than the database's own. */
    public static function offered(string $code): bool
    {
        $code = strtoupper(trim($code));

        return $code !== '' && Currencies::find($code) !== null && $code !== Currencies::active()->code;
    }

    /**
     * What the picker lists: every currency but the database's own.
     *
     * @return array<string, string> code => "SAR · Saudi Riyal"
     */
    public static function options(): array
    {
        $base = Currencies::active()->code;
        $out = [];
        foreach (Currencies::all() as $code => $currency) {
            if ($code !== $base) {
                $out[$code] = $code . ' · ' . __($currency->name);
            }
        }

        return $out;
    }

    public function convert(float|int|string|null $amount): float
    {
        return ($amount === null ? 0.0 : (float) $amount) * $this->rate;
    }

    /** An amount of the database's currency, printed in the picked one. */
    public function format(float|int|string|null $amount): string
    {
        return $this->to->format($this->convert($amount));
    }

    /** "1 BD = 9.9734 SR" */
    public function rateLabel(): string
    {
        $digits = $this->rate >= 100 ? 2 : 4;
        $rate = rtrim(rtrim(number_format($this->rate, $digits, '.', ','), '0'), '.');

        return '1 ' . $this->from->symbol . ' = ' . $rate . ' ' . $this->to->symbol;
    }

    /** The line every converted download carries, so nobody takes it for the bill itself. */
    public function note(): string
    {
        return (string) __('Amounts shown in :currency at :rate (rate of :date). For reference only: the documents are issued in :base.', [
            'currency' => __($this->to->name) . ' (' . $this->to->code . ')',
            'rate' => $this->rateLabel(),
            'date' => $this->asOf->format('j-M-Y'),
            'base' => __($this->from->name) . ' (' . $this->from->code . ')',
        ]);
    }

    /** "tax-invoice-INV-00012.pdf" → "tax-invoice-INV-00012-SAR.pdf" */
    public function filename(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false
            ? $name . '-' . $this->to->code
            : substr($name, 0, $dot) . '-' . $this->to->code . substr($name, $dot);
    }
}
