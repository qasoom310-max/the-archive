<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Backup\DatabaseBackup;
use App\Erp\Views\ValueFormat;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Models\LimoReceipt;
use RuntimeException;

/**
 * Deleting Limousine invoices, receipts, quotations and bookings for good.
 * The super admin's alone (the owner, 2026-12-09).
 *
 * What goes with a record, so nothing is left pointing at nothing:
 *  - a receipt: the money comes off its invoice, and off its booking's
 *    advance when it was taken through the booking;
 *  - an invoice: its receipts first;
 *  - a quotation: its trips, and an invoice raised from it that has no trip
 *    yet (with that invoice's receipts);
 *  - a booking: all its trips, invoices and receipts, coupons it issued that
 *    nobody has spent, coupon credit it spent (it goes back to the coupon),
 *    trip records. Paid payment links, driver bills, expenses, coupons
 *    already spent and website orders are kept and only lose the link.
 *
 * A full database backup is taken first (Activity log → Backups), and every
 * delete is written to the activity log with the reason given.
 */
final class RecordDeleter
{
    public const KINDS = ['invoice', 'receipt', 'quotation', 'booking'];

    public const MAX = 200;

    public function __construct(private readonly BookingPayments $payments) {}

    public static function mayDelete(?User $user): bool
    {
        return $user !== null && $user->isSuperAdmin();
    }

    /**
     * What a delete would remove, in words, before anything is touched.
     *
     * @param  list<int>  $ids
     * @return array{records: list<string>, also: list<string>, warnings: list<string>}
     */
    public function preview(string $kind, array $ids): array
    {
        $ids = $this->ids($kind, $ids);

        return match ($kind) {
            'receipt' => $this->previewReceipts($ids),
            'invoice' => $this->previewInvoices($ids),
            'quotation' => $this->previewQuotations($ids),
            default => $this->previewBookings($ids),
        };
    }

    /**
     * @param  list<int>  $ids
     * @return int how many of the chosen records were deleted
     */
    public function delete(string $kind, array $ids, string $reason): int
    {
        $user = Auth::user();
        if (! self::mayDelete($user instanceof User ? $user : null)) {
            throw new RuntimeException('Only the super admin deletes records.');
        }
        $ids = $this->ids($kind, $ids);
        $reason = trim($reason);
        if ($ids === [] || $reason === '') {
            return 0;
        }

        $preview = $this->preview($kind, $ids);
        if ($preview['records'] === []) {
            return 0;
        }

        app(DatabaseBackup::class)->snapshot();

        $count = DB::transaction(fn (): int => match ($kind) {
            'receipt' => $this->deleteReceipts(LimoReceipt::query()->whereIn('id', $ids)->get(), $reason),
            'invoice' => $this->deleteInvoices($ids, $reason),
            'quotation' => $this->deleteQuotations($ids, $reason),
            default => $this->deleteBookings($ids, $reason),
        });

        app(ActivityLogger::class)->log(
            'deleted',
            'Limousine ' . $kind . 's',
            'Deleted for good (' . $reason . '): ' . implode('; ', $preview['records'])
                . ($preview['also'] === [] ? '' : '. With it: ' . implode('; ', $preview['also'])),
        );

        return $count;
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function ids(string $kind, array $ids): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Unknown kind ' . $kind);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));

        return array_slice($ids, 0, self::MAX);
    }

    // ---- receipts -------------------------------------------------------

    /**
     * @param  list<int>  $ids
     * @return array{records: list<string>, also: list<string>, warnings: list<string>}
     */
    private function previewReceipts(array $ids): array
    {
        $receipts = LimoReceipt::query()->with('invoice:id,reference')->whereIn('id', $ids)->orderBy('id')->get();
        $warnings = [];
        if ($receipts->whereNotNull('booking_id')->isNotEmpty()) {
            $warnings[] = (string) __('Money taken through a booking also comes off that booking, so it owes it again.');
        }

        return [
            'records' => $receipts->map(fn (LimoReceipt $r): string => $this->receiptLine($r))->values()->all(),
            'also' => [],
            'warnings' => $warnings,
        ];
    }

    /** @param  Collection<int, LimoReceipt>  $receipts */
    private function deleteReceipts(Collection $receipts, string $reason): int
    {
        if ($receipts->isEmpty()) {
            return 0;
        }

        return $this->payments->remove($receipts, $reason)['count'];
    }

