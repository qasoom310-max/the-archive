<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use App\Erp\Activity\ActivityLogger;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Services\ServiceOrderPortalClient;
use Modules\Rental\Models\RentalOrder;
use Throwable;

/**
 * Keeps a Rent A Car order's unpaid payment link in step with the order.
 *
 * A link is made once and the customer keeps its address, so when the order
 * changes afterwards (price, dates, car, money taken at the counter) the SAME
 * link must show the new figures: the portal updates a link it is sent again.
 *
 * The amount on our side changes only when the portal took the new one. If the
 * portal cannot be reached, our link keeps the amount the customer would still
 * be charged, so a payment is never recorded for more or less than was paid.
 */
final class OrderPaymentLinks
{
    /** Order columns that the customer sees on the link, or that change what is owed. */
    public const WATCHED = [
        'total', 'balance', 'start_date', 'end_date', 'hired_time', 'vehicle_id', 'customer_id',
        'delivery', 'delivery_location', 'deposit', 'deposit_received', 'deposit_status',
    ];

    private static int $paused = 0;

    /**
     * Run something without links following the order. Used while a link is
     * being paid: the payment itself lowers the balance, and the link being
     * settled must not be sent again in the middle of that.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function quietly(Closure $callback): mixed
    {
        self::$paused++;
        try {
            return $callback();
        } finally {
            self::$paused--;
        }
    }

    /** Called from the order's `updated` hook, while the old values can still be read. */
    public static function orderChanged(RentalOrder $order): void
    {
        if (self::$paused > 0 || ! $order->wasChanged(self::WATCHED) || ! self::supported()) {
            return;
        }

        $orderId = (int) $order->id;
        $oldBalance = round(max(0.0, (float) $order->getOriginal('balance')), 3);

        // After the save is final: a rolled-back save must not reach the portal.
        DB::afterCommit(static function () use ($orderId, $oldBalance): void {
            try {
                app(self::class)->follow($orderId, $oldBalance);
            } catch (Throwable $e) {
                // Saving an order must never fail because of its link.
                Log::warning('Rental payment link could not follow its order', ['order' => $orderId, 'error' => $e->getMessage()]);
            }
        });
    }

    public static function supported(): bool
    {
        return Schema::hasTable('limo_payment_links') && Schema::hasColumn('limo_payment_links', 'rental_order_id');
    }

    /**
     * The order's links still waiting to be paid.
     *
     * @return Collection<int, LimoPaymentLink>
     */
    public function open(int $orderId): Collection
    {
        if (! self::supported()) {
            return new Collection();
        }

        return LimoPaymentLink::query()->where('rental_order_id', $orderId)
            ->where('status', LimoPaymentLink::STATUS_UNPAID)->orderBy('id')->get();
    }

    /**
     * Bring every unpaid link of the order up to date. $oldBalance is what the
     * order owed before the change (null = unknown: a link never goes up then,
     * it is only capped at what is owed now).
     *
     * Returns how many links are now in step with the order.
     */
    public function follow(int $orderId, ?float $oldBalance = null): int
    {
        $links = $this->open($orderId);
        $order = $links->isEmpty() ? null : RentalOrder::query()->find($orderId);
        if ($order === null || $order->state === RentalOrder::STATE_CANCELLED) {
            return 0; // a cancelled order's links are dealt with where it is cancelled
        }

        $withDeposit = Schema::hasColumn('limo_payment_links', 'deposit_amount');
        $balance = round(max(0.0, (float) $order->balance), 3);
        $updated = 0;

        foreach ($links as $link) {
            $oldDeposit = $withDeposit ? round(max(0.0, (float) $link->getAttribute('deposit_amount')), 3) : 0.0;
            $oldAmount = round((float) $link->amount, 3);
            $oldRental = round(max(0.0, $oldAmount - $oldDeposit), 3);

            // A link for everything owed keeps being for everything owed. A link
            // for a part (25%, a typed figure) keeps its figure, but never asks
            // for more than is still owed.
            $wasFull = $oldBalance !== null && abs($oldRental - $oldBalance) < 0.005;
            $rental = $wasFull ? $balance : min($oldRental, $balance);
            $deposit = $oldDeposit > 0.0 ? $order->depositOutstanding() : 0.0;
            $amount = round($rental + $deposit, 3);

            if ($amount <= 0.0005) {
                // Nothing left to pay online (paid at the counter meanwhile).
                $link->forceFill(['status' => LimoPaymentLink::STATUS_CANCELLED])->save();
                $this->log($order, 'Payment link closed: nothing is left to pay on it.');

                continue;
            }

            $link->amount = $amount;
            if ($withDeposit) {
                $link->setAttribute('deposit_amount', $deposit);
            }

            // push() saves the link when the portal answers. When it does not,
            // the link is put back as it was: it must hold what the customer
            // would really be charged.
            if (app(ServiceOrderPortalClient::class)->push($link)) {
                $updated++;
                if (abs($amount - $oldAmount) >= 0.0005) {
                    $this->log($order, 'Payment link now asks for ' . number_format($amount, 3, '.', '')
                        . ' BHD (was ' . number_format($oldAmount, 3, '.', '') . ' BHD).');
                }

                continue;
            }

            $link->amount = $oldAmount;
            if ($withDeposit) {
                $link->setAttribute('deposit_amount', $oldDeposit);
            }
            if (abs($amount - $oldAmount) >= 0.0005) {
                $this->log($order, 'Payment link could NOT be updated (the website did not answer). It still asks for '
                    . number_format($oldAmount, 3, '.', '') . ' BHD. Open "Create payment link" on the order to try again.');
            }
        }

        return $updated;
    }

    private function log(RentalOrder $order, string $what): void
    {
        app(ActivityLogger::class)->log('updated', __('Order :ref', ['ref' => (string) $order->reference]), $what);
    }
}
