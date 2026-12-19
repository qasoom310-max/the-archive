<?php

declare(strict_types=1);

namespace App\Erp\Reports;

/**
 * THE ONE PLACE TO PLUG IN PAYMENTS TO OTHER COMPANIES.
 *
 * Money paid to other companies for their cars: a limousine trip run in
 * another company's car, a rent a car order on a car rented in. Profit &
 * Expenses ({@see MonthlyMoneyMoved}) asks this for its "Other companies
 * (their cars)" line and for the matching "Still owed today" row.
 *
 * No record of such a payment exists yet, so nothing is bound and the page
 * prints "not counted yet" ({@see NoOtherCompanyPayments}).
 *
 * To plug the payment record in, write one class that implements this in the
 * module that owns the record, and bind it in that module's service provider:
 *
 *     $this->app->bind(\App\Erp\Reports\OtherCompanyPayments::class, YourReader::class);
 *
 * Nothing in the report or on the page needs to change: the line, the totals,
 * "Left from this month's money" and the "Not counted yet" list all follow
 * what this returns.
 */
interface OtherCompanyPayments
{
    /**
     * What was paid to other companies between two days (both included,
     * "Y-m-d"), counted on the day the money was paid, payments taken back
     * left out.
     *
     * Null while not one payment has ever been recorded in this database:
     * the page must then say "not counted yet", never 0. Once the record is
     * in use, a month with no payment is a true 0.
     */
    public function paidBetween(string $first, string $last): ?float;

    /**
     * What is still owed to other companies today: the cost of the work
     * already done, less what was paid. Null while that cannot be known.
     */
    public function owedToday(): ?float;
}