    private function receiptLine(LimoReceipt $r): string
    {
        return trim(($r->reference ?? '#' . $r->id) . ' · ' . ValueFormat::money((float) $r->amount)
            . ($r->invoice?->reference ? ' · ' . $r->invoice->reference : ''));
    }

    // ---- invoices -------------------------------------------------------

    /**
     * @param  list<int>  $ids
     * @return array{records: list<string>, also: list<string>, warnings: list<string>}
     */
    private function previewInvoices(array $ids): array
    {
        $invoices = LimoInvoice::query()->with(['customer:id,name', 'booking:id,reference'])->whereIn('id', $ids)->orderBy('id')->get();
        $receipts = LimoReceipt::query()->with('invoice:id,reference')->whereIn('invoice_id', $invoices->pluck('id'))->orderBy('id')->get();

        $warnings = [];
        $withBooking = $invoices->filter(fn (LimoInvoice $i): bool => $i->booking_id !== null);
        if ($withBooking->isNotEmpty()) {
            $warnings[] = (string) __('These invoices belong to a booking that stays: :bookings. A booking with no invoice gets a new one the next time it is saved. To remove the job, delete the booking instead.', [
                'bookings' => $withBooking->map(fn (LimoInvoice $i): string => (string) ($i->booking->reference ?? '#' . $i->booking_id))->unique()->implode(', '),
            ]);
        }
        if ($invoices->whereNotNull('bulk_invoice_id')->isNotEmpty()) {
            $warnings[] = (string) __('Some are in a bulk invoice; they leave it.');
        }
        if ($receipts->whereNotNull('booking_id')->isNotEmpty()) {
            $warnings[] = (string) __('Money taken through a booking also comes off that booking, so it owes it again.');
        }

        return [
            'records' => $invoices->map(fn (LimoInvoice $i): string => trim(($i->reference ?? '#' . $i->id)
                . ' · ' . ($i->customer->name ?? '—') . ' · ' . ValueFormat::money((float) $i->total)
                . ((float) $i->amount_paid > 0 ? ' · ' . __('paid :amount', ['amount' => ValueFormat::money((float) $i->amount_paid)]) : '')))->values()->all(),
            'also' => $receipts->map(fn (LimoReceipt $r): string => (string) __('Receipt :line', ['line' => $this->receiptLine($r)]))->values()->all(),
            'warnings' => $warnings,
        ];
    }

    /** @param  list<int>  $ids */
    private function deleteInvoices(array $ids, string $reason): int
    {
        if ($ids === []) {
            return 0;
        }
        $this->deleteReceipts(LimoReceipt::query()->whereIn('invoice_id', $ids)->get(), $reason);

        $count = 0;
        foreach (LimoInvoice::query()->whereIn('id', $ids)->get() as $invoice) {
            $invoice->delete();
            $count++;
        }

        return $count;
    }

    // ---- quotations -----------------------------------------------------

    /**
     * @param  list<int>  $ids
     * @return array{records: list<string>, also: list<string>, warnings: list<string>}
     */
    private function previewQuotations(array $ids): array
    {
        $quotes = LimoQuotation::query()->with('customer:id,name')->whereIn('id', $ids)->orderBy('id')->get();
        $invoices = $this->quoteOnlyInvoices($quotes->pluck('id')->all());
        $also = $invoices->map(fn (LimoInvoice $i): string => (string) __('Invoice :ref raised from the quotation', ['ref' => $i->reference ?? '#' . $i->id]))->values()->all();
        foreach (LimoReceipt::query()->whereIn('invoice_id', $invoices->pluck('id'))->get() as $r) {
            $also[] = (string) __('Receipt :line', ['line' => $this->receiptLine($r)]);
        }

        $warnings = [];
        $converted = $quotes->whereNotNull('booking_id');
        if ($converted->isNotEmpty()) {
            $warnings[] = (string) __('Bookings made from these quotations stay: only the quotation goes.');
        }

        return [
            'records' => $quotes->map(fn (LimoQuotation $q): string => trim(($q->reference ?? '#' . $q->id)
                . ' · ' . ($q->customer->name ?? '—') . ' · ' . ValueFormat::money((float) $q->fare)))->values()->all(),
            'also' => $also,
            'warnings' => $warnings,
        ];
    }

    /**
     * Invoices raised from a quotation whose trip was never made.
     *
     * @param  list<int>  $quoteIds
     * @return Collection<int, LimoInvoice>
     */
    private function quoteOnlyInvoices(array $quoteIds): Collection
    {
        return LimoInvoice::query()->whereIn('quotation_id', $quoteIds)->whereNull('booking_id')->orderBy('id')->get();
    }

