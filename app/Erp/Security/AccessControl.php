<?php

declare(strict_types=1);

namespace App\Erp\Security;

use App\Models\Auth\ModelAccess;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resolves ir_model_access rules. Mirrors Odoo's ACL semantics:
 *  - an `is_admin` user bypasses every check (superuser) — UNLESS they are an
 *    Administrator narrowed to specific apps ({@see User::adminAppScope()}),
 *    in which case the bypass only covers models belonging to those apps;
 *    a super admin is never narrowed, regardless of that column;
 *  - otherwise access is granted only if some rule for the model — owned
 *    by one of the user's groups, or global (null group) — grants the
 *    requested permission. No rule = no access (deny by default).
 */
final class AccessControl
{
    public function allows(?Authenticatable $user, string $modelKey, Permission $permission): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if (in_array($modelKey, self::RENT_FARES_MODELS, true)) {
            return $this->rentFares($user, $modelKey, $permission);
        }

        if ($modelKey === self::MONEY_TO_PAY_MODEL) {
            // Read only. The page writes its own payments and cancels them with
            // a reason; the generic list and form engine may never add, change
            // or delete one.
            return $permission === Permission::Read && $user->canConfirmPayments();
        }

        if ($modelKey === self::CAR_INSTALLMENTS_MODEL) {
            // Read only. Answering a car, marking an installment paid and
            // taking a payment back are the page's own buttons, each with its
            // own check; the generic list and form engine may never add,
            // change or delete one.
            return $permission === Permission::Read && $user->canConfirmPayments();
        }

        if ($modelKey === self::COUPON_MODEL) {
            // Read only. Giving, using, sending and taking back a coupon are the
            // page's own buttons, each with its own check; the generic list and
            // form engine may never add, change or delete one.
            return $permission === Permission::Read
                && $this->allows($user, self::COUPON_OPENED_WITH, Permission::Read);
        }

        if ($user->isAdmin()) {
            return $user->mayAdministerApp($this->moduleOf($modelKey));
        }

        $groupIds = $user->groups()->pluck('res_groups.id')->all();

        return ModelAccess::query()
            ->where('model', $modelKey)
            ->where($permission->value, true)
            ->where(function (Builder $query) use ($groupIds): void {
                $query->whereNull('group_id');

                if ($groupIds !== []) {
                    $query->orWhereIn('group_id', $groupIds);
                }
            })
            ->exists();
    }

    /**
     * Rent Car Fares and its lists follow the owner's rule (2026-12-06), not the
     * per-app access grid: anyone who may open Rent Car Fares (report page
     * `rent_fares`) may LOOK; only the people with "Can change Rent Car Fares"
     * ticked in Settings → Users (and admins of Rent A Car) may change anything.
     * The car suppliers (names, phones, their prices) are for those people only.
     */
    public const RENT_FARES_MODELS = ['rental.fare_car', 'rental.delivery_place', 'rental.extra', 'rental.supplier'];

    /**
     * Limousine → Money to pay (who is waiting for money from us, and paying
     * them) is for the owner and the accountant only: not other admins, and
     * not anyone a group rule or an app grant would otherwise let in. So its
     * tab, its pages and its downloads all answer to this one rule.
     */
    public const MONEY_TO_PAY_MODEL = 'limousine.money_to_pay';

    /**
     * Rent A Car → Car installments (how each owned car was bought, what is
     * still to pay, and marking an installment paid) is for the owner and the
     * accountant only, like Money to pay: not other admins, and not anyone a
     * group rule or an app grant would otherwise let in.
     */
    public const CAR_INSTALLMENTS_MODEL = 'rental.car_installments';

    /**
     * Limousine → Coupons has a tab of its own and no access rows of its own:
     * whoever may open bookings may open it, because the page is guarded by the
     * bookings key. So the tab, the search and a download of the list can never
     * show the page to someone the page itself would turn away, and a stray
     * access row for coupons opens nothing.
     */
    public const COUPON_MODEL = 'limousine.coupon';

    /** The key the Coupons page is guarded by. */
    public const COUPON_OPENED_WITH = 'limousine.booking';

    private function rentFares(User $user, string $modelKey, Permission $permission): bool
    {
        if ($user->canEditRentFares()) {
            return true;
        }
        if ($permission !== Permission::Read || $modelKey === 'rental.supplier') {
            return false;
        }

        return $user->seesReportPage('rent_fares');
    }

    public function denies(?Authenticatable $user, string $modelKey, Permission $permission): bool
    {
        return ! $this->allows($user, $modelKey, $permission);
    }

    /**
     * Throw (→ HTTP 403 via the exception handler) unless granted.
     *
     * @throws AuthorizationException
     */
    public function authorize(?Authenticatable $user, string $modelKey, Permission $permission): void
    {
        if ($this->denies($user, $modelKey, $permission)) {
            throw new AuthorizationException("Forbidden: {$permission->name} on {$modelKey}.");
        }
    }

    /**
     * The owning app of a model key — every key in the registry is
     * `<module>.<name>` (e.g. "pos.order", "rental.invoice"), the same
     * convention {@see \App\Erp\Admin\UserProvisioner::grantApps()} relies on.
     */
    private function moduleOf(string $modelKey): string
    {
        $module = strstr($modelKey, '.', true);

        return $module === false ? $modelKey : $module;
    }
}
