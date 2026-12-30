<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoReceipt;

/**
 * Give old receipts their trip (the owner, 2026-12-30).
 *
 * Until 2026-12-29 a receipt written on the Receipts screen went on its invoice
 * only: its `booking_id` stayed empty and the booking's advance never rose. From
 * then on such a receipt is recorded like money taken on the booking
 * ({@see BookingPayments::receive()}). This links the ones written before, when
 * their invoice belongs to a booking.
 *
 * Linking must not change any figure on screen. The money was already counted
 * through the invoice ({@see LimoBooking::amountReceived()} takes the larger of
 * the advance and the invoice side), so the advance is raised by the receipts'
 * amount but never above the invoice side: what a booking shows as received
 * stays exactly as it was. Raising it matters for later: deleting a linked
 * receipt takes its amount off the advance ({@see BookingPayments::remove()}),
 * which would otherwise take off money that never went on it.
 *
 * A booking whose money now covers its price is marked paid. A booking is never
 * marked unpaid here: a paid flag set by hand stays.
 *
 * Safe to run again: only receipts with no booking are looked at.
 */
final class LegacyReceiptLinks
{
    /**
     * @return array{receipts: int, bookings: int, paid: int, skipped: int}
     */
    public function link(): array
    {
        $rows = DB::table('limo_receipts as r')
            ->join('limo_invoices as i', 'i.id', '=', 'r.invoice_id')
            ->join('limo_bookings as b', 'b.id', '=', 'i.booking_id')
            ->whereNull('r.booking_id')
            ->get(['r.id', 'r.amount', 'r.customer_id', 'i.booking_id', 'i.customer_id as invoice_customer_id']);

        $done = ['receipts' => 0, 'bookings' => 0, 'paid' => 0, 'skipped' => 0];

        foreach ($rows->groupBy('booking_id') as $bookingId => $receipts) {
            $id = (int) $bookingId;
            try {
                $this->linkBooking($id, $receipts, $done);
            } catch (\Throwable $e) {
                // One booking that doesn't add up is left as it was; the rest still link.
                $done['skipped']++;
                \Illuminate\Support\Facades\Log::warning("Old receipts not linked to booking {$id}: " . $e->getMessage());
            }
        }

        return $done;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \stdClass>  $receipts
     * @param  array{receipts: int, bookings: int, paid: int, skipped: int}  $done
     */
    private function linkBooking(int $id, \Illuminate\Support\Collection $receipts, array &$done): void
    {
        DB::transaction(function () use ($id, $receipts, &$done): void {
            $booking = LimoBooking::query()->lockForUpdate()->find($id);
            if ($booking === null) {
                return;
            }

            $ids = $receipts->pluck('id')->map(static fn (mixed $v): int => (int) $v)->all();
            // Linked by someone else since the list was read: leave those.
            $ids = LimoReceipt::query()->whereIn('id', $ids)->whereNull('booking_id')->pluck('id')->all();
            if ($ids === []) {
                return;
            }

            $before = $booking->amountReceived();
            $amount = round((float) $receipts->whereIn('id', $ids)->sum('amount'), 3);

            foreach ($receipts->whereIn('id', $ids) as $row) {
                DB::table('limo_receipts')->where('id', $row->id)->update(array_filter([
                    'booking_id' => $id,
                    'customer_id' => $row->customer_id === null ? $row->invoice_customer_id : null,
                ], static fn (mixed $v): bool => $v !== null));
            }

            $advance = (float) $booking->advance;
            $raised = round(max($advance, min($advance + $amount, $this->invoiceSide($booking))), 3);
            if (abs($raised - $advance) > 0.0005) {
                DB::table('limo_bookings')->where('id', $id)->update(['advance' => $raised]);
            }

            $booking = $booking->fresh() ?? $booking;
            if (abs($booking->amountReceived() - $before) > 0.0005) {
                throw new \LogicException("Linking receipts changed what booking {$id} shows as received.");
            }

            if ($booking->netAmount() > 0 && $booking->amountOwed() <= 0.0005
                && $booking->payment_status !== LimoBooking::PAYMENT_PAID) {
                DB::table('limo_bookings')->where('id', $id)->update(['payment_status' => LimoBooking::PAYMENT_PAID]);
                $done['paid']++;
            }

            $done['receipts'] += count($ids);
            $done['bookings']++;
        });
    }

    /** Invoices paid, plus coupon credit, less refunds: the side of {@see LimoBooking::amountReceived()} that is not the advance. */
    private function invoiceSide(LimoBooking $booking): float
    {
        return round((float) $booking->invoices()->sum('amount_paid')
            + (float) $booking->couponRedemptions()->sum('amount')
            - (float) $booking->refundedLegs()->sum('refund_amount'), 3);
    }
}
