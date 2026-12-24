<?php

declare(strict_types=1);

namespace Modules\Rental\Support;

use App\Erp\Notifications\NotificationItem;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Schema;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\RentalMaintenance;
use Modules\Rental\Services\FareSeoDrafts;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Services\CarInstallmentReminders;

/**
 * The car-rental module's contribution to the top-bar notification bell. Each
 * alert is role-gated and derived live, so it disappears once acted on.
 */
final class RentalNotifications
{
    /**
     * @return list<NotificationItem>
     */
    public function for(Authenticatable $user): array
    {
        if (! $user instanceof User) {
            return [];
        }

        $items = [];

        // Managers — maintenance work orders awaiting approval, and cars whose
        // registration / insurance need renewing.
        if ($user->canApproveMaintenance()) {
            $pending = RentalMaintenance::query()
                ->where('status', RentalMaintenance::STATUS_PENDING)
                ->get(['id', 'priority']);
            if ($pending->isNotEmpty()) {
                $critical = $pending->contains(fn (RentalMaintenance $m): bool => $m->priority === RentalMaintenance::PRIORITY_CRITICAL);
                $items[] = new NotificationItem(
                    title: __('Work orders awaiting approval'),
                    description: __(':count awaiting your approval', ['count' => $pending->count()]),
                    url: url('/app/rental/maintenance?tab=pending'),
                    level: $critical ? 'critical' : 'warning',
                    group: __('Maintenance'),
                );
            }

            // Owned cars only — outside (rented-in) cars' papers are the
            // outside owner's responsibility, not ours.
            $horizon = now()->addDays(Vehicle::RENEWAL_REMINDER_DAYS)->toDateString();
            $cars = Vehicle::query()
                ->owned()
                ->where('active', true)
                ->where(function ($q) use ($horizon): void {
                    $q->whereNull('registration_expiry')
                        ->orWhereNull('insurance_expiry')
                        ->orWhereDate('registration_expiry', '<=', $horizon)
                        ->orWhereDate('insurance_expiry', '<=', $horizon);
                })
                ->get(['id', 'registration_expiry', 'insurance_expiry']);
            if ($cars->isNotEmpty()) {
                $expired = $cars->contains(fn (Vehicle $v): bool => $v->needsRenewal());
                $items[] = new NotificationItem(
                    title: __('Cars need paper renewal'),
                    description: __(':count expired or expiring soon', ['count' => $cars->count()]),
                    url: url('/app/rental'),
                    level: $expired ? 'critical' : 'warning',
                    group: __('Cars'),
                );
            }

            // Returned cars still inside the deposit hold whose traffic fines
            // haven't been checked yet. Staff must confirm a fine (or none)
            // before the hold elapses and the deposit is settled.
            $finesWindow = now()->subDays(RentalOrder::DEPOSIT_HOLD_DAYS)->toDateString();
            $finesDue = RentalOrder::query()
                ->where('deposit', '>', 0)
                ->where('deposit_status', RentalOrder::DEPOSIT_HELD)
                ->whereNotNull('returned_at')
                ->whereNull('fines_checked_at')
                ->whereDate('returned_at', '>', $finesWindow)
                ->count();
            if ($finesDue > 0) {
                $items[] = new NotificationItem(
                    title: __('Check cars for traffic fines'),
                    description: __(':count to check before the deposit hold ends', ['count' => $finesDue]),
                    url: url('/app/rental'),
                    level: 'warning',
                    group: __('Traffic fines'),
                );
            }
        }

        // Accountants / super-admin — deposits past their hold, ready to refund.
        if ($user->canConfirmPayments()) {
            $due = RentalOrder::query()
                ->where('deposit', '>', 0)
                ->where('deposit_status', RentalOrder::DEPOSIT_HELD)
                ->whereNotNull('returned_at')
                ->whereDate('returned_at', '<=', now()->subDays(RentalOrder::DEPOSIT_HOLD_DAYS)->toDateString())
                ->count();
            if ($due > 0) {
                $items[] = new NotificationItem(
                    title: __('Deposits to refund'),
                    description: __(':count ready to refund', ['count' => $due]),
                    url: url('/app/rental'),
                    level: 'warning',
                    group: __('Deposits'),
                );
            }

            // Held deposits whose return flagged damage / extra / fuel charges —
            // the accountant should review a possible deduction (surfaced as soon
            // as it's recorded, not only once the hold elapses).
            $flagged = RentalOrder::query()
                ->where('deposit', '>', 0)
                ->where('deposit_status', RentalOrder::DEPOSIT_HELD)
                ->whereNotNull('returned_at')
                ->where(function ($q): void {
                    $q->where('has_damage', true)
                        ->orWhere('extra_charge', '>', 0)
                        ->orWhere('fuel_charge', '>', 0);
                })
                ->count();
            if ($flagged > 0) {
                $items[] = new NotificationItem(
                    title: __('Deposits with damage / charges'),
                    description: __(':count to review before refund', ['count' => $flagged]),
                    url: url('/app/rental'),
                    level: 'warning',
                    group: __('Deposits'),
                );
            }

            // Car installments to pay today or late: the same list the morning
            // email carries. Gone once each is marked Paid on the page.
            $installments = app(CarInstallmentReminders::class)->due();
            if ($installments !== []) {
                $late = count(array_filter($installments, static fn (array $row): bool => $row['late'] > 0));
                $items[] = new NotificationItem(
                    title: __('Car installments to pay'),
                    description: $late > 0
                        ? __(':count to pay, late: :late', ['count' => count($installments), 'late' => $late])
                        : __(':count to pay today', ['count' => count($installments)]),
                    url: url('/app/rental/car_installments'),
                    level: $late > 0 ? 'critical' : 'warning',
                    group: __('Car installments'),
                );
            }
        }

        // The requester — the outcome (approved / declined) of work orders they
        // raised, for 30 days after they're decided.
        $mine = RentalMaintenance::query()
            ->where('requested_by_user_id', $user->getKey())
            ->whereIn('status', [RentalMaintenance::STATUS_APPROVED, RentalMaintenance::STATUS_DECLINED])
            ->whereDate('created_at', '>=', now()->subDays(30)->toDateString())
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'reference', 'status']);
        foreach ($mine as $m) {
            $approved = $m->status === RentalMaintenance::STATUS_APPROVED;
            $items[] = new NotificationItem(
                title: $approved ? __('Your work order was approved') : __('Your work order was declined'),
                description: (string) $m->reference,
                url: url('/app/rental/maintenance/' . $m->id),
                level: $approved ? 'info' : 'warning',
                group: __('Your requests'),
            );
        }

        // Rent A Car staff who handle orders — booking requests from the website
        // waiting for a confirm or decline (step 4). One line with the count; the
        // phone pop-up follows the bell. Gone once each is handled.
        if (Schema::hasTable('rental_fare_booking_requests')
            && app(\App\Erp\Security\AccessControl::class)->allows($user, 'rental.order', \App\Erp\Security\Permission::Write)) {
            $waiting = \Modules\Rental\Models\FareBookingRequest::query()
                ->where('status', \Modules\Rental\Models\FareBookingRequest::STATUS_RECEIVED)
                ->orderBy('id')->get(['id', 'rental_order_id', 'created_at']);
            if ($waiting->isNotEmpty()) {
                $first = $waiting->first();
                $late = $waiting->contains(fn ($r): bool => $r->created_at !== null && $r->created_at->lt(now()->subMinutes(\Modules\Rental\Services\FareBookingRequests::REMIND_AFTER_MINUTES)));
                $items[] = new NotificationItem(
                    title: __('Website booking requests waiting'),
                    description: __(':count waiting for you to confirm or decline', ['count' => $waiting->count()]),
                    url: $waiting->count() === 1 && $first->rental_order_id !== null
                        ? url('/app/rental/order/' . $first->rental_order_id)
                        : url('/app/rental/order'),
                    level: $late ? 'critical' : 'warning',
                    group: __('Website requests'),
                );
            }

            // Money that arrived for a cancelled / declined request or an
            // expired link: refund it or confirm by hand. One alert each.
            $refunds = \Modules\Rental\Models\FareBookingRequest::query()
                ->where('status', \Modules\Rental\Models\FareBookingRequest::STATUS_REFUND_DUE)
                ->orderBy('id')->limit(20)->get(['id', 'reference', 'rental_order_id']);
            foreach ($refunds as $refund) {
                $items[] = new NotificationItem(
                    title: __('Website payment to refund or confirm: :ref', ['ref' => (string) $refund->reference]),
                    description: __('Paid online after it was cancelled, declined or its link expired.'),
                    url: url('/app/rental/order/' . (int) $refund->rental_order_id),
                    level: 'critical',
                    group: __('Website requests'),
                );
            }
        }

        // People who may change Rent Car Fares — the Marketing Manager's SEO draft
        // for a car is ready to review (owner, 2026-12-06). One alert per car; it
        // goes once the draft is approved or discarded.
        if ($user->canEditRentFares() && Schema::hasColumn('rental_fare_cars', 'seo_status')) {
            $ready = FareCar::query()->where('seo_status', FareSeoDrafts::DRAFT)->orderBy('seo_draft_at')->limit(20)->get(['id', 'name_en']);
            foreach ($ready as $car) {
                $items[] = new NotificationItem(
                    title: __('SEO draft ready: :car', ['car' => $car->name_en]),
                    description: __('From the Marketing Manager. Approve or discard it on the car.'),
                    url: url('/app/rental/fare_car/' . $car->id . '?tab=seo'),
                    level: 'info',
                    group: __('Rent Car Fares'),
                );
            }
        }

        return $items;
    }
}
