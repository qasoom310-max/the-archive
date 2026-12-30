<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Support\LegacyInvoiceBookings;

/**
 * One payment spread across everything a customer owes, oldest bill first.
 *
 * A company settles its account, not a trip: it hands over a round figure that
 * clears some bills entirely and part of the next. Taking that invoice by
 * invoice means the office doing the arithmetic by hand, and getting it wrong
 * quietly.
 *
 * OLDEST FIRST is the rule, and it is not arbitrary — money owed longest is
 * cleared first, so what is left outstanding is always the most recent work.
 * Applying it newest-first would leave an ancient unpaid bill sitting behind a
 * settled recent one, which is how a debt gets forgotten.
 *
 * Each allocation goes through {@see BookingPayments}, the same path the queue
 * uses, so every slice writes its own receipt against its own job. One lump sum
 * with one receipt would leave the customer holding paper that names no trip.
 *
 * NEVER MORE THAN THE TRIP STILL OWES ({@see takeable()}). A bill's own balance
 * is not enough to go by: bills brought over from the old system still show a
 * balance for trips that were paid there. Money spread by bill balance alone
 * went onto those paid trips, oldest first, and the trips that really owed
 * stayed unpaid on the bookings list (found 2026-12-30).
 */
final class AccountPayment
{
    public function __construct(private readonly BookingPayments $payments) {}

    /**
     * Bills this customer can actually be paid against, oldest first.
     *
     * Excluded: a bill raised from a quotation whose trip has not been created
     * yet. A receipt belongs to a job, and that job does not exist. Its balance
     * still counts as owed — it simply cannot be settled until the trip is
     * dispatched. A late-payment charge has no journey to wait for and is
     * payable the moment it is raised.
     *
     * @return \Illuminate\Support\Collection<int, LimoInvoice>
     */
    public function settleable(LimoCustomer $customer): \Illuminate\Support\Collection
    {
        return collect($this->position($customer)['bills'])
            ->map(static fn (array $row): LimoInvoice => $row['invoice'])
            ->values();
    }

    /** The most this customer's account can take right now. */
    public function owed(LimoCustomer $customer): float
    {
        return $this->position($customer)['owed'];
    }

    /**
     * Where the account stands, read once:
     *
     *  - bills:         the bills that can take money and how much each, oldest first
     *  - owed:          the most the account can take right now
     *  - paidElsewhere: what sits on bills as a balance but cannot be taken,
     *                   because the trip behind the bill is already paid. The
     *                   customer page shows it apart, so nobody chases it.
     *
     * @return array{bills: list<array{invoice: LimoInvoice, amount: float}>, owed: float, paidElsewhere: float}
     */
    public function position(LimoCustomer $customer): array
    {
        $bills = $this->bills($customer);
        $rows = $this->takeable($bills);
        $owed = round(array_sum(array_map(static fn (array $row): float => $row['amount'], $rows)), 3);
        $balances = round((float) $bills
            ->filter(static fn (LimoInvoice $invoice): bool => ! $invoice->isAwaitingTrip() && $invoice->balance() > 0.0005)
            ->sum(static fn (LimoInvoice $invoice): float => $invoice->balance()), 3);

        return ['bills' => $rows, 'owed' => $owed, 'paidElsewhere' => round(max(0.0, $balances - $owed), 3)];
    }

    /**
     * What can still be taken on each of these bills, in the order given, and
     * only the bills that can take something.
     *
     * - A bill of ONE trip takes no more than that trip still owes, and nothing
     *   once the trip reads paid. Two bills of the same trip share what it owes
     *   instead of each taking it.
     * - A bill the old system raised for SEVERAL trips (they are named in its
     *   notes) takes nothing once none of those trips owes any more: each one
     *   reads paid, or was cancelled.
     * - Any other bill (a late-payment charge, a bill whose trip is not on
     *   file) takes its own balance, as before.
     *
     * @param  iterable<int, LimoInvoice>  $invoices
     * @return list<array{invoice: LimoInvoice, amount: float}>
     */
    public function takeable(iterable $invoices): array
    {
        $open = [];
        $named = [];
        $ids = [];

        foreach ($invoices as $invoice) {
            if ($invoice->isAwaitingTrip() || $invoice->balance() <= 0.0005) {
                continue;
            }

            $open[] = $invoice;
            if ($invoice->booking_id !== null) {
                $ids[(int) $invoice->booking_id] = true;

                continue;
            }

            $named[(int) $invoice->id] = LegacyInvoiceBookings::ids($invoice->notes);
            foreach ($named[(int) $invoice->id] as $id) {
                $ids[$id] = true;
            }
        }

        $trips = $this->trips(array_keys($ids));
        // What each trip can still take, lowered as this spread uses it.
        $left = array_map(static fn (array $trip): float => $trip['owed'], $trips);
        $rows = [];

        foreach ($open as $invoice) {
            $can = round($invoice->balance(), 3);

            if ($invoice->booking_id !== null) {
                $id = (int) $invoice->booking_id;
                // A trip no longer on file cannot be read: the bill's own balance.
                if (array_key_exists($id, $left)) {
                    $can = min($can, $left[$id]);
                    $left[$id] = round($left[$id] - $can, 3);
                }
            } elseif ($this->namedTripsOweNothing($named[(int) $invoice->id] ?? [], $trips, $left)) {
                $can = 0.0;
            }

            if ($can > 0.0005) {
                $rows[] = ['invoice' => $invoice, 'amount' => round($can, 3)];
            }
        }

        return $rows;
    }

