<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Mail\CustomerDocument;
use App\Erp\Mail\CustomerMailer;
use App\Erp\Money\Currencies;
use Illuminate\Support\Collection;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Limousine\Support\CouponBalance;

/**
 * Emails the customer each limousine document as it is made:
 *
 * - a new quotation → the quotation;
 * - a new invoice (a booking, or a quote turned into a bill) → the invoice,
 *   plus its receipts when part or all of it is already paid;
 * - money received later → the receipt, plus the invoice as it now stands.
 *
 * Only when Settings → "Email documents to customers" is on for this database,
 * only to a customer with an email address, and always after the response
 * ({@see CustomerMailer::later()}) so Save is never slowed down or broken by
 * the mail server. Imports never call this, so history is never mailed out.
 */
final class CustomerDocumentEmails
{
    public function __construct(private readonly CustomerMailer $mailer) {}

    public function quotationCreated(int $quotationId, bool $now = false): void
    {
        $this->mailer->later(function () use ($quotationId): void {
            $quote = LimoQuotation::query()->with('customer')->find($quotationId);
            if ($quote === null) {
                return;
            }

            $pdf = app(QuotationPdf::class);
            $reference = (string) $quote->reference;
            $facts = [[__('Quotation no.'), $reference]];
            if ($quote->quote_date !== null) {
                $facts[] = [__('Date'), $quote->quote_date->format('j M Y')];
            }
            if ($quote->valid_until !== null) {
                $facts[] = [__('Valid until'), $quote->valid_until->format('j M Y')];
            }
            if ((float) $quote->fare > 0) {
                $facts[] = [__('Total'), Currencies::format((float) $quote->fare)];
            }

            $this->mailer->send($this->addressOf($quote->customer), CustomerDocument::fromTemplate(
                type: 'quotation',
                customerName: (string) ($quote->customer->name ?? ''),
                vars: [
                    'reference' => $reference,
                    'total' => Currencies::format((float) $quote->fare),
                    'valid_until' => $quote->valid_until?->format('j M Y') ?? '',
                ],
                facts: $facts,
                attachments: [['data' => $pdf->render($quote), 'name' => $pdf->filename($quote)]],
                label: __('Quotation') . ' ' . $reference,
            )->about($quote));
        }, $now);
    }

    public function invoiceIssued(int $invoiceId, bool $now = false): void
    {
        $this->mailer->later(function () use ($invoiceId): void {
            $invoice = LimoInvoice::query()->with(['customer', 'booking'])->find($invoiceId);
            if ($invoice === null) {
                return;
            }

            $receipts = $this->receiptsOf($invoice);
            $paid = (float) $invoice->amount_paid > 0.0005 || $receipts->isNotEmpty();

            $state = ! $paid ? 'unpaid' : ($invoice->balance() <= 0.0005 ? 'paid' : 'part');

            $this->sendInvoiceEmail($invoice, $receipts, $state);
        }, $now);
    }

    /**
     * $to sends to that address instead of the customer's own (a website
     * booking: the email the customer typed at checkout).
     */
    public function paymentReceived(int $receiptId, bool $now = false, ?string $to = null): void
    {
        $this->mailer->later(function () use ($receiptId, $to): void {
            $receipt = LimoReceipt::query()->with(['customer', 'invoice'])->find($receiptId);
            if ($receipt === null) {
                return;
            }

            $invoice = $receipt->invoice;
            $receiptPdf = app(LimoReceiptPdf::class);
            $reference = (string) $receipt->reference;

            $attachments = [['data' => $receiptPdf->render($receipt), 'name' => $receiptPdf->filename($receipt)]];
            $facts = [
                [__('Receipt no.'), $reference],
                [__('Amount received'), Currencies::format((float) $receipt->amount)],
            ];

            if ($invoice !== null) {
                $invoicePdf = app(LimoInvoicePdf::class);
                $attachments[] = ['data' => $invoicePdf->render($invoice), 'name' => $invoicePdf->filename($invoice)];
                $facts[] = [__('Invoice no.'), (string) $invoice->reference];
                $facts[] = [__('Balance due'), Currencies::format(max(0.0, $invoice->balance()))];
            }

            $customer = $receipt->customer ?? $invoice?->customer;
            $booking = $receipt->booking ?? $invoice?->booking;

            $this->mailer->send($to !== null && trim($to) !== '' ? $to : $this->addressOf($customer, $booking), CustomerDocument::fromTemplate(
                type: 'receipt',
                customerName: (string) ($customer->name ?? ''),
                vars: [
                    'reference' => $reference,
                    'amount' => Currencies::format((float) $receipt->amount),
                    'invoice' => (string) ($invoice->reference ?? ''),
                    'balance' => $invoice !== null ? Currencies::format(max(0.0, $invoice->balance())) : '',
                ],
                facts: $facts,
                attachments: $attachments,
                label: __('Receipt') . ' ' . $reference,
            )->about($receipt));
        }, $now);
    }

