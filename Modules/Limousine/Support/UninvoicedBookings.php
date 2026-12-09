<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\AbdullahWeb\WebBooking;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoReceipt;

/**
 * A customer's bookings that are owed but were never invoiced.
 *
 * The customer page adds up money from INVOICES, while the bookings list reads
 * each booking's own fare and payments. Trips brought over from the old system
 * as unpaid, with no invoice in either system, owe money that only the list
 * could see (Fursan Travel: four 14 Sep trips, 148 BD, on the export and not on
 * the page). These are those bookings, with the same "owed" rule as the
 * bookings list's Unpaid tab, so the two always agree.
 *
 * Left out: a booking already named on an old-system invoice that lists
 * several bookings (it is billed there, only not linked), and a website sale
 * still waiting for approval or turned down (nobody owes it yet).
 */
final class UninvoicedBookings
{
    /**
     * @return Collection<int, LimoBooking>
     */
    public static function forCustomer(int $customerId): Collection
    {
        $query = LimoBooking::withInvoicesPaidOn(LimoBooking::query())
            ->where('customer_id', $customerId)
            ->doesntHave('invoices')
            ->whereHas('legs', static fn ($q) => $q->where('status', '!=', LimoLeg::STATUS_CANCELLED))
            ->owing()
            ->with(['legs' => static fn ($q) => $q->orderBy('sequence')->orderBy('id')])
            ->orderBy('id');

        if (Schema::hasColumn((new LimoBooking())->getTable(), 'abdullah_state')) {
            $query->where(static fn ($q) => $q->whereNull('abdullah_state')->orWhere('abdullah_state', WebBooking::APPROVED));
        }

        $bookings = $query->get();
        if ($bookings->isEmpty()) {
            return $bookings;
        }

        $named = self::namedOnOldInvoices();

        return $bookings->reject(static fn (LimoBooking $b): bool => isset($named[(int) $b->id]))->values();
    }

    /**
     * What they owe in all.
     *
     * @param  Collection<int, LimoBooking>  $bookings
     */
    public static function owed(Collection $bookings): float
    {
        return round((float) $bookings->sum(static fn (LimoBooking $b): float => $b->amountOwed()), 3);
    }

    /**
     * Money on the booking that no receipt shows (an advance typed in, or
     * coupon credit). An invoice raised now would count only its receipts and
     * read that money as owed, so such a booking is invoiced from its own page.
     */
    public static function hasMoneyWithoutReceipts(LimoBooking $booking): bool
    {
        $receipts = (float) LimoReceipt::query()->where('booking_id', $booking->id)->sum('amount');

        return $booking->amountReceived() > $receipts + 0.0005;
    }

    /**
     * Raise the booking's invoice and give it the booking's receipts that have
     * no invoice yet, so it starts with what was already paid.
     */
    public static function invoice(LimoBooking $booking): LimoInvoice
    {
        return DB::transaction(static function () use ($booking): LimoInvoice {
            $invoice = $booking->createInvoice();
            LegacyInvoiceBookings::link($invoice, (int) $booking->id);
            $invoice->refresh()->recomputePaid();

            return $invoice;
        });
    }

    /**
     * Booking ids listed on old-system invoices that are not tied to one booking.
     *
     * @return array<int, true>
     */
    private static function namedOnOldInvoices(): array
    {
        $named = [];
        $notes = LimoInvoice::query()
            ->whereNull('booking_id')
            ->where('notes', 'like', '%Bookings:%')
            ->pluck('notes');

        foreach ($notes as $note) {
            foreach (LegacyInvoiceBookings::ids(is_string($note) ? $note : null) as $id) {
                $named[$id] = true;
            }
        }

        return $named;
    }
}
