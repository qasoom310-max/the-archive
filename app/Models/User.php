<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Auth\Group;
use App\Models\Auth\ModelAccess;
use App\Models\Workspace;
use App\Notifications\ResetPasswordLink;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;
use Throwable;

/**
 * @property int $id
 * @property string $name
 * @property string|null $email
 * @property string|null $avatar_path   Path on the `public` disk (nullable)
 * @property string|null $new_email     Pending email change awaiting verification
 * @property string|null $language      Personal language preference (`en`|`ar`); null = follow company.language
 * @property float|null $hourly_cost    Labour rate per hour (Project module); null = use project.default_hourly_cost
 * @property bool $is_admin
 * @property bool $is_super_admin   Owner tier above admin (a strict superset of is_admin)
 * @property list<string>|null $admin_apps   Narrows an Administrator to just these apps; null = every app (unrestricted)
 * @property bool $is_accountant    May confirm payments (with super-admins); not even a regular admin can
 * @property bool $petty_cash_full  Every Limousine petty-cash action (issue, top up, confirm, settle) without the Accountant role
 * @property bool $can_change_customer_type  May switch an existing customer between Individual and Company
 * @property bool $can_request_driver_payments  May be named as having asked for a limousine driver's payment
 * @property bool $can_backdate_rentals      May give a Rent A Car order a pick-up date in the past
 * @property bool $can_stamp_travel_permits  May print a travel authorization with the stamp and signature
 * @property bool $can_edit_closed_rentals May edit a closed Rent A Car order (with a reason) without being the owner
 * @property bool $can_edit_closed_trips May edit a closed limousine trip (with a reason) without being the owner or the Accountant
 * @property bool $can_edit_coupons May edit a limousine coupon and put a trip number on it (with a reason) without being the owner
 * @property bool $can_charge_late_fees  May add a late-payment charge to a limousine customer without being an admin
 * @property list<string>|null $report_pages  Report pages opened to this person by name (see REPORT_PAGES)
 * @property bool $reports_access  Opens the owner's reports (Daily Summary, Profit & Expenses, Car income, Payroll) without being an admin
 * @property bool $trip_details_locked  Operations: a limousine trip's details stay hidden until it has a car and a driver
 * @property bool $trip_reminders  Staff app: reminded about trips inside the 12 hours still without a car or driver
 * @property bool $is_paused        Suspended by an admin — signed out and refused sign-in until unpaused
 * @property \Illuminate\Support\Carbon|null $paused_at
 * @property int|null $home_workspace_id  Locked to this workspace (database); null = unrestricted
 * @property string $password
 */
final class User extends Authenticatable
{
    /** Sign-in tokens for the staff app (on Main — see PersonalAccessToken). */
    use HasApiTokens;

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory;
    use Notifiable;