    /**
     * Every trip an old bill names is on file and none of them owes any more.
     * A cancelled trip owes nothing, whatever price it was brought over with:
     * the bookings list does not count it as unpaid either. A bill that names
     * no trip, or a trip that cannot be found, is never judged this way.
     *
     * @param  list<int>  $named
     * @param  array<int, array{owed: float, live: bool}>  $trips
     * @param  array<int, float>  $left
     */
    private function namedTripsOweNothing(array $named, array $trips, array $left): bool
    {
        if ($named === []) {
            return false;
        }

        foreach ($named as $id) {
            if (! isset($trips[$id])) {
                return false;
            }
            if ($trips[$id]['live'] && ($left[$id] ?? 0.0) > 0.0005) {
                return false;
            }
        }

        return true;
    }

    /**
     * How a given amount would land, without taking it.
     *
     * Shown before the office presses the button: a payment that silently
     * spreads itself is one nobody can check.
     *
     * @return list<array{invoice: LimoInvoice, amount: float, settles: bool}>
     */
    public function plan(LimoCustomer $customer, float $amount): array
    {
        return $this->planOver($this->bills($customer), $amount);
    }

    /**
     * The same spread over a given set of bills, in the order given.
     *
     * A bulk invoice is paid this way: the money goes over ITS invoices only,
     * not everything the customer owes.
     *
     * @param  iterable<int, LimoInvoice>  $invoices
     * @return list<array{invoice: LimoInvoice, amount: float, settles: bool}>
     */
    public function planOver(iterable $invoices, float $amount): array
    {
        $remaining = round($amount, 3);
        $plan = [];

        foreach ($this->takeable($invoices) as $row) {
            if ($remaining <= 0.0005) {
                break;
            }

            $take = min($remaining, $row['amount']);

            $plan[] = [
                'invoice' => $row['invoice'],
                'amount' => $take,
                'settles' => $take + 0.0005 >= $row['amount'],
            ];

            $remaining = round($remaining - $take, 3);
        }

        return $plan;
    }

    /**
     * Every bill of a customer, oldest first.
     *
     * @return \Illuminate\Support\Collection<int, LimoInvoice>
     */
    private function bills(LimoCustomer $customer): \Illuminate\Support\Collection
    {
        return LimoInvoice::query()
            ->with('booking')
            ->where('customer_id', $customer->id)
            ->orderBy('issue_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * What each of these trips still owes and whether it is still a live trip,
     * read in a few queries however many trips there are. A trip that is not
     * on file is left out.
     *
     * @param  list<int>  $bookingIds
     * @return array<int, array{owed: float, live: bool}>
     */
    private function trips(array $bookingIds): array
    {
        $trips = [];

        // In pieces: a big account names more trips than one query may list.
        foreach (array_chunk($bookingIds, 400) as $ids) {
            foreach (LimoBooking::withInvoicesPaidOn(LimoBooking::query())->whereKey($ids)->get() as $booking) {
                $trips[(int) $booking->id] = [
                    'owed' => $booking->stillOwed(),
                    'live' => $booking->status !== LimoBooking::STATUS_CANCELLED,
                ];
            }
        }

        return $trips;
    }

    /**
     * Take the money and apply it.
     *
     * One transaction: a payment that stopped half way would leave the customer
     * charged for bills nobody can point at.
     *
     * @return array{allocated: float, receipts: int, unallocated: float}
     */
    public function settle(LimoCustomer $customer, float $amount, string $method = 'cash', ?string $note = null, ?\Carbon\CarbonInterface $on = null): array
    {
        return $this->apply($this->plan($customer, $amount), $amount, $method, $note, $on);
    }

    /**
     * Take the money a plan describes.
     *
     * @param  list<array{invoice: LimoInvoice, amount: float, settles: bool}>  $plan
     * @return array{allocated: float, receipts: int, unallocated: float}
     */
    public function apply(array $plan, float $amount, string $method = 'cash', ?string $note = null, ?\Carbon\CarbonInterface $on = null): array
    {
        // One lump, one confirmation: the slices share a batch id, and the
        // accountant's desk shows the batch rather than each receipt.
        $batchId = count($plan) > 1 ? 'PMB-' . strtolower((string) \Illuminate\Support\Str::ulid()) : null;

        return DB::transaction(function () use ($plan, $amount, $method, $note, $batchId, $on): array {
            $allocated = 0.0;
            $receipts = 0;

            foreach ($plan as $slice) {
                $invoice = $slice['invoice'];
                $booking = $invoice->booking;

                // A trip's bill settles through the booking, so the job reads as
                // paid too; a standalone charge has only the document.
                if ($booking !== null) {
                    $this->payments->receive($booking, $slice['amount'], $method, $note, $batchId, $on, $invoice);
                } else {
                    $this->payments->receiveForCharge($invoice, $slice['amount'], $method, $note, $batchId, $on);
                }

                $allocated = round($allocated + $slice['amount'], 3);
                $receipts++;
            }

            return [
                'allocated' => $allocated,
                'receipts' => $receipts,
                // What the account could not absorb — more than was owed, or
                // owed only on bills whose trip has not been created yet.
                'unallocated' => round(max(0.0, round($amount, 3) - $allocated), 3),
            ];
        });
    }
}
