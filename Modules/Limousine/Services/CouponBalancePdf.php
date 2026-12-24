<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Settings\Setting;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Support\CouponBalance;

/**
 * The customer's ONE paper for everything they hold in coupons (2026-12-24).
 *
 * A customer with several coupons held several papers, each showing its own
 * part. After every use the office now sends this instead: one page with the
 * balance that is left today, where it came from and where it was used.
 *
 * The balance is the headline, and it is what can be spent TODAY: credit that
 * ran out is listed as run out, never added in. A coupon that was taken back
 * is left off the paper, unless some of it was spent first: that part is
 * listed, marked "Taken back", so the uses below it have a line to belong to
 * and the figures add up. The reason written on a coupon is a note for staff
 * and is not printed, as on the single coupon's paper ({@see CouponVoucherPdf}).
 */
final class CouponBalancePdf
{
    /**
     * @return array<string, mixed>
     */
    public function viewData(CouponBalance $holding): array
    {
        $lines = [];
        foreach ($holding->coupons()->sortBy('id') as $coupon) {
            /** @var LimoCoupon $coupon */
            $spent = CouponBalance::usedOf($coupon);
            if ($coupon->isVoided() && $spent <= 0.001) {
                continue;
            }

            $lines[] = [
                'code' => (string) $coupon->code,
                // A coupon the owner gave may name a trip, but that is a note
                // for staff: the customer's paper keeps a gift plain.
                'about' => $coupon->isGift() || trim((string) $coupon->leg_reference) === ''
                    ? (string) __('Credit from the company')
                    : (string) __('Cancelled trip :trip', ['trip' => (string) $coupon->leg_reference]),
                'on' => $coupon->created_at?->isoFormat('DD-MMM-YYYY') ?? '',
                // Of a coupon taken back, what the customer got is what they spent.
                'amount' => $coupon->isVoided() ? $spent : round((float) $coupon->amount, 3),
                'used' => $spent,
                'left' => CouponBalance::spendableOf($coupon),
                'until' => match (true) {
                    $coupon->isVoided() => (string) __('Taken back'),
                    $coupon->expires_at === null => (string) __('No limit'),
                    default => $coupon->expires_at->isoFormat('DD-MMM-YYYY'),
                },
                'expired' => ! $coupon->isVoided() && $coupon->isExpired() && CouponBalance::leftOf($coupon) > 0.001,
            ];
        }

        $balance = $holding->balance();

        return [
            'customerName' => $holding->name(),
            'customerPhone' => trim((string) ($holding->customer->phone ?? '')),
            'date' => Carbon::now()->isoFormat('DD-MMM-YYYY'),
            'balance' => $balance,
            'issued' => $holding->issued(),
            'used' => $holding->used(),
            'ranOut' => $holding->ranOut(),
            // In words: "No limit", one date, or the first date when the
            // parts end on different days (each line then says its own).
            'lastDay' => $holding->lastDayText(),
            'noLimit' => $holding->hasNoLimit(),
            'lastDaysDiffer' => $holding->lastDaysDiffer(),
            'endingFirst' => $holding->endingFirst(),
            'lines' => $lines,
            'uses' => $holding->uses(),
            'companyName' => (string) Setting::get('company.name', 'OpenERP'),
            'companyPhone' => (string) Setting::get('company.phone', ''),
            'companyEmail' => (string) Setting::get('company.email', ''),
            'logoPath' => $this->logoPath(),
            'logoScale' => $this->logoScale(),
        ];
    }

    /** Rendered PDF bytes. */
    public function render(CouponBalance $holding): string
    {
        return Pdf::loadView('limousine::coupon-balance-pdf', $this->viewData($holding))
            ->setPaper('a4')
            ->output();
    }

    /** Named by the day, so the copy sent after each use does not overwrite the one before. */
    public function filename(CouponBalance $holding): string
    {
        return 'coupon-balance-' . Carbon::now()->format('Y-m-d') . '.pdf';
    }

    /** Logo size as a percent of default, clamped to a sane 50–400 %. */
    private function logoScale(): int
    {
        $raw = (int) Setting::get('company.logo_scale', 100);

        return max(50, min(400, $raw > 0 ? $raw : 100));
    }

    /** Filesystem path to the company logo, or null when absent/missing. */
    private function logoPath(): ?string
    {
        $rel = Setting::get('company.logo');
        if (! is_string($rel) || $rel === '') {
            return null;
        }

        $disk = Storage::disk('public');

        return $disk->exists($rel) ? $disk->path($rel) : null;
    }
}