    /** @var list<string> */
    protected $fillable = [
        'name',
        'email',
        'avatar_path',
        'new_email',
        'language',
        'hourly_cost',
        'is_admin',
        'is_super_admin',
        'admin_apps',
        'is_accountant',
        'petty_cash_full',
        'can_change_customer_type',
        'can_backdate_rentals',
        'can_stamp_travel_permits',
        'reports_access',
        'report_pages',
        'can_charge_late_fees',
        'can_edit_closed_rentals',
        'can_edit_closed_trips',
        'can_edit_coupons',
        'is_paused',
        'paused_at',
        'home_workspace_id',
        'password',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'is_super_admin' => 'boolean',
            'admin_apps' => 'array',
            'is_accountant' => 'boolean',
            'petty_cash_full' => 'boolean',
            'can_change_customer_type' => 'boolean',
            'can_backdate_rentals' => 'boolean',
            'can_stamp_travel_permits' => 'boolean',
            'reports_access' => 'boolean',
            'report_pages' => 'array',
            'can_charge_late_fees' => 'boolean',
            'can_edit_closed_rentals' => 'boolean',
            'can_edit_closed_trips' => 'boolean',
            'can_edit_coupons' => 'boolean',
            'trip_details_locked' => 'boolean',
            'trip_reminders' => 'boolean',
            'is_paused' => 'boolean',
            'paused_at' => 'datetime',
            // Project module: the column is added by that module's migration,
            // so it's simply absent (reads null) until Project is installed.
            'hourly_cost' => 'float',
        ];
    }

    /**
     * @return BelongsToMany<Group, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class, 'res_group_user', 'user_id', 'group_id');
    }

    public function isAdmin(): bool
    {
        return $this->is_admin === true;
    }

    /**
     * The owner tier above admin. A super admin is a strict superset — its
     * row also carries `is_admin = true`, so `isAdmin()` is true too — but
     * `is_super_admin` gates owner-only powers (the dashboard system cards,
     * the company business type, promoting other super admins) and exempts
     * them from the regular-admin 2FA step.
     */
    public function isSuperAdmin(): bool
    {
        // The column is added by a core migration; guard so a not-yet-migrated
        // DB (or an old session payload) reads false rather than throwing.
        return ($this->getAttribute('is_super_admin') ?? false) === true;
    }

    /** Whether this user holds the Accountant role (column-guarded like above). */
    public function isAccountant(): bool
    {
        return ($this->getAttribute('is_accountant') ?? false) === true;
    }

    /**
     * Granted the Limousine petty-cash desk in full — the same actions as the
     * supervisor accountant (issue, top up, import, confirm, settle) — without
     * the Accountant role's wider power to confirm payments elsewhere.
     * Column-guarded like the flags above.
     */
    public function hasFullPettyCash(): bool
    {
        return ($this->getAttribute('petty_cash_full') ?? false) === true;
    }

    /**
     * Whether this user may switch an EXISTING customer between Individual and
     * Company. A super admin always may; anyone else only when granted by name
     * (users.can_change_customer_type). Column-guarded like the flags above.
     */
    public function canChangeCustomerType(): bool
    {
        return $this->isSuperAdmin() || ($this->getAttribute('can_change_customer_type') ?? false) === true;
    }

    /**
     * Whether this user may print a travel authorization WITH the company
     * stamp and the owner's signature. A stamped letter takes a company car
     * across a border in the owner's name, so it is the super admin plus the
     * people he names (users.can_stamp_travel_permits). Column-guarded.
     */
    public function canStampTravelPermits(): bool
    {
        return $this->isSuperAdmin() || ($this->getAttribute('can_stamp_travel_permits') ?? false) === true;
    }

    /**
     * Whether this user may give a Rent A Car order a date in the past (the
     * order date or the pick-up date). The owner always may; anyone else only
     * when he ticked them (users.can_backdate_rentals). Not every admin and,
     * since 2026-12-19, not the accountant either: a backdated hire moves
     * money between months. Column-guarded.
     */
    public function canBackdateRentals(): bool
    {
        return $this->isSuperAdmin()
            || ($this->getAttribute('can_backdate_rentals') ?? false) === true;
    }

    /**
     * Whether this user may open the owner's reports: Daily Summary, Profit &
     * Expenses, Payroll and the employee records behind it. An admin always
     * may; anyone else only when granted by name (users.reports_access).
     */
    public function seesOwnerReports(): bool
    {
        return $this->isAdmin() || $this->hasReportsAccess();
    }

    /**
     * Car income (revenue per car) is the owner's; a user granted the reports
     * by name sees it too, or one given the Car income page. A regular admin does not.
     */
    public function seesCarIncome(): bool
    {
        return $this->isSuperAdmin() || $this->hasReportsAccess() || $this->hasReportPage('car_income');
    }

    /** The pages that can be opened one by one (users.report_pages). */
    public const REPORT_PAGES = [
        'fares' => 'Website fares',
        // The rental cars the website sells (Rent Car Fares, 2026-12-06): to look…
        'rent_fares' => 'Rent Car Fares',
        // …and to change them (owner: only the people ticked here, plus admins).
        'rent_fares_edit' => 'Can change Rent Car Fares',
        'corporate' => 'Corporate rates',
        'daily' => 'Daily Summary',
        'profit' => 'Profit & Expenses',
        'car_income' => 'Car income',
        // The quarterly VAT return (2026-12-06): the owner, accountants, and anyone given it by name.
        'vat_return' => 'VAT return',
    ];

    /**
     * Whether this person may open one report page: an admin as before (Car
     * income keeps its own owner rule), anyone else when the owner gave them
     * that page by name. Opening Daily Summary or Profit this way does NOT
     * open Payroll or the employee records.
     */
    public function seesReportPage(string $page): bool
    {
        return match ($page) {
            'car_income' => $this->seesCarIncome(),
            'daily', 'profit' => $this->seesOwnerReports() || $this->hasReportPage($page),
            // Same people as Website fares, plus anyone given this page (or the right to change it) by name.
            // An admin counts only if they administer Rent A Car (an admin scoped to POS does not).
            'rent_fares' => ($this->isAdmin() && $this->mayAdministerApp('rental')) || $this->hasReportPage('rent_fares') || $this->hasReportPage('fares') || $this->canEditRentFares(),
            'rent_fares_edit' => $this->canEditRentFares(),
            // Company-wide tax figures: the owner and accountants, or someone given it by name.
            // Not every admin: an admin scoped to one app should not see the whole company's VAT.
            'vat_return' => $this->isSuperAdmin() || $this->isAccountant() || $this->hasReportPage('vat_return'),
            default => $this->isAdmin() || $this->hasReportPage($page),
        };
    }

    /**
     * Whether this user may edit a CLOSED Rent A Car order. The owner always
     * may; anyone else only when named (users.can_edit_closed_rentals), and
     * then each change needs a reason (OrderForm). Not every admin: a closed
     * order is a finished contract. Column-guarded.
     */
    public function canEditClosedRentals(): bool
    {
        return $this->isSuperAdmin() || ($this->getAttribute('can_edit_closed_rentals') ?? false) === true;
    }

    /**
     * Named by the owner to edit a CLOSED limousine trip (completed more than
     * two days ago), with a reason on each change (users.can_edit_closed_trips,
     * 2026-12-28). Only the edit: restoring a cancelled trip, cancelling a trip
     * on the road and correcting what we pay stay with the owner and the
     * Accountant ({@see \Modules\Limousine\Support\TripLock::mayCorrect()}).
     * Column-guarded.
     */
    public function canEditClosedTrips(): bool
    {
        return ($this->getAttribute('can_edit_closed_trips') ?? false) === true;
    }

    /**
     * May edit a limousine coupon (code, amount, last day, note) and put a
     * trip number on it, with a reason on each edit (users.can_edit_coupons,
     * Via on 2026-12-30). The owner always may. Not every admin: a coupon is
     * money owed to a customer. Column-guarded.
     */
    public function canEditCoupons(): bool
    {
        return $this->isSuperAdmin() || ($this->getAttribute('can_edit_coupons') ?? false) === true;
    }

    /**
     * Who may CHANGE Rent Car Fares and its lists (cars, prices, pictures,
     * delivery places, extras, suppliers) — owner, 2026-12-06: only the people
     * ticked "Can change Rent Car Fares" in Settings → Users, and admins of
     * Rent A Car. Everyone else who can open it only looks.
     */
    public function canEditRentFares(): bool
    {
        return ($this->isAdmin() && $this->mayAdministerApp('rental')) || $this->hasReportPage('rent_fares_edit');
    }

    /** Late-payment charges on a limousine customer: admins, and anyone the owner named. */
    public function canChargeLateFees(): bool
    {
        return $this->isAdmin() || ($this->getAttribute('can_charge_late_fees') ?? false) === true;
    }

    public function hasReportPage(string $page): bool
    {
        $pages = $this->getAttribute('report_pages');

        return is_array($pages) && in_array($page, $pages, true);
    }

    private function hasReportsAccess(): bool
    {
        return ($this->getAttribute('reports_access') ?? false) === true;
    }

    /**
     * Operations staff the owner named (users.trip_details_locked): a
     * limousine trip shows them only its time, car type, customer and
     * countries until a car AND a driver are assigned to it — so a job can't
     * be handed to a driver off the system. Never a super admin.
     * Column-guarded like the flags above.
     */
    public function seesTripDetailsOnlyWhenCrewed(): bool
    {
        return ! $this->isSuperAdmin() && ($this->getAttribute('trip_details_locked') ?? false) === true;
    }

    /**
     * Reminded on the staff app about limousine trips inside the 12 hours
     * that still have no car or driver (users.trip_reminders — the owner's
     * switch on Settings → Users, separate from the lock above). Never while
     * paused. Column-guarded like the flags above.
     */
    public function getsTripReminders(): bool
    {
        return ! $this->isPaused() && ($this->getAttribute('trip_reminders') ?? false) === true;
    }

    /**
     * The apps an Administrator is narrowed to, or null when unrestricted
     * (every app — the default, and always true for a super admin regardless
     * of what this column holds). Column-guarded like {@see isSuperAdmin()}.
     *
     * @return list<string>|null
     */
    public function adminAppScope(): ?array
    {
        if ($this->isSuperAdmin()) {
            return null;
        }

        $scope = $this->getAttribute('admin_apps');

        return is_array($scope) && $scope !== [] ? array_values($scope) : null;
    }

    /**
     * May this admin operate app $module? True when unscoped (every regular
     * admin, by default) or when $module is in their scope. Meaningless for
     * a non-admin — callers check {@see isAdmin()} first.
     */
    public function mayAdministerApp(string $module): bool
    {
        $scope = $this->adminAppScope();

        return $scope === null || in_array($module, $scope, true);
    }

    /**
     * Suspended by an admin: signed out of every session and refused sign-in
     * until an admin unpauses them (column-guarded like {@see isSuperAdmin()}).
     */
    public function isPaused(): bool
    {
        return ($this->getAttribute('is_paused') ?? false) === true;
    }

    /**
     * Send the "set a new password" link with our own translated mail
     * instead of Laravel's stock English one.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordLink((string) $token));
    }

    /**
     * The workspace (database) this user is LOCKED to, or null when
     * unrestricted. Column-guarded so a not-yet-migrated DB reads null.
     */
    public function homeWorkspaceId(): ?int
    {
        $value = $this->getAttribute('home_workspace_id');

        return $value === null ? null : (int) $value;
    }

    /**
     * A locked user may only ever operate in their home workspace: the tenancy
     * layer forces them there, the database switcher is hidden, and switching
     * or managing databases is refused.
     */
    public function isLockedToWorkspace(): bool
    {
        return $this->homeWorkspaceId() !== null;
    }

    /**
     * Can this row actually do anything in its own database? An admin always
     * can; anyone else needs at least one Read rule through their groups. A
     * bare login shell on Main (written so a tenant-only account can sign in)
     * has neither, which is how Main tells "works here" from "only signs in
     * here". Read on this row's own connection, so it answers for the
     * database the row came from even while another one is active.
     */
    public function hasGrantedAccess(): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        $groupIds = $this->groups()->pluck('res_groups.id');

        return $groupIds->isNotEmpty()
            && ModelAccess::on($this->getConnectionName())
                ->whereIn('group_id', $groupIds)
                ->where('perm_read', true)
                ->exists();
    }


    /**
     * Who may confirm that a payment was actually received: the Accountant and
     * super-admins only — deliberately NOT regular admins.
     */
    public function canConfirmPayments(): bool
    {
        return $this->isSuperAdmin() || $this->isAccountant();
    }

    /**
     * Who may authorise (approve / decline) maintenance work orders before any
     * work or spend happens — a fleet manager, i.e. an admin or super-admin.
     * Regular staff can raise a request but not authorise it.
     */
    public function canApproveMaintenance(): bool
    {
        return $this->isAdmin() || $this->isSuperAdmin();
    }

    /**
     * Public URL of the user's avatar — null when no avatar is set, AND
     * null when the column points at a file that no longer exists on
     * disk (so the UI's fallback initial-letter renders instead of a
     * broken-image icon). Prevents the regression where a deploy wiped
     * the avatars bucket but the DB row kept the stale path; both call
     * sites (profile page + topbar) now go through this guard.
     */
    public function avatarUrl(): ?string
    {
        $path = $this->avatar_path;

        // Avatars sit on one shared disk, but every database has its own
        // `users` row. A workspace copy of this account (matched by email) is
        // created without the avatar_path the user set on Main — so fall back
        // to the Main (landlord) record, keeping the same profile image in
        // every workspace instead of showing a broken/empty avatar there.
        if (($path === null || $path === '') && is_string($this->email) && $this->email !== '') {
            $path = $this->landlordAvatarPath();
        }

        if ($path === null || $path === '') {
            return null;
        }

        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            return null;
        }

        return $disk->url($path);
    }

    /**
     * The avatar path stored on the Main (landlord) copy of this account,
     * used only when the active workspace's row has none. Returns null when
     * already on Main (nothing to fall back to) or if the lookup fails.
     */
    private function landlordAvatarPath(): ?string
    {
        $landlord = Workspace::$landlordConnection;

        // On Main, the landlord IS the active default connection — no fallback.
        if (DB::getDefaultConnection() === $landlord) {
            return null;
        }

        try {
            $main = self::on($landlord)->where('email', $this->email)->first();
        } catch (Throwable) {
            return null; // landlord/workspaces unavailable → no fallback
        }

        $path = $main?->getAttribute('avatar_path');

        return is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * Human-readable role label for the read-only field on the profile
     * page. "Administrator" for super-admins; otherwise either the
     * user's first assigned group name (e.g. "POS / User") or a generic
     * "User" if they have no groups. Editing roles happens via the
     * admin User Resource, not from here — this method is display-only.
     */
    public function roleLabel(): string
    {
        if ($this->isSuperAdmin()) {
            return 'Super administrator';
        }

        if ($this->isAdmin()) {
            return 'Administrator';
        }

        $group = $this->groups()->first();

        return $group !== null ? $group->name : 'User';
    }
}
