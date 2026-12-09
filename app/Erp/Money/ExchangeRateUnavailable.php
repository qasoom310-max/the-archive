<?php

declare(strict_types=1);

namespace App\Erp\Money;

/** Today's rate for a currency could not be fetched, and it has no fixed one. */
final class ExchangeRateUnavailable extends \RuntimeException
{
    public function __construct(public readonly string $currency)
    {
        parent::__construct("No exchange rate for {$currency} today.");
    }
}
