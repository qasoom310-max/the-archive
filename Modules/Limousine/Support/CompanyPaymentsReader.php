<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use App\Erp\Reports\OtherCompanyPayments;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoPayout;

/**
 * What Profit & Expenses reads for its "Other companies (their cars)" line:
 * the payments to other companies recorded on the Money to pay page.
 *
 * Limousine only. Rent A Car has no record of what was paid for a car rented
 * in, so nothing of it is in these figures (the page says so beside them).
 *
 * A "Start clean" answer is not a payment of any month: it stands for money
 * handed over before the list existed, on a day nobody wrote down. It lowers
 * what is still owed and is never counted as money paid.
 */
final class CompanyPaymentsReader implements OtherCompanyPayments
{
    public function __construct(private readonly MoneyOwed $owed) {}

    public function paidBetween(string $first, string $last): ?float
    {
        // Not one payment ever (a cancelled one still means the record is in
        // use): "not counted yet", never 0.
        if (! Schema::hasTable('limo_payouts') || ! $this->payments()->exists()) {
            return null;
        }

        $fils = 0;
        $amounts = $this->payments()
            ->whereNull('cancelled_at')
            ->whereDate('paid_on', '>=', $first)
            ->whereDate('paid_on', '<=', $last)
            ->pluck('amount');
        foreach ($amounts as $amount) {
            $fils += MoneyOwed::fils(is_numeric($amount) ? (float) $amount : 0.0);
        }

        return MoneyOwed::bd($fils);
    }

    public function owedToday(): ?float
    {
        if (! Schema::hasTable('limo_payouts') || ! Schema::hasTable('limo_legs')) {
            return null;
        }

        return $this->owed->owedToCompanies();
    }

    /** Every real payment to a company, cancelled ones included. */
    private function payments(): Builder
    {
        return DB::table('limo_payouts')
            ->where('payee_kind', LimoPayout::PAYEE_COMPANY)
            ->where('kind', LimoPayout::KIND_PAYMENT);
    }
}