    /**
     * A car and a driver were put on a trip: tell the customer who is coming,
     * how to reach them and which car to look for. Sent to the customer's
     * service email (else their general one), with no attachments.
     */
    public function driverAssigned(int $legId, bool $now = false): void
    {
        $this->mailer->later(function () use ($legId): void {
            $leg = LimoLeg::query()->with('legable.customer')->find($legId);
            $booking = $leg?->legable;
            if ($leg === null || ! $booking instanceof LimoBooking || ! $leg->hasCarAndDriver()) {
                return;
            }

            $car = $leg->carForCustomer();
            $driver = LimoDriver::query()->find($leg->driver_id);
            if ($car === null || $driver === null) {
                return;
            }

            $customer = $booking->customer;
            $passenger = trim((string) $booking->pax_name);
            $reference = (string) $leg->reference;

            $facts = [[__('Trip no.'), $reference]];
            if ($leg->start_at !== null) {
                $facts[] = [__('Pick-up'), $leg->start_at->format('D j M Y, H:i')];
            }
            foreach ([[__('Pick up'), $leg->from_location], [__('Drop off'), $leg->to_location]] as [$label, $place]) {
                if (trim((string) $place) !== '') {
                    $facts[] = [$label, trim((string) $place)];
                }
            }
            if ($passenger !== '' && $passenger !== trim((string) ($customer->name ?? ''))) {
                $facts[] = [__('Passenger'), $passenger];
            }
            $facts[] = [__('Driver'), trim((string) $driver->name)];
            if (trim((string) $driver->phone) !== '') {
                $facts[] = [__("Driver's phone"), trim((string) $driver->phone)];
            }
            $facts[] = [__('Car'), $car['car']];
            if ($car['plate'] !== '') {
                $facts[] = [__('Plate no.'), $car['plate']];
            }

            $this->mailer->send($this->serviceAddressOf($customer, $booking), CustomerDocument::fromTemplate(
                type: 'driver_assigned',
                customerName: (string) ($customer->name ?? ''),
                vars: [
                    'reference' => $reference,
                    'pickup_time' => $leg->start_at?->format('D j M Y, H:i') ?? '',
                    'driver' => trim((string) $driver->name),
                    'driver_phone' => trim((string) $driver->phone),
                    'car' => $car['car'],
                    'plate' => $car['plate'],
                ],
                facts: $facts,
                attachments: [],
                label: __('Trip') . ' ' . $reference,
                withTerms: false,
            )->about($booking));
        }, $now);
    }

    /**
     * The driver pressed Start trip on his link: he is on the way. Same
     * address and facts as {@see driverAssigned}, no attachments.
     */
    public function driverOnTheWay(int $legId, bool $now = false): void
    {
        $this->mailer->later(function () use ($legId): void {
            $leg = LimoLeg::query()->with('legable.customer')->find($legId);
            $booking = $leg?->legable;
            if ($leg === null || ! $booking instanceof LimoBooking) {
                return;
            }

            $car = $leg->carForCustomer() ?? ['car' => trim((string) $leg->vehicle), 'plate' => ''];
            $driver = $leg->driver_id !== null ? LimoDriver::query()->find($leg->driver_id) : null;
            $customer = $booking->customer;
            $reference = (string) $leg->reference;
            $name = trim((string) ($driver->name ?? $leg->driver ?? ''));
            $phone = trim((string) ($driver->phone ?? ''));

            $facts = [[__('Trip no.'), $reference]];
            if ($leg->start_at !== null) {
                $facts[] = [__('Pick-up'), $leg->start_at->format('D j M Y, H:i')];
            }
            if ($name !== '') {
                $facts[] = [__('Driver'), $name];
            }
            if ($phone !== '') {
                $facts[] = [__("Driver's phone"), $phone];
            }
            if ($car['car'] !== '') {
                $facts[] = [__('Car'), $car['car']];
            }
            if ($car['plate'] !== '') {
                $facts[] = [__('Plate no.'), $car['plate']];
            }

            $this->mailer->send($this->serviceAddressOf($customer, $booking), CustomerDocument::fromTemplate(
                type: 'driver_on_the_way',
                customerName: (string) ($customer->name ?? ''),
                vars: [
                    'reference' => $reference,
                    'pickup_time' => $leg->start_at?->format('D j M Y, H:i') ?? '',
                    'driver' => $name,
                    'driver_phone' => $phone,
                    'car' => $car['car'],
                    'plate' => $car['plate'],
                ],
                facts: $facts,
                attachments: [],
                label: __('Trip') . ' ' . $reference,
                withTerms: false,
            )->about($booking));
        }, $now);
    }

