<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Settings\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Modules\Limousine\Mail\CouponBalanceMail;
use Modules\Limousine\Mail\CouponVoucherMail;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Support\CouponBalance;

/**
 * Sends a customer their coupon, with the voucher attached.
 *
 * The address is passed IN rather than read from the customer, because the one
 * on file is often not the one that should get this: a booking is placed by
 * whoever happened to call, and the credit belongs to whoever paid. The office
 * is shown the address we hold, and corrects it when it is wrong.
 *
 * Whatever is finally used is written back to the customer, so the correction
 * only has to be made once — the next coupon, and the next, already know it.
 */
final class CouponSender
{
    /**
     * The address to offer for this coupon: the one it last went to, else the
     * customer's own. Blank when we hold none, which the caller reports rather
     * than sending into the dark.
     */
    public function suggestedEmail(LimoCoupon $coupon): string
    {
        $coupon->loadMissing('customer');

        $candidates = [
            $coupon->sent_to,
            $coupon->customer?->email,
            $coupon->customer?->service_email,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }

    /**
     * Send it, and remember that we did.
     *
     * @return array{email: string, resent: bool}
     */
    public function send(LimoCoupon $coupon, string $email): array
    {
        app(\App\Erp\Mail\CustomerMailer::class)->refuseWhileHeld();

        $coupon->loadMissing(['customer', 'redemptions']);

        $email = trim($email);
        $resent = $coupon->sent_at !== null;

        $pdf = app(CouponVoucherPdf::class);
        $company = (string) Setting::get('company.name', config('app.name'));

        Mail::to($email)->send(new CouponVoucherMail(
            coupon: $coupon,
            companyName: $company,
            remaining: $coupon->remaining(),
            pdf: $pdf->render($coupon),
            filename: $pdf->filename($coupon),
        ));

        $coupon->forceFill([
            'sent_at' => Carbon::now(),
            'sent_to' => $email,
        ])->save();

        // Learned for next time: the address the office corrected to is the one
        // this customer should be reached at.
        $customer = $coupon->customer;
        if ($customer !== null && trim((string) $customer->email) === '') {
            $customer->forceFill(['email' => $email])->save();
        }

        return ['email' => $email, 'resent' => $resent];
    }

    /**
     * The address to offer for a customer's balance: where their paper last
     * went, else the customer's own. Blank when we hold none.
     */
    public function suggestedBalanceEmail(CouponBalance $holding): string
    {
        $candidates = [
            $holding->sentTo(),
            $holding->customer?->email,
            $holding->customer?->service_email,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }

    /**
     * Send a customer ONE paper for everything they hold (2026-12-24), and
     * remember that we did: every coupon of theirs that still stands is marked
     * as sent, so the list can say whether the copy they hold is up to date
     * ({@see CouponBalance::changedSinceSent()}).
     *
     * @return array{email: string, resent: bool}
     */
    public function sendBalance(CouponBalance $holding, string $email): array
    {
        app(\App\Erp\Mail\CustomerMailer::class)->refuseWhileHeld();

        $email = trim($email);
        $resent = $holding->sentAt() !== null;

        $pdf = app(CouponBalancePdf::class);

        Mail::to($email)->send(new CouponBalanceMail(
            customerName: $holding->name(),
            balance: $holding->balance(),
            lastDay: $holding->lastDayText(),
            noLimit: $holding->hasNoLimit(),
            pdf: $pdf->render($holding),
            filename: $pdf->filename($holding),
            // Followed under the newest coupon that still stands: the email
            // needs one record to be about, and a balance is not a record.
            about: $holding->coupons()->first(static fn (LimoCoupon $coupon): bool => ! $coupon->isVoided()),
        ));

        $now = Carbon::now();
        foreach ($holding->coupons() as $coupon) {
            if (! $coupon->isVoided()) {
                $coupon->forceFill(['sent_at' => $now, 'sent_to' => $email])->save();
            }
        }

        // Learned for next time, as for a single coupon.
        $customer = $holding->customer;
        if ($customer !== null && trim((string) $customer->email) === '') {
            $customer->forceFill(['email' => $email])->save();
        }

        return ['email' => $email, 'resent' => $resent];
    }
}
