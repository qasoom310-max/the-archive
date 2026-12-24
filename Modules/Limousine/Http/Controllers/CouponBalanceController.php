<?php

declare(strict_types=1);

namespace Modules\Limousine\Http\Controllers;

use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Modules\Limousine\Services\CouponBalancePdf;
use Modules\Limousine\Support\CouponBalance;

/**
 * Download a customer's coupon balance: the one paper for everything they
 * hold ({@see CouponBalancePdf}).
 *
 * Staff-only, like the single coupon's paper: it is handed over or emailed by
 * the office, so there is no public link to guess at. The same document goes
 * out as the mail attachment.
 */
final class CouponBalanceController
{
    public function __invoke(int $customer, CouponBalancePdf $pdf): Response
    {
        app(AccessControl::class)->authorize(Auth::user(), AccessControl::COUPON_OPENED_WITH, Permission::Read);

        $holding = CouponBalance::ofCustomer($customer);
        abort_if($holding === null, 404);

        return response($pdf->render($holding), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $pdf->filename($holding) . '"',
        ]);
    }
}