    /**
     * About an hour before a trip: the booking still owes money, so remind the
     * customer how much is left. No attachments, no terms. $to as above.
     */
    public function balanceReminder(int $legId, ?string $to = null, bool $now = false): void
    {
        $this->mailer->later(function () use ($legId, $to): void {
            $leg = LimoLeg::query()->with('legable.customer')->find($legId);
            $booking = $leg?->legable;
            if ($leg === null || ! $booking instanceof LimoBooking) {
                return;
            }

            $owed = $booking->amountOwed();
            if ($owed <= 0.0005) {
                return;
            }

            $customer = $booking->customer;
            $reference = (string) $leg->reference;
            $total = Currencies::format($booking->netAmount());
            $paid = Currencies::format($booking->amountReceived());
            $balance = Currencies::format($owed);

            $facts = [[__('Trip no.'), $reference]];
            if ($leg->start_at !== null) {
                $facts[] = [__('Pick-up'), $leg->start_at->format('D j M Y, H:i')];
            }
            foreach ([[__('Pick up'), $leg->from_location], [__('Drop off'), $leg->to_location]] as [$label, $place]) {
                if (trim((string) $place) !== '') {
                    $facts[] = [$label, trim((string) $place)];
                }
            }
            $facts[] = [__('Total'), $total];
            $facts[] = [__('Paid'), $paid];
            $facts[] = [__('Balance due'), $balance];

            $address = $to !== null && trim($to) !== '' ? $to : $this->addressOf($customer, $booking);

            $this->mailer->send($address, CustomerDocument::fromTemplate(
                type: 'balance_reminder',
                customerName: (string) ($customer->name ?? ''),
                vars: [
                    'reference' => $reference,
                    'booking' => (string) $booking->reference,
                    'pickup_time' => $leg->start_at?->format('D j M Y, H:i') ?? '',
                    'total' => $total,
                    'paid' => $paid,
                    'balance' => $balance,
                ],
                facts: $facts,
                attachments: [],
                label: __('Balance reminder') . ' ' . $reference,
                withTerms: false,
            )->about($booking));
        }, $now);
    }

