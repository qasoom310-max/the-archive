<?php

declare(strict_types=1);

namespace App\Erp\Reports;

/**
 * Nobody records payments to other companies yet: both answers are "not
 * known", which the page prints as "not counted yet". Used until a real
 * reader is bound for {@see OtherCompanyPayments}.
 */
final class NoOtherCompanyPayments implements OtherCompanyPayments
{
    public function paidBetween(string $first, string $last): null
    {
        return null;
    }

    public function owedToday(): null
    {
        return null;
    }
}
