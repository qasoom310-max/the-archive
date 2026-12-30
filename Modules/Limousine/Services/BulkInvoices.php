<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Limousine\Models\LimoBulkInvoice;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoPaymentLink;

/**
 * Making, paying and cancelling a bulk invoice.
 *
 * The one rule that matters: an invoice is in at most one bulk invoice. It is
 * checked here before anything is written and again by the write itself (only
 * rows still free are claimed, and the count must match), so two people
 * pressing the button at the same moment cannot both get the same invoice.
 */
final class BulkInvoices
{
    public function __construct(private readonly AccountPayment $payments) {}

    /**
     * @param  list<int>  $invoiceIds
     */
    public function create(array $invoiceIds, ?string $from = null, ?string $to = null, ?int $userId = null): LimoBulkInvoice
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $invoiceIds), static fn (int $id): bool => $id > 0)));

        $invoices = LimoInvoice::query()->whereIn('id', $ids)->get();

        $first = $invoices->first();
        if ($first === null) {
            $this->refuse(__('Tick the invoices to put in the bulk invoice first.'));
        }

        $customerId = $first->customer_id;
        if ($invoices->pluck('customer_id')->unique()->count() > 1 || $customerId === null) {
            $this->refuse(__('A bulk invoice is for one customer. Tick invoices of one customer only.'));
        }

        $taken = $invoices->filter(static fn (LimoInvoice $i): bool => $i->bulk_invoice_id !== null);
        if ($taken->isNotEmpty()) {
            $this->refuse(__('Already in another bulk invoice: :list', [
                'list' => $taken->pluck('reference')->take(10)->implode(', '),
            ]));
        }

        return DB::transaction(function () use ($invoices, $customerId, $from, $to, $userId): LimoBulkInvoice {
            $bulk = LimoBulkInvoice::query()->create([
                'customer_id' => $customerId,
                'issue_date' => Carbon::now()->toDateString(),
                'period_from' => $this->day($from),
                'period_to' => $this->day($to),
                'created_by_user_id' => $userId,
            ]);

            // Claim only invoices that are still free. Fewer rows than asked
            // for means someone else took one in the meantime: undo it all.
            $claimed = LimoInvoice::query()
                ->whereIn('id', $invoices->modelKeys())
                ->whereNull('bulk_invoice_id')
                ->update(['bulk_invoice_id' => $bulk->id]);

            if ($claimed !== $invoices->count()) {
                $this->refuse(__('One of these invoices was just put in another bulk invoice. Refresh and try again.'));
            }

            return $bulk->refresh();
        });
    }

    /**
     * The invoices of a bulk invoice that money can be taken against, the
     * oldest work first.
     *
     * @return Collection<int, LimoInvoice>
     */
    public function payable(LimoBulkInvoice $bulk): Collection
    {
        return $bulk->invoices()
            ->with('booking')
            ->orderByRaw('COALESCE(service_date, issue_date)')
            ->orderBy('id')
            ->get()
            ->filter(static fn (LimoInvoice $i): bool => ! $i->isAwaitingTrip() && $i->balance() > 0.0005)
            ->values();
    }

    /**
     * The most that can be received against it right now: no more on any bill
     * than its trip still owes ({@see AccountPayment::takeable()}).
     */
    public function payableBalance(LimoBulkInvoice $bulk): float
    {
        return round(array_sum(array_map(
            static fn (array $row): float => $row['amount'],
            $this->payments->takeable($this->payable($bulk)),
        )), 3);
    }

    /**
     * One payment for the whole bulk invoice, shared over its invoices oldest
     * first. Each invoice still gets its own receipt, as with any payment.
     *
     * @return array{allocated: float, receipts: int, unallocated: float}
     */
    public function pay(LimoBulkInvoice $bulk, float $amount, string $method = 'cash', ?string $note = null, ?\Carbon\CarbonInterface $on = null): array
    {
        if ($bulk->isCancelled()) {
            $this->refuse(__('This bulk invoice was cancelled.'));
        }

        $amount = round($amount, 3);
        if ($amount > $this->payableBalance($bulk) + 0.0005) {
            $this->refuse(__('That is more than what is left to pay on this bulk invoice.'));
        }

        $label = (string) $bulk->reference;
        $note = $note !== null && trim($note) !== '' ? $label . ' · ' . trim($note) : $label;

        return $this->payments->apply($this->payments->planOver($this->payable($bulk), $amount), $amount, $method, $note, $on);
    }

    /**
     * The link the customer pays the whole bulk invoice with.
     *
     * One live link per bulk invoice: asking again gives the same address, and
     * its amount is brought up to what is owed at this moment (money taken at
     * the desk since then is no longer asked for online).
     */
    public function paymentLink(LimoBulkInvoice $bulk, ?int $userId = null): LimoPaymentLink
    {
        if ($bulk->isCancelled()) {
            $this->refuse(__('This bulk invoice was cancelled.'));
        }

        $amount = $this->payableBalance($bulk);
        if ($amount <= 0.0005) {
            $this->refuse(__('Nothing is left to pay on this bulk invoice.'));
        }

        $link = LimoPaymentLink::query()
            ->where('bulk_invoice_id', $bulk->id)
            ->whereIn('status', [LimoPaymentLink::STATUS_UNPAID, LimoPaymentLink::STATUS_PENDING])
            ->orderByDesc('id')
            ->first();

        if ($link !== null && (string) $link->url !== '' && abs((float) $link->amount - $amount) < 0.0005) {
            return $link;
        }

        $isNew = $link === null;
        if ($link === null) {
            $link = LimoPaymentLink::query()->create([
                'bulk_invoice_id' => $bulk->id,
                'amount' => $amount,
                'currency' => 'BHD',
                'created_by_user_id' => $userId,
            ]);
        } else {
            // Not saved yet: the website must take the new amount first, or the
            // two sides would disagree on what the link is for.
            $link->amount = $amount;
        }

        if (! app(ServiceOrderPortalClient::class)->push($link)) {
            if ($isNew) {
                $link->delete();
            }
            $this->refuse(__('Could not create the payment link. Check the portal settings and try again.'));
        }

        return $link->refresh();
    }

    /**
     * Money that came in through the bulk invoice's link. It is already with
     * us, so it is never refused: it goes on the bulk invoice's bills first,
     * then on anything else this customer owes, oldest first. What no bill
     * can take is handed back as `unallocated` for the caller to keep on
     * record.
     *
     * @return array{allocated: float, receipts: int, unallocated: float}
     */
    public function receiveOnline(LimoBulkInvoice $bulk, float $amount, string $note): array
    {
        $amount = round($amount, 3);
        $note = (string) $bulk->reference . ' · ' . $note;
        $allocated = 0.0;
        $receipts = 0;

        $onBulk = min($amount, $this->payableBalance($bulk));
        if ($onBulk > 0.0005) {
            $done = $this->payments->apply($this->payments->planOver($this->payable($bulk), $onBulk), $onBulk, 'online', $note);
            $allocated = $done['allocated'];
            $receipts = $done['receipts'];
        }

        $left = round($amount - $allocated, 3);
        $customer = $bulk->customer;
        if ($left > 0.0005 && $customer !== null) {
            $done = $this->payments->settle($customer, $left, 'online', $note);
            $allocated = round($allocated + $done['allocated'], 3);
            $receipts += $done['receipts'];
        }

        return ['allocated' => $allocated, 'receipts' => $receipts, 'unallocated' => round(max(0.0, $amount - $allocated), 3)];
    }

    /**
     * Cancel it and free its invoices, so they can go in a new one. The
     * invoices and any money already received on them are not touched.
     */
    public function cancel(LimoBulkInvoice $bulk, ?int $userId = null): void
    {
        if ($bulk->isCancelled()) {
            return;
        }

        DB::transaction(function () use ($bulk, $userId): void {
            LimoInvoice::query()->where('bulk_invoice_id', $bulk->id)->update(['bulk_invoice_id' => null]);

            $bulk->cancelled_at = Carbon::now();
            $bulk->cancelled_by_user_id = $userId;
            $bulk->save();
        });
    }

    /**
     * The invoices that can still be added to a bulk invoice: the same
     * customer's invoices that are in no bulk invoice, newest work first.
     * `$search` narrows by invoice number or trip number.
     *
     * @return Collection<int, LimoInvoice>
     */
    public function addable(LimoBulkInvoice $bulk, string $search = '', int $limit = 100): Collection
    {
        $term = trim($search);

        return LimoInvoice::query()
            ->where('customer_id', $bulk->customer_id)
            ->whereNull('bulk_invoice_id')
            ->when($term !== '', static function ($q) use ($term): void {
                $like = '%' . $term . '%';
                $q->where(static function ($w) use ($like): void {
                    $w->where('reference', 'like', $like)
                        ->orWhereHas('booking.legs', static fn ($l) => $l->where('reference', 'like', $like));
                });
            })
            ->orderByRaw('COALESCE(service_date, issue_date) DESC')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Put more invoices in an existing bulk invoice. Same rules as making
     * one: the bulk invoice's customer only, and only invoices that are in no
     * bulk invoice. Claimed with the same race-safe write as create().
     *
     * @param  list<int>  $invoiceIds
     * @return list<string> the references added
     */
    public function add(LimoBulkInvoice $bulk, array $invoiceIds): array
    {
        if ($bulk->isCancelled()) {
            $this->refuse(__('This bulk invoice was cancelled.'));
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $invoiceIds), static fn (int $id): bool => $id > 0)));
        $invoices = LimoInvoice::query()->whereIn('id', $ids)->get(['id', 'reference', 'customer_id', 'bulk_invoice_id']);

        if ($invoices->isEmpty()) {
            $this->refuse(__('Tick the invoices to add first.'));
        }
        if ($invoices->contains(static fn (LimoInvoice $i): bool => (int) $i->customer_id !== (int) $bulk->customer_id)) {
            $this->refuse(__('A bulk invoice is for one customer. Tick invoices of one customer only.'));
        }

        $taken = $invoices->filter(static fn (LimoInvoice $i): bool => $i->bulk_invoice_id !== null);
        if ($taken->isNotEmpty()) {
            $this->refuse(__('Already in another bulk invoice: :list', [
                'list' => $taken->pluck('reference')->take(10)->implode(', '),
            ]));
        }

        DB::transaction(function () use ($bulk, $invoices): void {
            $claimed = LimoInvoice::query()
                ->whereIn('id', $invoices->modelKeys())
                ->whereNull('bulk_invoice_id')
                ->update(['bulk_invoice_id' => $bulk->id]);

            if ($claimed !== $invoices->count()) {
                $this->refuse(__('One of these invoices was just put in another bulk invoice. Refresh and try again.'));
            }
        });

        return array_values($invoices->pluck('reference')->map(static fn ($r): string => (string) $r)->all());
    }

    /**
     * Take some invoices out of a bulk invoice. They become ordinary invoices
     * again (free to go in another bulk invoice); money already received on
     * them stays where it is. At least one invoice must stay: emptying a bulk
     * invoice is cancelling it, which is a manager's decision.
     *
     * @param  list<int>  $invoiceIds
     * @return list<string> the references taken out
     */
    public function remove(LimoBulkInvoice $bulk, array $invoiceIds): array
    {
        if ($bulk->isCancelled()) {
            $this->refuse(__('This bulk invoice was cancelled.'));
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $invoiceIds), static fn (int $id): bool => $id > 0)));

        return DB::transaction(function () use ($bulk, $ids): array {
            $inside = LimoInvoice::query()->where('bulk_invoice_id', $bulk->id)->lockForUpdate()->get(['id', 'reference']);
            $leaving = $inside->whereIn('id', $ids);

            if ($leaving->isEmpty()) {
                $this->refuse(__('Tick the invoices to remove first.'));
            }
            if ($leaving->count() >= $inside->count()) {
                $this->refuse(__('At least one invoice must stay. To remove them all, cancel the bulk invoice.'));
            }

            LimoInvoice::query()
                ->where('bulk_invoice_id', $bulk->id)
                ->whereIn('id', $leaving->pluck('id')->all())
                ->update(['bulk_invoice_id' => null]);

            return array_values($leaving->pluck('reference')->map(static fn ($r): string => (string) $r)->all());
        });
    }

    private function day(?string $value): ?string
    {
        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['bulk' => $message]);
    }
}