    /**
     * Trips of ONE booking were cancelled (one trip from the list, or the
     * whole booking): one email saying which, and what happens to the money
     * — refund due, coupon (attached), payment kept, or nothing was paid.
     * Legs that turn out not to be cancelled by the time it runs are left
     * out, and nothing is sent when none is left.
     *
     * @param  list<int>  $legIds
     */
    public function tripsCancelled(array $legIds, bool $now = false): void
    {
        if ($legIds === []) {
            return;
        }

        $this->mailer->later(function () use ($legIds): void {
            $legs = LimoLeg::query()
                ->with('legable.customer')
                ->whereKey($legIds)
                ->where('status', LimoLeg::STATUS_CANCELLED)
                ->orderBy('sequence')
                ->orderBy('id')
                ->get();
            $booking = $legs->first()?->legable;
            if (! $booking instanceof LimoBooking) {
                return;
            }
            // One booking per email: a stray leg of another booking is dropped.
            $legs = $legs->filter(static fn (LimoLeg $leg): bool => $leg->legable_id === $booking->id
                && $leg->legable_type === $booking->getMorphClass())->values();

            $coupons = LimoCoupon::query()->whereIn('limo_leg_id', $legs->modelKeys())->get()->keyBy('limo_leg_id');
            $customer = $booking->customer;
            $many = $legs->count() > 1;
            $numbers = $legs->map(static fn (LimoLeg $leg): string => (string) $leg->reference)->implode(', ');
            $reference = $many ? (string) $booking->reference : $numbers;

            $facts = [];
            if ($many) {
                $facts[] = [__('Booking'), (string) $booking->reference];
            }
            $outcomes = [];
            foreach ($legs as $leg) {
                $outcome = (string) ($leg->refund_outcome ?? LimoLeg::REFUND_NONE);
                $outcomes[] = $outcome;
                $coupon = $coupons->get($leg->id);
                $money = match ($outcome) {
                    LimoLeg::REFUND_REFUNDED => __('Refund due: :amount', ['amount' => Currencies::format((float) $leg->refund_amount)]),
                    LimoLeg::REFUND_COUPON => __('Coupon :code: :amount', ['code' => (string) ($coupon->code ?? ''), 'amount' => Currencies::format((float) $leg->refund_amount)]),
                    LimoLeg::REFUND_FORFEITED => __('Payment kept'),
                    default => '',
                };

                $when = $leg->start_at?->format('D j M Y, H:i') ?? '';
                $route = implode(' → ', array_filter([trim((string) $leg->from_location), trim((string) $leg->to_location)], static fn (string $p): bool => $p !== ''));

                if ($many) {
                    $line = implode(' · ', array_filter([$when, $route, $money], static fn (string $p): bool => $p !== ''));
                    $facts[] = [__('Trip :trip', ['trip' => (string) $leg->reference]), $line !== '' ? $line : __('Cancelled')];

                    continue;
                }

                $facts[] = [__('Trip no.'), (string) $leg->reference];
                if ($when !== '') {
                    $facts[] = [__('Pick-up'), $when];
                }
                foreach ([[__('Pick up'), $leg->from_location], [__('Drop off'), $leg->to_location]] as [$label, $place]) {
                    if (trim((string) $place) !== '') {
                        $facts[] = [$label, trim((string) $place)];
                    }
                }
                if ($money !== '') {
                    $facts[] = [__('Payment'), $money];
                }
            }

            $kinds = array_values(array_unique($outcomes));
            $state = match (true) {
                $kinds === [LimoLeg::REFUND_REFUNDED] => 'refunded',
                $kinds === [LimoLeg::REFUND_COUPON] => 'coupon',
                $kinds === [LimoLeg::REFUND_FORFEITED] => 'kept',
                $kinds === [LimoLeg::REFUND_NONE] || $kinds === [] => 'none',
                default => 'mixed',
            };
            // One coupon covering several trips can't be named in one line.
            if ($state === 'coupon' && $coupons->count() !== 1) {
                $state = 'mixed';
            }

            // One balance per customer (2026-12-24): the customer gets ONE
            // paper with everything they hold, the new coupons included, not
            // a paper per cancelled trip. A booking with nobody on it has no
            // balance to show, so its coupons still go out one paper each;
            // so does a coupon that cannot be spent (out of date the day it
            // was made, on a very old booking): a paper saying "balance 0"
            // would tell the customer nothing about it.
            $holding = $coupons->isNotEmpty() && $booking->customer_id !== null
                ? CouponBalance::ofCustomer((int) $booking->customer_id)
                : null;
            if ($holding !== null && $holding->balance() <= 0.001) {
                $holding = null;
            }
            $attachments = [];
            if ($holding !== null) {
                $paper = app(CouponBalancePdf::class);
                $attachments[] = ['data' => $paper->render($holding), 'name' => $paper->filename($holding)];
                $facts[] = [__('Coupon balance'), Currencies::format($holding->balance())];
            } else {
                $pdf = app(CouponVoucherPdf::class);
                foreach ($coupons as $coupon) {
                    $attachments[] = ['data' => $pdf->render($coupon), 'name' => $pdf->filename($coupon)];
                }
            }
            $first = $coupons->first();
            $refund = (float) $legs->where('refund_outcome', LimoLeg::REFUND_REFUNDED)->sum('refund_amount');

            $address = $this->addressOf($customer, $booking);
            $sent = $this->mailer->send($address, CustomerDocument::fromTemplate(
                type: 'trip_cancelled',
                customerName: (string) ($customer->name ?? ''),
                vars: [
                    'reference' => $reference,
                    'trips' => $numbers,
                    'refund' => Currencies::format($refund),
                    'coupon' => (string) ($first->code ?? ''),
                    'value' => $first !== null ? Currencies::format((float) $first->amount) : '',
                    'payment_state' => $state,
                ],
                facts: $facts,
                attachments: $attachments,
                label: __('Booking') . ' ' . (string) $booking->reference,
                withTerms: false,
                callout: $state === 'coupon' && $first !== null
                    ? ['title' => (string) $first->code, 'lines' => [
                        __('Value: :amount', ['amount' => Currencies::format((float) $first->amount)]),
                        $first->expires_at !== null
                            ? __('Valid until :date', ['date' => $first->expires_at->format('d-M-Y')])
                            : __('No last day'),
                    ]]
                    : null,
            )->about($booking));

            // The coupon went out with it, so the Coupons page shows it as sent.
            // The balance paper shows every coupon the customer holds, so each
            // one that still stands is marked, as "Email the customer their
            // new balance" does: the list can then say the copy is up to date.
            if ($sent) {
                $shown = $holding !== null
                    ? $holding->coupons()->reject(static fn (LimoCoupon $coupon): bool => $coupon->isVoided())
                    : $coupons;
                foreach ($shown as $coupon) {
                    $coupon->forceFill(['sent_at' => now(), 'sent_to' => trim((string) $address)])->save();
                }
            }
        }, $now);
    }

