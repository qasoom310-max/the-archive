<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

/**
 * One price worked out by FarePriceCalculator: the lines, what VAT is on, and
 * the deposit held on top. All money is BHD at 3 decimals. Immutable.
 */
final readonly class FareQuote
{
    /**
     * @param  list<array{kind: string, label: array{en: string, ar: string}, qty: float, unit: float, amount: float}>  $lines
     *         kind: rental | delivery | collection | extra. qty × unit = amount.
     * @param  string  $tier  the price used for the rental: rate_1d | rate_3d | rate_7d | rate_14d | monthly
     */
    public function __construct(
        public array $lines,
        public int $days,
        public string $tier,
        public float $subtotal,
        public float $vatRate,
        public float $vatAmount,
        public float $total,
        public float $deposit,
        // The cap (owner, 2026-12-06): the rental of $cappedFrom days was
        // charged at the cheaper price of $cappedTo days. Both null when not.
        public ?int $cappedFrom = null,
        public ?int $cappedTo = null,
    ) {
    }

    /** What a customer pays now and later: the total, plus the refundable deposit held. */
    public function totalWithDeposit(): float
    {
        return round($this->total + $this->deposit, 3);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'days' => $this->days,
            'tier' => $this->tier,
            'lines' => $this->lines,
            'subtotal' => $this->subtotal,
            'vat_rate' => $this->vatRate,
            'vat_amount' => $this->vatAmount,
            'total' => $this->total,
            'deposit' => $this->deposit,
            'total_with_deposit' => $this->totalWithDeposit(),
            'capped_from' => $this->cappedFrom,
            'capped_to' => $this->cappedTo,
        ];
    }
}