    /** @param  list<int>  $ids */
    private function deleteQuotations(array $ids, string $reason): int
    {
        $this->deleteInvoices($this->quoteOnlyInvoices($ids)->pluck('id')->map(fn ($id): int => (int) $id)->all(), $reason);
        LimoInvoice::query()->whereIn('quotation_id', $ids)->update(['quotation_id' => null]);

        foreach (LimoLeg::query()->where('legable_type', (new LimoQuotation())->getMorphClass())->whereIn('legable_id', $ids)->get() as $leg) {
            $leg->delete();
        }
        if (Schema::hasTable('limo_quotation_lines')) {
            DB::table('limo_quotation_lines')->whereIn('quotation_id', $ids)->delete();
        }

        $count = 0;
        foreach (LimoQuotation::query()->whereIn('id', $ids)->get() as $quote) {
            $quote->delete();
            $count++;
        }

        return $count;
    }

    // ---- bookings -------------------------------------------------------

    /**
     * @param  list<int>  $ids
     * @return array{records: list<string>, also: list<string>, warnings: list<string>}
     */
    private function previewBookings(array $ids): array
    {
        $bookings = LimoBooking::query()->with(['customer:id,name', 'legs:id,legable_id,legable_type,reference'])
            ->whereIn('id', $ids)->orderBy('id')->get();
        $ids = $bookings->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $legIds = $bookings->flatMap(fn (LimoBooking $b) => $b->legs->pluck('id'))->map(fn ($id): int => (int) $id)->all();

        $invoices = LimoInvoice::query()->whereIn('booking_id', $ids)->orderBy('id')->get();
        $receipts = $this->bookingReceipts($ids, $invoices->pluck('id')->all());

        $also = [];
        foreach ($invoices as $i) {
            $also[] = (string) __('Invoice :ref', ['ref' => $i->reference ?? '#' . $i->id]);
        }
        foreach ($receipts as $r) {
            $also[] = (string) __('Receipt :line', ['line' => $this->receiptLine($r)]);
        }

        $warnings = [];
        [$unspent, $spent] = $this->issuedCoupons($ids, $legIds);
        foreach ($unspent as $c) {
            $also[] = (string) __('Coupon :code (not used)', ['code' => $c->code]);
        }
        if ($spent->isNotEmpty()) {
            $warnings[] = (string) __('Coupons from these bookings already used are kept: :codes.', ['codes' => $spent->pluck('code')->implode(', ')]);
        }
        if ($this->hasTable('limo_coupon_redemptions')
            && DB::table('limo_coupon_redemptions')->whereIn('limo_booking_id', $ids)->exists()) {
            $warnings[] = (string) __('Coupon credit spent on these bookings goes back to its coupon.');
        }
        $links = LimoPaymentLink::query()->where(fn ($q) => $q->whereIn('booking_id', $ids)->orWhereIn('leg_id', $legIds))->get();
        if ($links->where('status', LimoPaymentLink::STATUS_PAID)->isNotEmpty()) {
            $warnings[] = (string) __('A payment link was paid online for these bookings. Its record is kept; the money paid is deleted with the receipts.');
        }
        if ($links->whereNotIn('status', [LimoPaymentLink::STATUS_PAID, LimoPaymentLink::STATUS_CANCELLED])->isNotEmpty()) {
            $warnings[] = (string) __('An unpaid payment link is cancelled here, but a customer who already has it could still pay on the website.');
        }

        return [
            'records' => $bookings->map(fn (LimoBooking $b): string => trim(($b->reference ?? '#' . $b->id)
                . ' · ' . __('trips :trips', ['trips' => $b->legs->pluck('reference')->filter()->implode(', ') ?: '—'])
                . ' · ' . ($b->customer->name ?? '—') . ' · ' . ValueFormat::money((float) $b->fare)))->values()->all(),
            'also' => $also,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  list<int>  $ids
     * @param  list<int|string>  $invoiceIds
     * @return Collection<int, LimoReceipt>
     */
    private function bookingReceipts(array $ids, array $invoiceIds): Collection
    {
        return LimoReceipt::query()->with('invoice:id,reference')
            ->where(fn ($q) => $q->whereIn('booking_id', $ids)->orWhereIn('invoice_id', $invoiceIds === [] ? [0] : $invoiceIds))
            ->orderBy('id')->get();
    }

    /**
     * Coupons the bookings issued: [not used yet, used].
     *
     * @param  list<int>  $ids
     * @param  list<int>  $legIds
     * @return array{0: Collection<int, LimoCoupon>, 1: Collection<int, LimoCoupon>}
     */
    private function issuedCoupons(array $ids, array $legIds): array
    {
        if (! $this->hasTable('limo_coupons')) {
            return [collect(), collect()];
        }
        $coupons = LimoCoupon::query()
            ->where(fn ($q) => $q->whereIn('limo_booking_id', $ids)->orWhereIn('limo_leg_id', $legIds === [] ? [0] : $legIds))
            ->get();
        $used = $coupons->filter(fn (LimoCoupon $c): bool => $c->redemptions()->exists());

        return [$coupons->diff($used)->values(), $used->values()];
    }

    /** @param  list<int>  $ids */
    private function deleteBookings(array $ids, string $reason): int
    {
        $bookings = LimoBooking::query()->with('legs:id,legable_id,legable_type')->whereIn('id', $ids)->get();
        $ids = $bookings->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($ids === []) {
            return 0;
        }
        $legIds = $bookings->flatMap(fn (LimoBooking $b) => $b->legs->pluck('id'))->map(fn ($id): int => (int) $id)->all();
        $noLegs = $legIds === [] ? [0] : $legIds;

        // The money: receipts on the booking or its invoices, then the invoices.
        $invoiceIds = LimoInvoice::query()->whereIn('booking_id', $ids)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        foreach ($this->bookingReceipts($ids, $invoiceIds) as $receipt) {
            $receipt->delete(); // the booking goes too, so its advance needs no correcting
        }
        foreach (LimoInvoice::query()->whereIn('id', $invoiceIds)->get() as $invoice) {
            $invoice->delete();
        }

        // Coupons: an unused one goes; a used one stays and loses the link.
        [$unspent, $spent] = $this->issuedCoupons($ids, $legIds);
        LimoCoupon::query()->whereIn('id', $unspent->pluck('id'))->delete();
        LimoCoupon::query()->whereIn('id', $spent->pluck('id'))->update(['limo_booking_id' => null, 'limo_leg_id' => null]);
        if ($this->hasTable('limo_coupon_redemptions')) {
            DB::table('limo_coupon_redemptions')->whereIn('limo_booking_id', $ids)->delete();
        }

        LimoPaymentLink::query()->where(fn ($q) => $q->whereIn('booking_id', $ids)->orWhereIn('leg_id', $noLegs))
            ->whereNotIn('status', [LimoPaymentLink::STATUS_PAID, LimoPaymentLink::STATUS_CANCELLED])
            ->update(['status' => LimoPaymentLink::STATUS_CANCELLED]);
        LimoPaymentLink::query()->where(fn ($q) => $q->whereIn('booking_id', $ids)->orWhereIn('leg_id', $noLegs))
            ->update(['booking_id' => null, 'leg_id' => null]);

        $this->unlink('limo_expenses', 'booking_id', $ids);
        $this->unlink('limo_quotations', 'booking_id', $ids);
        $this->unlink('rental_web_bookings', 'limo_booking_id', $ids);
        $this->unlink('abdullah_web_chats', 'booking_id', $ids);
        $this->unlink('limo_driver_bills', 'leg_id', $noLegs);
        if ($this->hasTable('limo_trip_runs')) {
            DB::table('limo_trip_runs')->whereIn('leg_id', $noLegs)->delete();
        }
        // What was added after its trips belongs to the booking (the activity
        // log keeps the story); left behind it would sit on customer
        // service's task list pointing at a page that is gone.
        if ($this->hasTable('limo_trip_additions')) {
            DB::table('limo_trip_additions')->whereIn('booking_id', $ids)->delete();
        }

        foreach (LimoLeg::query()->whereIn('id', $noLegs)->get() as $leg) {
            $leg->delete();
        }
        $count = 0;
        foreach ($bookings as $booking) {
            $booking->delete();
            $count++;
        }

        return $count;
    }

    /** @param  list<int>  $ids */
    private function unlink(string $table, string $column, array $ids): void
    {
        if ($this->hasTable($table) && Schema::hasColumn($table, $column)) {
            DB::table($table)->whereIn($column, $ids)->update([$column => null]);
        }
    }

    private function hasTable(string $table): bool
    {
        return Schema::hasTable($table);
    }
}