    /**
     * @param  Collection<int, LimoReceipt>  $receipts
     * @param  'paid'|'part'|'unpaid'        $state
     */
    private function sendInvoiceEmail(LimoInvoice $invoice, Collection $receipts, string $state): void
    {
        $invoicePdf = app(LimoInvoicePdf::class);
        $receiptPdf = app(LimoReceiptPdf::class);
        $reference = (string) $invoice->reference;

        $attachments = [['data' => $invoicePdf->render($invoice), 'name' => $invoicePdf->filename($invoice)]];
        foreach ($receipts as $receipt) {
            $attachments[] = ['data' => $receiptPdf->render($receipt), 'name' => $receiptPdf->filename($receipt)];
        }

        $facts = [[__('Invoice no.'), $reference]];
        if ($invoice->booking !== null) {
            $facts[] = [__('Booking'), (string) $invoice->booking->reference];
        }
        $facts[] = [__('Total'), Currencies::format((float) $invoice->total)];
        $facts[] = [__('Paid'), Currencies::format((float) $invoice->amount_paid)];
        $facts[] = [__('Balance due'), Currencies::format(max(0.0, $invoice->balance()))];

        $this->mailer->send($this->addressOf($invoice->customer, $invoice->booking), CustomerDocument::fromTemplate(
            type: 'invoice',
            customerName: (string) ($invoice->customer->name ?? ''),
            vars: [
                'reference' => $reference,
                'total' => Currencies::format((float) $invoice->total),
                'paid' => Currencies::format((float) $invoice->amount_paid),
                'balance' => Currencies::format(max(0.0, $invoice->balance())),
                'payment_state' => $state,
            ],
            facts: $facts,
            attachments: $attachments,
            label: __('Tax Invoice') . ' ' . $reference,
        )->about($invoice));
    }

    /**
     * The receipts behind an invoice: those written against it, and those
     * written against its booking (an advance taken with the booking).
     *
     * @return Collection<int, LimoReceipt>
     */
    private function receiptsOf(LimoInvoice $invoice): Collection
    {
        return LimoReceipt::query()
            ->where(function ($q) use ($invoice): void {
                $q->where('invoice_id', $invoice->id);
                if ($invoice->booking_id !== null) {
                    $q->orWhere('booking_id', $invoice->booking_id);
                }
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * Billing goes to the customer's general email, else their service email,
     * else the Email typed on the booking itself (a customer with no email on
     * file whose address was only typed on the booking page).
     */
    public function addressOf(?LimoCustomer $customer, ?LimoBooking $booking = null): ?string
    {
        $email = trim((string) ($customer->email ?? ''));
        if ($email !== '') {
            return $email;
        }

        return $customer?->serviceEmail() ?? self::bookingEmail($booking);
    }

    /**
     * Trip news (driver details, driver on the way) goes to the customer's
     * service email, else their general one, else the booking's own Email.
     */
    public function serviceAddressOf(?LimoCustomer $customer, ?LimoBooking $booking = null): ?string
    {
        return $customer?->serviceEmail() ?? self::bookingEmail($booking);
    }

    private static function bookingEmail(?LimoBooking $booking): ?string
    {
        $email = trim((string) ($booking->email ?? ''));

        return $email !== '' ? $email : null;
    }
}
