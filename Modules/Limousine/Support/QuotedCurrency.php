<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use App\Erp\Money\Currencies;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;

/**
 * The foreign currency a booking was priced in, for showing a BHD amount
 * beside it ("120.000 BHD · about 1,197.00 SAR").
 *
 * Money is always kept and charged in BHD; this is only a guide for the
 * customer, worked out at the rate the trips were priced at (never today's),
 * so it matches the figure they agreed to. It answers only when the trips on
 * the bill use exactly ONE currency other than BHD: a booking with trips in
 * SAR and AED, or none in a foreign currency, shows no second figure.
 */
final class QuotedCurrency
{
    /**
     * @return array{code: string, rate: float}|null  rate = BHD value of 1 unit
     */
    public static function ofBooking(?LimoBooking $booking): ?array
    {
        if ($booking === null) {
            return null;
        }

        $legs = $booking->relationLoaded('legs') ? $booking->legs : $booking->legs()->get();

        $codes = [];
        $bhd = 0.0;
        $quoted = 0.0;
        foreach ($legs as $leg) {
            /** @var LimoLeg $leg */
            if (! $leg->isBillable()) {
                continue;
            }
            $code = strtoupper((string) ($leg->currency ?? LimoLeg::DEFAULT_CURRENCY));
            if ($code === LimoLeg::DEFAULT_CURRENCY) {
                continue;
            }
            $quote = (float) ($leg->quote_rate ?? 0);
            $rate = (float) ($leg->rate ?? 0);
            if ($quote <= 0 || $rate <= 0) {
                continue;
            }
            $codes[$code] = true;
            $bhd += $rate;
            $quoted += $quote;
        }

        if (count($codes) !== 1 || $quoted <= 0 || $bhd <= 0) {
            return null;
        }

        $code = (string) array_key_first($codes);
        if (Currencies::find($code) === null) {
            return null;
        }

        // Weighted by price, so trips priced on different days count by size.
        return ['code' => $code, 'rate' => $bhd / $quoted];
    }

    /**
     * A BHD amount in the quoted currency, rounded to that currency's decimals.
     *
     * @param  array{code: string, rate: float}  $quoted
     */
    public static function amount(float $bhd, array $quoted): float
    {
        $decimals = Currencies::find($quoted['code'])->decimals ?? 2;

        return round($bhd / $quoted['rate'], $decimals);
    }

    /**
     * "1,197.00 SAR", in that currency's own format.
     *
     * @param  array{code: string, rate: float}  $quoted
     */
    public static function format(float $bhd, array $quoted): string
    {
        // The ISO code (SAR), not the symbol (SR): it is what the customer asked for.
        $decimals = Currencies::find($quoted['code'])->decimals ?? 2;

        return number_format(self::amount($bhd, $quoted), $decimals, '.', ',') . ' ' . $quoted['code'];
    }
}
