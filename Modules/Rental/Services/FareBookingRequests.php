<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use App\Erp\Activity\ActivityLogger;
use App\Erp\Mail\CustomerDocument;
use App\Erp\Mail\CustomerMailer;
use App\Erp\Money\Currencies;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Services\ServiceOrderPortalClient;
use Modules\Rental\Models\FareBookingRequest;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\RentalCatalogueConfiguration;
use Modules\Rental\Models\RentalCustomer;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Support\CustomerImporter;
use RuntimeException;
use Throwable;

/**
 * Website booking requests (Rent Car Fares step 4, 2026-12-06), REQUEST mode:
 *
 *   website → {@see receive()} → a request + a DRAFT order (no car yet) →
 *   email to the office list, bell + phone pop-up, "we received it" to the
 *   customer → a person confirms ({@see confirmAndSendLink()}: needs a car on
 *   the order, raises a Tap link through the existing payment portal) or
 *   declines ({@see decline()}) → Tap pays ({@see markPaid()}): the order is
 *   credited by the portal callback, the customer gets "Confirmed" + the tax
 *   invoice. A request still waiting after an hour emails the managers once
 *   ({@see remindOverdue()}, every five minutes from the scheduler).
 *
 * The price is ALWAYS the ERP's own quote (re-priced on arrival); the
 * website's figures are never trusted. The deposit is taken at handover, not
 * online: a payment link credits the order's advance, which the reports count
 * as rental money, so a deposit paid through it would read as revenue.
 */
final class FareBookingRequests
{
    /** A request still waiting this long gets the managers' reminder. */
    public const REMIND_AFTER_MINUTES = 60;

    /** Requests one phone number or email may send in an hour. */
    public const MAX_PER_CONTACT_PER_HOUR = 5;

    public const DEFAULT_NOTIFY_EMAIL = 'info@wanaanbahrain.com';

    public function __construct(
        private readonly CustomerMailer $mailer,
        private readonly ActivityLogger $activity,
    ) {}

    // ── Arrival ──

    /**
     * Record one request and raise its draft order, idempotent on the key.
     *
     * @param  array{customer_name: string, phone: string, email: string|null, notes: string|null, language: string, drop_off_place: string|null, collection_place: string|null}  $customer
     * @param  array{status: string, next_available_pickup: string|null}  $availability
     * @return array{request: FareBookingRequest, created: bool}
     */
    public function receive(
        FareCar $car,
        string $key,
        string $bodyHash,
        CarbonInterface $pickup,
        CarbonInterface $return,
        FareQuote $quote,
        array $availability,
        array $customer,
    ): array {
        $existing = $this->existing($key, $bodyHash);
        if ($existing !== null) {
            return ['request' => $existing, 'created' => false];
        }

        try {
            $request = DB::transaction(fn (): FareBookingRequest => $this->store($car, $key, $bodyHash, $pickup, $return, $quote, $availability, $customer));
        } catch (UniqueConstraintViolationException) {
            // The same key delivered twice at the same moment: the other one won.
            $existing = $this->existing($key, $bodyHash);
            if ($existing === null) {
                throw new RuntimeException('request_key was already used for a different request');
            }

            return ['request' => $existing, 'created' => false];
        }

        $this->activity->log('created', __('Website request :ref', ['ref' => (string) $request->reference]), 'From the website: ' . $request->car_name);

        $id = (int) $request->id;
        $this->afterResponse(fn () => $this->sendArrivalEmails($id));

        return ['request' => $request, 'created' => true];
    }

    /** The request already made with this key (same body), or null. Throws when the key was used for another body. */
    private function existing(string $key, string $bodyHash): ?FareBookingRequest
    {
        $existing = FareBookingRequest::query()->where('request_key', $key)->first();
        if ($existing !== null && ! hash_equals($existing->body_hash, $bodyHash)) {
            throw new RuntimeException('request_key was already used for a different request');
        }

        return $existing;
    }

    /**
     * @param  array{customer_name: string, phone: string, email: string|null, notes: string|null, language: string, drop_off_place: string|null, collection_place: string|null}  $customer
     * @param  array{status: string, next_available_pickup: string|null}  $availability
     */
    private function store(FareCar $car, string $key, string $bodyHash, CarbonInterface $pickup, CarbonInterface $return, FareQuote $quote, array $availability, array $customer): FareBookingRequest
    {
        $request = new FareBookingRequest();
        $request->forceFill([
            'request_key' => $key,
            'body_hash' => $bodyHash,
            'fare_car_id' => $car->id,
            'car_name' => mb_substr((string) $car->name_en, 0, 200),
            'sourcing' => (string) $car->sourcing,
            'customer_name' => $customer['customer_name'],
            'phone' => $customer['phone'],
            'email' => $customer['email'],
            'email_key' => self::emailKey($customer['email']),
            'notes' => $customer['notes'],
            'language' => $customer['language'],
            // Stored as Bahrain wall-clock text and read back in that zone
            // (pickupLocal()), so no PHP default zone can shift it.
            'pickup_at' => CarbonImmutable::instance($pickup)->setTimezone(FareBookingRequest::TIMEZONE)->format('Y-m-d H:i:s'),
            'return_at' => CarbonImmutable::instance($return)->setTimezone(FareBookingRequest::TIMEZONE)->format('Y-m-d H:i:s'),
            'drop_off_place' => $customer['drop_off_place'],
            'collection_place' => $customer['collection_place'],
            'quote' => $quote->toArray() + ['car_slug' => $car->slug, 'car_name' => ['en' => $car->name_en, 'ar' => $car->name_ar]],
            'total' => $quote->total,
            'deposit' => $quote->deposit,
            'availability' => $availability['status'],
            'status' => FareBookingRequest::STATUS_RECEIVED,
        ])->save();
        $request->forceFill(['reference' => 'WR/' . str_pad((string) $request->id, 5, '0', STR_PAD_LEFT)])->save();

        $order = $this->createOrder($request, $quote);
        $request->forceFill(['rental_order_id' => $order->id])->save();

        return $request;
    }

    /**
     * True when this phone or email already sent the most requests allowed in
     * an hour, or the whole database took its hourly cap. Every call comes
     * from the one WordPress server, so the route throttle is shared by all
     * customers; these are the real limits.
     */
    public function tooMany(string $phone, ?string $email): bool
    {
        $since = Carbon::now()->subHour();
        $cap = max(1, (int) RentalCatalogueConfiguration::current()->hourly_request_cap);
        if (FareBookingRequest::query()->where('created_at', '>=', $since)->count() >= $cap) {
            return true;
        }
        $byPhone = FareBookingRequest::query()->where('phone', $phone)->where('created_at', '>=', $since)->count();
        $key = self::emailKey($email);
        $byEmail = $key !== null ? FareBookingRequest::query()->where('email_key', $key)->where('created_at', '>=', $since)->count() : 0;

        return max($byPhone, $byEmail) >= self::MAX_PER_CONTACT_PER_HOUR;
    }

    /**
     * The email as one person: lower case, without a +tag, and for Gmail
     * without dots — so "S.ara+1@Gmail.com" and "sara@gmail.com" count as one.
     */
    public static function emailKey(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));
        if ($email === '' || ! str_contains($email, '@')) {
            return null;
        }
        [$local, $domain] = explode('@', $email, 2);
        $local = explode('+', $local, 2)[0];
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return mb_substr($local . '@' . $domain, 0, 190);
    }

    /**
     * The draft order the desk works from: the customer, the dates, the ERP's
     * price, and no car — the team picks the plate (or the outside car).
     *
     * The order's own maths (rate × days, then VAT on rental + extra charge)
     * is made to give exactly the quote's total: the rental as a daily rate
     * over the quote's days, delivery and extras as the extra charge (taxed,
     * as they are part of the rental under the NBR rules), and any fils of
     * rounding added to the extra charge.
     */
    private function createOrder(FareBookingRequest $request, FareQuote $quote): RentalOrder
    {
        $customer = $this->customerFor($request);
        $days = max(1, $quote->days);
        $rental = 0.0;
        $others = 0.0;
        $described = [];
        foreach ($quote->lines as $line) {
            if ($line['kind'] === 'rental') {
                $rental += (float) $line['amount'];
            } else {
                $others += (float) $line['amount'];
                // Each delivery / collection / extra by name, so the invoice note says what the charge is.
                $described[] = $line['label']['en'] . ' ' . number_format((float) $line['amount'], 3, '.', '');
            }
        }
        $rate = floor(($rental / $days) * 1000) / 1000;
        $residual = max(0.0, round($rental - round($rate * $days, 3), 3));
        $start = $request->pickupLocal();

        $order = new RentalOrder();
        $order->fill([
            'order_date' => Carbon::now(FarePriceCalculator::TIMEZONE)->toDateString(),
            'customer_id' => $customer->id,
            'phone' => $request->phone,
            'start_date' => $start->toDateString(),
            // The order bills by calendar days: end = start + the quote's days.
            'end_date' => $start->copy()->addDays($days)->toDateString(),
            'hired_time' => $start->format('H:i'),
            'rate_type' => 'daily',
            'rate' => $rate,
            'deposit' => $quote->deposit,
            'delivery_location' => $request->drop_off_place,
            'extra_charge' => round($others + $residual, 3),
            'extra_charge_note' => $others > 0 || $residual > 0
                ? mb_substr($request->reference . ': ' . ($described !== [] ? implode('; ', $described) : 'rounding'), 0, 255)
                : null,
            'notes' => $this->orderNotes($request, $quote),
        ]);
        $order->recalcTotals();
        $order->save();

        if (abs((float) $order->total - $quote->total) > 0.0005) {
            Log::warning('Website request order total differs from its quote', [
                'request' => $request->id, 'order' => $order->id, 'order_total' => $order->total, 'quote_total' => $quote->total,
            ]);
        }

        return $order;
    }

    private function orderNotes(FareBookingRequest $request, FareQuote $quote): string
    {
        $lines = [
            'Website request ' . $request->reference . ' — waiting for confirmation',
            'Car asked for: ' . $request->car_name . ($request->sourcing === FareCar::SOURCING_ON_REQUEST ? ' (on request — find it from a supplier)' : ''),
            'Pick-up: ' . $request->pickupLocal()->format('Y-m-d H:i')
                . ' · Return: ' . $request->returnLocal()->format('Y-m-d H:i'),
        ];
        if ($request->drop_off_place !== null) {
            $lines[] = 'Delivery to: ' . $request->drop_off_place;
        }
        if ($request->collection_place !== null) {
            $lines[] = 'Collection from: ' . $request->collection_place;
        }
        foreach ($quote->lines as $line) {
            $lines[] = '- ' . $line['label']['en'] . ': ' . number_format((float) $line['amount'], 3, '.', '');
        }
        $lines[] = 'Total incl. VAT: ' . number_format($quote->total, 3, '.', '') . ' · Deposit (at handover): ' . number_format($quote->deposit, 3, '.', '');
        if ($request->email !== null) {
            $lines[] = 'Email: ' . $request->email;
        }
        if ($request->notes !== null && $request->notes !== '') {
            $lines[] = 'Customer note: ' . $request->notes;
        }

        return implode("\n", $lines);
    }

    /** The customer with this phone (same last-7-digits rule as the customer import), or a new one. */
    private function customerFor(FareBookingRequest $request): RentalCustomer
    {
        $digits = ltrim((string) preg_replace('/\D+/', '', $request->phone), '0');
        if (strlen($digits) >= CustomerImporter::PHONE_SUFFIX_MIN) {
            $ending = substr($digits, -CustomerImporter::PHONE_SUFFIX_MIN);
            // Narrowed in SQL (separators stripped, ends with the 7 digits),
            // then checked in PHP — never every customer loaded.
            $stripped = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', '')";
            $match = RentalCustomer::query()->whereNotNull('phone')
                ->whereRaw($stripped . ' LIKE ?', ['%' . $ending])
                ->orderBy('id')->limit(20)->get(['id', 'phone'])
                ->first(static function (RentalCustomer $c) use ($ending): bool {
                    $theirs = ltrim((string) preg_replace('/\D+/', '', (string) $c->phone), '0');

                    return strlen($theirs) >= CustomerImporter::PHONE_SUFFIX_MIN && str_ends_with($theirs, $ending);
                });
            if ($match !== null && ($found = RentalCustomer::query()->find($match->id)) !== null) {
                return $found;
            }
        }

        $customer = new RentalCustomer();
        $customer->fill([
            'name' => $request->customer_name,
            'phone' => $request->phone,
            'email' => $request->email,
        ]);
        $customer->save();

        return $customer;
    }

    // ── The team's decisions ──

    /**
     * Confirm a waiting request: the order must have its car, then a Tap link
     * for the order's balance is raised through the payment portal and sent to
     * the customer. Returns the link. Throws with a message for the screen.
     */
    public function confirmAndSendLink(FareBookingRequest $request, User $by, bool $priceChangeTold = false): string
    {
        $claimed = 0;
        $changed = false;
        try {
            // Claimed first (compare-and-set) so two people can't raise two
            // links; given back on any failure below. A claim left behind by a
            // crash is given back by sweep() after ten minutes.
            $claimed = FareBookingRequest::query()->whereKey($request->id)->where('status', FareBookingRequest::STATUS_RECEIVED)
                ->update(['status' => FareBookingRequest::STATUS_CONFIRMING]);
            if ($claimed !== 1) {
                throw new RuntimeException(__('This request is no longer waiting for confirmation.'));
            }

            $order = RentalOrder::query()->find((int) $request->rental_order_id);
            if ($order === null) {
                throw new RuntimeException(__('The order for this request was not found.'));
            }
            if ($order->vehicle_id === null) {
                throw new RuntimeException(__('Choose the car on the order first (one of ours, or the outside car from the supplier), save, then confirm.'));
            }
            if (! Schema::hasTable('limo_payment_links')) {
                throw new RuntimeException(__('Online payments are not set up in this database.'));
            }
            if (self::hasOpenLink((int) $order->id)) {
                throw new RuntimeException(__('This order already has a payment link waiting to be paid.'));
            }
            $order->recalcTotals();
            // The customer accepted the quote. A different total (the rate or
            // extras were edited on the order) needs a person to say the
            // customer was told; the email then shows the new amount.
            $changed = abs((float) $order->total - (float) $request->total) > 0.0005;
            if ($changed && ! $priceChangeTold) {
                throw new RuntimeException(__('The order total (:now) is not the :quoted the customer was quoted. Tell the customer, tick "Price changed — I told the customer", then confirm.', [
                    'now' => Currencies::format((float) $order->total),
                    'quoted' => Currencies::format((float) $request->total),
                ]));
            }
            $amount = round(max(0.0, (float) $order->balance), 3);
            if ($amount <= 0.0) {
                throw new RuntimeException(__('Nothing is left to pay on this order.'));
            }

            $link = LimoPaymentLink::query()->create([
                'rental_order_id' => $order->id,
                'amount' => $amount,
                'currency' => 'BHD',
                'created_by_user_id' => $by->id,
            ]);
            if (! app(ServiceOrderPortalClient::class)->push($link)) {
                $link->delete();
                throw new RuntimeException(__('Could not create the payment link. Check the portal settings and try again.'));
            }
            $url = (string) $link->refresh()->url;
        } catch (Throwable $e) {
            if ($claimed === 1) {
                FareBookingRequest::query()->whereKey($request->id)->where('status', FareBookingRequest::STATUS_CONFIRMING)
                    ->update(['status' => FareBookingRequest::STATUS_RECEIVED]);
            }

            throw $e instanceof RuntimeException ? $e : new RuntimeException(__('Could not create the payment link. Check the portal settings and try again.'), 0, $e);
        }

        $request->forceFill([
            'status' => FareBookingRequest::STATUS_PAYMENT_SENT,
            'payment_link_id' => $link->id,
            'handled_by_user_id' => $by->id,
            'handled_at' => Carbon::now(),
        ])->save();
        $this->activity->log('updated', __('Website request :ref', ['ref' => (string) $request->reference]),
            'Confirmed; payment link for ' . number_format($amount, 3, '.', '') . ' BHD sent'
            . ($changed ? ' (price changed from the quoted ' . number_format((float) $request->total, 3, '.', '') . ' BHD; ' . $by->name . ' says the customer was told)' : ''));

        $id = (int) $request->id;
        $quoted = $changed ? (float) $request->total : null;
        $this->mailer->later(fn () => $this->sendPaymentLinkEmail($id, $url, $amount, $quoted));

        return $url;
    }

    /** Decline a waiting request with a reason the customer is told, politely. */
    public function decline(FareBookingRequest $request, User $by, string $reason): void
    {
        $reason = trim(mb_substr(str_replace('*', '', $reason), 0, 500));
        $done = FareBookingRequest::query()->whereKey($request->id)->where('status', FareBookingRequest::STATUS_RECEIVED)->update([
            'status' => FareBookingRequest::STATUS_DECLINED,
            'decline_reason' => $reason !== '' ? $reason : null,
            'handled_by_user_id' => $by->id,
            'handled_at' => Carbon::now(),
        ]);
        if ($done !== 1) {
            throw new RuntimeException(__('This request is no longer waiting for confirmation.'));
        }

        $order = RentalOrder::query()->find((int) $request->rental_order_id);
        if ($order !== null && $order->state === RentalOrder::STATE_DRAFT && (float) $order->advance_amount <= 0.0) {
            $order->state = RentalOrder::STATE_CANCELLED;
            $order->notes = trim((string) $order->notes . "\nDeclined: " . ($reason !== '' ? $reason : '—'));
            $order->save();
        }
        $this->activity->log('updated', __('Website request :ref', ['ref' => (string) $request->reference]), 'Declined' . ($reason !== '' ? ': ' . $reason : ''));

        $id = (int) $request->id;
        $this->mailer->later(fn () => $this->sendDeclinedEmail($id));
    }

    /**
     * A Tap link was paid (the portal callback already credited the order).
     * Marks the request paid and sends the customer "Confirmed" with the tax
     * invoice. Idempotent: only the first call for a request does anything.
     */
    public function markPaid(int $paymentLinkId): void
    {
        if (! Schema::hasTable('rental_fare_booking_requests')) {
            return;
        }
        $link = LimoPaymentLink::query()->find($paymentLinkId);
        if ($link === null || $link->rental_order_id === null) {
            return;
        }
        $request = FareBookingRequest::query()->where('rental_order_id', $link->rental_order_id)->first();
        if ($request === null) {
            return;
        }

        // Only the CURRENT link of a request still waiting for its payment,
        // on an order that is not cancelled, and paid before the link expired,
        // confirms the booking. Anything else is money the office must deal
        // with (refund, or confirm by hand after checking the car is free).
        $order = RentalOrder::query()->find((int) $request->rental_order_id);
        $expiresAt = $link->created_at?->copy()->addHours(max(1, (int) RentalCatalogueConfiguration::current()->link_expiry_hours));
        $problem = match (true) {
            $order === null || $order->state === RentalOrder::STATE_CANCELLED => 'its order was cancelled',
            in_array($request->status, [FareBookingRequest::STATUS_DECLINED, FareBookingRequest::STATUS_CANCELLED], true) => 'the request was ' . $request->status,
            $request->payment_link_id !== $paymentLinkId => 'an older, voided payment link was paid',
            $expiresAt !== null && Carbon::now()->greaterThan($expiresAt) => 'the payment link had expired',
            $request->status !== FareBookingRequest::STATUS_PAYMENT_SENT => 'the request was not waiting for payment (' . $request->status . ')',
            default => null,
        };

        if ($problem !== null) {
            $flagged = FareBookingRequest::query()->whereKey($request->id)->where('status', '!=', FareBookingRequest::STATUS_REFUND_DUE)
                ->update(['status' => FareBookingRequest::STATUS_REFUND_DUE, 'paid_at' => Carbon::now()]);
            if ($flagged === 1) {
                $this->activity->log('updated', __('Website request :ref', ['ref' => (string) $request->reference]), 'Paid online but ' . $problem . ': refund or confirm by hand');
                $this->sendRefundAlert((int) $request->id, $problem, (float) $link->amount);
            }

            return;
        }

        $done = FareBookingRequest::query()->whereKey($request->id)->where('status', FareBookingRequest::STATUS_PAYMENT_SENT)
            ->update(['status' => FareBookingRequest::STATUS_PAID, 'paid_at' => Carbon::now()]);
        if ($done !== 1) {
            return;
        }
        $this->activity->log('updated', __('Website request :ref', ['ref' => (string) $request->reference]), 'Paid online');

        $id = (int) $request->id;
        // Already running after the response (inside the callback's database):
        // deferred work started from here would never run.
        $this->mailer->later(fn () => $this->sendConfirmedEmail($id), now: true);
    }

    /**
     * The order behind a website request was cancelled (any path — the order
     * screen, the list, a bulk action): the request is cancelled and its
     * unpaid link voided on our side. The payment portal has no "void" call,
     * so a payment that still arrives is caught by {@see markPaid()} and
     * flagged for a refund.
     */
    public function orderCancelled(RentalOrder $order): void
    {
        if (! Schema::hasTable('rental_fare_booking_requests')) {
            return;
        }
        FareBookingRequest::query()->where('rental_order_id', $order->id)
            ->whereIn('status', [FareBookingRequest::STATUS_RECEIVED, FareBookingRequest::STATUS_CONFIRMING, FareBookingRequest::STATUS_PAYMENT_SENT])
            ->update(['status' => FareBookingRequest::STATUS_CANCELLED]);
        self::voidOpenLinks((int) $order->id);
    }

    /** True while the order has a payment link not yet paid (unpaid or with the customer on Tap). */
    public static function hasOpenLink(int $orderId): bool
    {
        return Schema::hasTable('limo_payment_links')
            && LimoPaymentLink::query()->where('rental_order_id', $orderId)
                ->whereIn('status', [LimoPaymentLink::STATUS_UNPAID, LimoPaymentLink::STATUS_PENDING])->exists();
    }

    /** Mark the order's unpaid links cancelled on our side; returns how many. */
    private static function voidOpenLinks(int $orderId): int
    {
        if (! Schema::hasTable('limo_payment_links')) {
            return 0;
        }

        return LimoPaymentLink::query()->where('rental_order_id', $orderId)
            ->where('status', LimoPaymentLink::STATUS_UNPAID)
            ->update(['status' => LimoPaymentLink::STATUS_CANCELLED]);
    }

    /** Requests left unhandled this many days have their draft order cancelled. */
    public const ABANDON_AFTER_DAYS = 7;

    /** A "confirming" claim older than this is given back (the confirm crashed). */
    public const CLAIM_TIMEOUT_MINUTES = 10;

    /**
     * Housekeeping, every five minutes from the scheduler:
     *  - a confirm that crashed mid-way ("confirming" for 10 minutes) is given back;
     *  - a payment link unpaid past its expiry is voided on our side and the
     *    request goes back to waiting, so the team can send a fresh link or decline;
     *  - a request nobody handled for 7 days has its DRAFT order cancelled (the
     *    order is cancelled, never deleted; the request record is kept).
     *
     * @return array{claims: int, expired_links: int, abandoned: int}
     */
    public function sweep(): array
    {
        if (! Schema::hasTable('rental_fare_booking_requests')) {
            return ['claims' => 0, 'expired_links' => 0, 'abandoned' => 0];
        }

        $claims = FareBookingRequest::query()->where('status', FareBookingRequest::STATUS_CONFIRMING)
            ->where('updated_at', '<', Carbon::now()->subMinutes(self::CLAIM_TIMEOUT_MINUTES))
            ->update(['status' => FareBookingRequest::STATUS_RECEIVED]);

        $expired = 0;
        $hours = max(1, (int) RentalCatalogueConfiguration::current()->link_expiry_hours);
        $waiting = FareBookingRequest::query()->where('status', FareBookingRequest::STATUS_PAYMENT_SENT)->whereNotNull('payment_link_id')->get();
        foreach ($waiting as $request) {
            $link = LimoPaymentLink::query()->find($request->payment_link_id);
            if ($link === null || $link->status !== LimoPaymentLink::STATUS_UNPAID || $link->created_at === null
                || $link->created_at->copy()->addHours($hours)->isFuture()) {
                continue;
            }
            if (LimoPaymentLink::query()->whereKey($link->id)->where('status', LimoPaymentLink::STATUS_UNPAID)->update(['status' => LimoPaymentLink::STATUS_CANCELLED]) === 1) {
                FareBookingRequest::query()->whereKey($request->id)->where('status', FareBookingRequest::STATUS_PAYMENT_SENT)
                    ->update(['status' => FareBookingRequest::STATUS_RECEIVED, 'reminded_at' => null]);
                $this->activity->log('updated', __('Website request :ref', ['ref' => (string) $request->reference]), 'Payment link expired after ' . $hours . ' h unpaid; back to waiting');
                $expired++;
            }
        }

        $abandoned = 0;
        $old = FareBookingRequest::query()->where('status', FareBookingRequest::STATUS_RECEIVED)
            ->where('created_at', '<', Carbon::now()->subDays(self::ABANDON_AFTER_DAYS))->limit(100)->get();
        foreach ($old as $request) {
            $order = RentalOrder::query()->find((int) $request->rental_order_id);
            if ($order !== null && $order->state === RentalOrder::STATE_DRAFT && (float) $order->advance_amount <= 0.0) {
                $order->notes = trim((string) $order->notes . "\nCancelled automatically: website request not handled for " . self::ABANDON_AFTER_DAYS . ' days.');
                $order->cancelOrder(); // → orderCancelled() marks the request cancelled
            } else {
                FareBookingRequest::query()->whereKey($request->id)->update(['status' => FareBookingRequest::STATUS_CANCELLED]);
            }
            $this->activity->log('updated', __('Website request :ref', ['ref' => (string) $request->reference]), 'Not handled for ' . self::ABANDON_AFTER_DAYS . ' days: draft order cancelled');
            $abandoned++;
        }

        return ['claims' => $claims, 'expired_links' => $expired, 'abandoned' => $abandoned];
    }

    /**
     * Requests still waiting an hour after they arrived: one reminder email to
     * the managers (the office list when none is set). Returns how many.
     */
    public function remindOverdue(): int
    {
        if (! Schema::hasTable('rental_fare_booking_requests')) {
            return 0;
        }
        $due = FareBookingRequest::query()
            ->where('status', FareBookingRequest::STATUS_RECEIVED)
            ->whereNull('reminded_at')
            ->where('created_at', '<=', Carbon::now()->subMinutes(self::REMIND_AFTER_MINUTES))
            ->orderBy('id')->limit(50)->get();
        if ($due->isEmpty()) {
            return 0;
        }
        $config = RentalCatalogueConfiguration::current();
        $to = self::emails((string) ($config->manager_emails ?? '')) ?: $this->notifyList($config);

        $facts = [];
        foreach ($due as $request) {
            $facts[] = [(string) $request->reference . ' · ' . $request->car_name, $request->pickupLocal()->format('j M H:i') . ' · ' . $request->customer_name . ' · ' . $request->phone];
        }
        $document = new CustomerDocument(
            subject: 'Website booking requests waiting over an hour (' . $due->count() . ')',
            heading: 'Waiting over an hour',
            customerName: 'team',
            paragraphs: ['These website booking requests have not been confirmed or declined yet. Open each order in Rent A Car, choose the car, then press "Confirm & send payment link" or "Decline".'],
            facts: $facts,
            attachments: [],
            label: 'Website requests reminder',
            withTerms: false,
            button: ['label' => 'Open the orders', 'url' => url('/app/rental/order')],
        );
        foreach ($to as $address) {
            $this->mailer->send($address, $document);
        }
        FareBookingRequest::query()->whereKey($due->pluck('id'))->update(['reminded_at' => Carbon::now()]);

        return $due->count();
    }

    // ── Emails ──

    private function sendArrivalEmails(int $id): void
    {
        $request = FareBookingRequest::query()->find($id);
        if ($request === null) {
            return;
        }
        $orderRef = (string) (RentalOrder::query()->whereKey((int) $request->rental_order_id)->value('reference') ?? '');
        $pickup = $request->pickupLocal();
        $return = $request->returnLocal();

        // The office: everything needed to act, and the order to open.
        $facts = [
            ['Car', $request->car_name . ($request->sourcing === FareCar::SOURCING_ON_REQUEST ? ' (on request)' : '')],
            ['Pick-up', $pickup->format('D j M Y, H:i')],
            ['Return', $return->format('D j M Y, H:i')],
            ['Delivery to', $request->drop_off_place ?? '—'],
            ['Collection from', $request->collection_place ?? '—'],
        ];
        foreach ($request->quoteLines() as $line) {
            $facts[] = [$line['label'], Currencies::format($line['amount'])];
        }
        $facts[] = ['Total incl. VAT', Currencies::format($request->total)];
        $facts[] = ['Deposit (at handover)', Currencies::format($request->deposit)];
        $facts[] = ['Availability when asked', (string) $request->availability];
        $facts[] = ['Customer', $request->customer_name];
        $facts[] = ['Phone', $request->phone];
        $facts[] = ['Email', $request->email ?? '—'];
        if ($request->notes !== null && $request->notes !== '') {
            $facts[] = ['Note', $request->notes];
        }
        $staff = new CustomerDocument(
            subject: 'New website booking request ' . $request->reference . ': ' . $request->car_name,
            heading: 'New booking request from the website',
            customerName: 'team',
            paragraphs: ['A customer asked to book a car on the website. Choose the car on order ' . ($orderRef !== '' ? $orderRef : '—') . ', then confirm (the customer gets a Tap payment link) or decline.'],
            facts: $facts,
            attachments: [],
            label: 'Website request ' . $request->reference,
            withTerms: false,
            button: ['label' => 'Open the order', 'url' => url('/app/rental/order/' . (int) $request->rental_order_id)],
        );
        foreach ($this->notifyList(RentalCatalogueConfiguration::current()) as $address) {
            $this->mailer->send($address, $staff);
        }

        // The customer: received, the team will confirm. Obeys the database's
        // customer-email switch like every other customer email.
        if ($this->mailer->enabled() && $request->email !== null) {
            $this->mailer->send($request->email, $this->customerReceived($request));
        }
    }

    private function customerReceived(FareBookingRequest $request): CustomerDocument
    {
        $ar = $request->isArabic();
        $pickup = $request->pickupLocal();
        $return = $request->returnLocal();
        $car = $ar ? (string) ($request->quote['car_name']['ar'] ?? $request->car_name) : $request->car_name;

        return (new CustomerDocument(
            subject: $ar ? 'استلمنا طلب الحجز ' . $request->reference : 'We received your booking request ' . $request->reference,
            heading: $ar ? 'استلمنا طلبك' : 'We received your request',
            customerName: $request->customer_name,
            paragraphs: [$ar
                ? 'شكراً لك. سيتأكد فريقنا من توفر السيارة ويتواصل معك قريباً. عند التأكيد نرسل لك رابط الدفع.'
                : 'Thank you. Our team will check the car is available and get back to you shortly. Once confirmed, we send you a payment link.'],
            facts: [
                [$ar ? 'رقم الطلب' : 'Request no.', (string) $request->reference],
                [$ar ? 'السيارة' : 'Car', $car],
                [$ar ? 'الاستلام' : 'Pick-up', $pickup->format('Y-m-d H:i')],
                [$ar ? 'الإرجاع' : 'Return', $return->format('Y-m-d H:i')],
                [$ar ? 'الإجمالي شامل الضريبة' : 'Total incl. VAT', Currencies::format($request->total)],
                [$ar ? 'التأمين المسترد (عند الاستلام)' : 'Refundable deposit (at handover)', Currencies::format($request->deposit)],
            ],
            attachments: [],
            label: 'Website request ' . $request->reference . ' (received)',
            withTerms: false,
            outro: [$ar ? 'هذا ليس تأكيداً للحجز بعد.' : 'This is not a confirmed booking yet.'],
        ))->about($request);
    }

    /** @param  float|null  $quoted  the quote, when the price changed after the request (the email says so plainly) */
    private function sendPaymentLinkEmail(int $id, string $url, float $amount, ?float $quoted = null): void
    {
        $request = FareBookingRequest::query()->find($id);
        if ($request === null || $request->email === null) {
            return;
        }
        $ar = $request->isArabic();
        $hours = max(1, (int) RentalCatalogueConfiguration::current()->link_expiry_hours);
        $paragraphs = [$ar
            ? 'يسعدنا تأكيد توفر السيارة. ادفع عبر الرابط أدناه لإتمام الحجز.'
            : 'Good news: the car is available. Pay through the link below to complete your booking.'];
        if ($quoted !== null) {
            $paragraphs[] = $ar
                ? '**تغيّر السعر:** كان العرض ' . Currencies::format($quoted) . '، والمبلغ المطلوب الآن ' . Currencies::format($amount) . ' كما تم إبلاغك.'
                : '**The price has changed:** you were quoted ' . Currencies::format($quoted) . '; the amount now is ' . Currencies::format($amount) . ', as our team told you.';
        }
        $paragraphs[] = $ar ? 'الرابط صالح لمدة ' . $hours . ' ساعة.' : 'The link is valid for ' . $hours . ' hours.';
        $facts = [[$ar ? 'رقم الطلب' : 'Request no.', (string) $request->reference]];
        if ($quoted !== null) {
            $facts[] = [$ar ? 'السعر في العرض' : 'Quoted price', Currencies::format($quoted)];
        }
        $facts[] = [$ar ? 'المبلغ المستحق' : 'Amount due', Currencies::format($amount)];
        $facts[] = [$ar ? 'التأمين المسترد (عند الاستلام)' : 'Refundable deposit (at handover)', Currencies::format($request->deposit)];
        $this->mailer->send($request->email, (new CustomerDocument(
            subject: $ar ? 'تم تأكيد توفر السيارة — رابط الدفع ' . $request->reference : 'Your car is available — payment link ' . $request->reference,
            heading: $ar ? 'السيارة متوفرة' : 'Your car is available',
            customerName: $request->customer_name,
            paragraphs: $paragraphs,
            facts: $facts,
            attachments: [],
            label: 'Website request ' . $request->reference . ' (payment link)',
            withTerms: true,
            button: ['label' => $ar ? 'ادفع الآن' : 'Pay now', 'url' => $url],
        ))->about($request));
    }

    private function sendDeclinedEmail(int $id): void
    {
        $request = FareBookingRequest::query()->find($id);
        if ($request === null || $request->email === null) {
            return;
        }
        $ar = $request->isArabic();
        $paragraphs = [$ar
            ? 'نعتذر، لا يمكننا تأكيد هذا الطلب.'
            : 'We are sorry, we cannot confirm this request.'];
        if ($request->decline_reason !== null) {
            $paragraphs[] = ($ar ? 'السبب: ' : 'Reason: ') . $request->decline_reason;
        }
        $paragraphs[] = $ar
            ? 'تواصل معنا عبر واتساب وسنساعدك في إيجاد سيارة أو موعد آخر.'
            : 'Message us on WhatsApp and we will help you find another car or time.';
        $this->mailer->send($request->email, (new CustomerDocument(
            subject: $ar ? 'بخصوص طلب الحجز ' . $request->reference : 'About your booking request ' . $request->reference,
            heading: $ar ? 'لم نتمكن من تأكيد طلبك' : 'We could not confirm your request',
            customerName: $request->customer_name,
            paragraphs: $paragraphs,
            facts: [[$ar ? 'رقم الطلب' : 'Request no.', (string) $request->reference], [$ar ? 'السيارة' : 'Car', $request->car_name]],
            attachments: [],
            label: 'Website request ' . $request->reference . ' (declined)',
            withTerms: false,
        ))->about($request));
    }

    private function sendConfirmedEmail(int $id): void
    {
        $request = FareBookingRequest::query()->find($id);
        if ($request === null || $request->email === null) {
            return;
        }
        $order = RentalOrder::query()->find((int) $request->rental_order_id);
        $attachments = [];
        if ($order !== null) {
            try {
                $invoice = $order->createInvoice();
                $pdf = app(RentalInvoicePdf::class);
                $attachments[] = ['data' => $pdf->render($invoice), 'name' => $pdf->filename($invoice)];
            } catch (Throwable $e) {
                report($e);
            }
        }
        $ar = $request->isArabic();
        $pickup = $request->pickupLocal();
        $this->mailer->send($request->email, (new CustomerDocument(
            subject: $ar ? 'تم تأكيد حجزك ' . $request->reference : 'Your booking is confirmed ' . $request->reference,
            heading: $ar ? 'تم تأكيد الحجز' : 'Booking confirmed',
            customerName: $request->customer_name,
            paragraphs: [$ar
                ? 'شكراً لك، وصلنا الدفع وتم تأكيد حجزك. الفاتورة الضريبية مرفقة.'
                : 'Thank you, we received your payment and your booking is confirmed. Your tax invoice is attached.'],
            facts: [
                [$ar ? 'رقم الطلب' : 'Request no.', (string) $request->reference],
                [$ar ? 'السيارة' : 'Car', $request->car_name],
                [$ar ? 'الاستلام' : 'Pick-up', $pickup->format('Y-m-d H:i')],
                [$ar ? 'التأمين المسترد (عند الاستلام)' : 'Refundable deposit (at handover)', Currencies::format($request->deposit)],
            ],
            attachments: $attachments,
            label: 'Website request ' . $request->reference . ' (confirmed)',
            withTerms: true,
        ))->about($request));
    }

    /** Money arrived where it should not have: the office is emailed at once (and the bell shows it). */
    private function sendRefundAlert(int $id, string $problem, float $amount): void
    {
        $request = FareBookingRequest::query()->find($id);
        if ($request === null) {
            return;
        }
        $document = new CustomerDocument(
            subject: 'Payment received for website request ' . $request->reference . ' — refund or confirm by hand',
            heading: 'Payment needs your attention',
            customerName: 'team',
            paragraphs: ['A customer paid online, but ' . $problem . '. The money is on the order. Refund it, or check the car is free and confirm the booking by hand. The customer was NOT sent a confirmation.'],
            facts: [
                ['Request', (string) $request->reference],
                ['Car', $request->car_name],
                ['Pick-up', $request->pickupLocal()->format('D j M Y, H:i')],
                ['Paid', Currencies::format($amount)],
                ['Customer', $request->customer_name . ' · ' . $request->phone],
            ],
            attachments: [],
            label: 'Website request ' . $request->reference . ' (refund due)',
            withTerms: false,
            button: ['label' => 'Open the order', 'url' => url('/app/rental/order/' . (int) $request->rental_order_id)],
        );
        $config = RentalCatalogueConfiguration::current();
        $to = array_values(array_unique([...$this->notifyList($config), ...self::emails((string) ($config->manager_emails ?? ''))]));
        foreach ($to as $address) {
            $this->mailer->send($address, $document);
        }
    }

    // ── Helpers ──

    /** @return list<string> the office list (default info@wanaanbahrain.com) */
    public function notifyList(RentalCatalogueConfiguration $config): array
    {
        $list = self::emails((string) ($config->notify_emails ?? ''));

        return $list !== [] ? $list : [self::DEFAULT_NOTIFY_EMAIL];
    }

    /** @return list<string> valid addresses from a comma / space / line separated list, at most 10 */
    public static function emails(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $part) {
            $part = trim($part);
            if ($part !== '' && filter_var($part, FILTER_VALIDATE_EMAIL) !== false && ! in_array($part, $out, true)) {
                $out[] = $part;
            }
        }

        return array_slice($out, 0, 10);
    }

    /**
     * Run once the response has gone out, back inside this database — the
     * same pattern as {@see CustomerMailer::later()}, but for the office's own
     * emails, which do not depend on the customer-email switch.
     *
     * @param  Closure(): void  $send
     */
    private function afterResponse(Closure $send): void
    {
        $tenantPath = DB::getDefaultConnection() === 'tenant' ? config('database.connections.tenant.database') : null;

        defer(static function () use ($send, $tenantPath): void {
            $locale = app()->getLocale();
            app()->setLocale('en');
            try {
                $workspaces = app(WorkspaceManager::class);
                is_string($tenantPath) && $tenantPath !== ''
                    ? $workspaces->withTenant($tenantPath, $send)
                    : $workspaces->withMain($send);
            } catch (Throwable $e) {
                report($e);
            } finally {
                app()->setLocale($locale);
            }
        });
    }
}
