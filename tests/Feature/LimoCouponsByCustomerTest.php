<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Views\ValueFormat;
use App\Models\ActivityLog;
use App\Models\Auth\Group;
use App\Models\Auth\ModelAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Livewire\Coupons;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCouponRedemption;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\CouponGiver;
use Modules\Limousine\Services\TripCancellation;
use Modules\Limousine\Support\CouponBalance;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Coupons page by customer (the owner's decision, 2026-12-24).
 *
 * He asked for coupons "by customer name, not by reference number": one line
 * and one balance for everything a customer holds, a last day he can change
 * or take away ("no limit"), and the coupons themselves one press deeper.
 */
final class LimoCouponsByCustomerTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));
        $this->owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($this->owner);
        app(ModuleManager::class)->install('limousine');

        // Module routes register at boot, gated on the module already being
        // installed, which it was not until the line above.
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    private function customer(string $name = 'Helen Friberg', string $phone = '+973 3900 1234'): LimoCustomer
    {
        return LimoCustomer::query()->create(['name' => $name, 'phone' => $phone, 'email' => 'guest@example.com']);
    }

    /**
     * @param  Carbon|null|false  $until  the last day; null = no limit; false = a year from now
     */
    private function coupon(?LimoCustomer $customer, string $code, float $amount, Carbon|null|false $until = false, string $trip = ''): LimoCoupon
    {
        return LimoCoupon::query()->create([
            'code' => $code,
            'customer_id' => $customer?->id,
            'leg_reference' => $trip !== '' ? $trip : '7' . substr($code, -4),
            'amount' => $amount,
            'expires_at' => $until === false ? now()->addMonths(12) : $until,
        ]);
    }

    private function spend(LimoCoupon $coupon, float $amount, string $on = 'BK/00077'): void
    {
        LimoCouponRedemption::query()->create(['limo_coupon_id' => $coupon->id, 'amount' => $amount, 'booking_reference' => $on]);
    }

    /** A member of staff whose own group holds $model: to read it, and to change it when $write. */
    private function staff(string $model, bool $write = true): User
    {
        $user = User::factory()->create(['is_admin' => false]);
        $group = Group::query()->create(['name' => 'Group of ' . $user->id, 'code' => 'user:' . $user->id]);
        $user->groups()->attach($group);
        ModelAccess::query()->create([
            'name' => 'test:' . $model . ':' . $user->id,
            'model' => $model,
            'group_id' => $group->id,
            'perm_read' => true,
            'perm_write' => $write,
            'perm_create' => $write,
            'perm_unlink' => false,
        ]);

        return $user;
    }

    private function line(LimoCustomer $customer): string
    {
        return 'wire:key="holder-c' . $customer->id . '"';
    }

    /* ── The list ────────────────────────────────────────────────────────── */

    public function test_the_list_is_one_line_per_customer_with_their_balance(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->coupon($helen, 'CPN-0002', 52);
        $spent = $this->coupon($helen, 'CPN-0003', 52);
        $this->spend($spent, 12);
        $omar = $this->customer('Omar Demo', '+973 3900 5678');
        $this->coupon($omar, 'CPN-0004', 99);

        Livewire::test(Coupons::class)
            ->assertViewHas('rows', static fn (LengthAwarePaginator $rows): bool => $rows->total() === 2)
            ->assertSeeHtml($this->line($helen))
            ->assertSeeHtml($this->line($omar))
            // Three coupons, one line: every code is on it, and one balance.
            ->assertSee(['CPN-0001', 'CPN-0002', 'CPN-0003', 'CPN-0004'])
            ->assertSee(ValueFormat::money(126.0))
            ->assertSee(ValueFormat::money(99.0))
            // What the business owes in all, and how many customers hold it.
            ->assertViewHas('outstanding', 225.0)
            ->assertViewHas('counts', static fn (array $counts): bool => $counts === ['all' => 2, 'active' => 2, 'used' => 0, 'expired' => 0])
            // One Use button per customer, for the whole balance.
            ->assertSeeHtml('data-coupon-use>')
            ->assertSeeHtml('wire:click="openUseBalance(\'c' . $helen->id . '\')"')
            // The coupon's own buttons are one press deeper, in "Customer's coupons".
            ->assertSeeHtml('data-holder-open')
            ->assertDontSeeHtml('data-coupon-details')
            ->assertDontSeeHtml('data-coupon-take-back');
    }

    public function test_a_customer_with_many_coupons_shows_the_newest_three_and_counts_the_rest(): void
    {
        $helen = $this->customer();
        foreach ([1, 2, 3, 4, 5] as $n) {
            $this->coupon($helen, 'CPN-000' . $n, 10);
        }

        Livewire::test(Coupons::class)
            ->assertSee(['CPN-0005', 'CPN-0004', 'CPN-0003'])
            ->assertDontSee('CPN-0002')
            ->assertSeeHtml('data-holder-more')
            ->assertSee('and 2 more')
            // The rest are in the customer's box.
            ->call('openHolder', 'c' . $helen->id)
            ->assertSee(['CPN-0002', 'CPN-0001']);
    }

    public function test_a_coupon_with_nobody_on_it_keeps_a_line_and_buttons_of_its_own(): void
    {
        $nobody = $this->coupon(null, 'CPN-0009', 15);

        Livewire::test(Coupons::class)
            ->assertSeeHtml('wire:key="holder-n' . $nobody->id . '"')
            ->assertSee('No customer')
            ->assertSee('CPN-0009')
            // No name to gather it under: it is read, spent and printed by itself.
            ->assertDontSeeHtml('data-holder-open')
            ->assertSeeHtml('data-coupon-details')
            ->assertSeeHtml('data-coupon-pdf')
            ->assertSeeHtml('wire:click="openUse(' . $nobody->id . ')"')
            // And it has no "customer's box" to open.
            ->call('openHolder', 'n' . $nobody->id)
            ->assertSet('holderKey', null)
            ->assertDontSeeHtml('data-holder-box');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function searches(): array
    {
        return [
            'part of the name' => ['friberg'],
            'the phone' => ['3900 1234'],
            'a coupon code' => ['cpn-0002'],
            'the cancelled trip number' => ['26001'],
        ];
    }

    #[DataProvider('searches')]
    public function test_the_search_finds_a_customer_by_name_phone_code_or_trip_number(string $typed): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34, false, '26001');
        $this->coupon($helen, 'CPN-0002', 52, false, '26002');
        $omar = $this->customer('Omar Demo', '+973 3900 5678');
        $this->coupon($omar, 'CPN-0003', 99, false, '27001');

        Livewire::test(Coupons::class)
            ->set('search', $typed)
            ->assertSeeHtml($this->line($helen))
            ->assertDontSeeHtml($this->line($omar))
            // Found by one coupon, shown with everything they hold.
            ->assertSee(['CPN-0001', 'CPN-0002']);
    }

    public function test_the_tabs_count_customers_by_what_they_can_still_use(): void
    {
        // Still has something to spend, beside a coupon that is used up.
        $active = $this->customer('Active Demo');
        $this->coupon($active, 'CPN-0001', 40);
        $this->spend($this->coupon($active, 'CPN-0002', 10), 10);
        // Spent everything.
        $used = $this->customer('Used Demo');
        $this->spend($this->coupon($used, 'CPN-0003', 30), 30);
        // Let some run out.
        $expired = $this->customer('Expired Demo');
        $this->coupon($expired, 'CPN-0004', 25, now()->subDay());
        // Everything was taken back.
        $void = $this->customer('Withdrawn Demo');
        $gift = app(CouponGiver::class)->give($void, 20, now()->addYear(), 'Apology', $this->owner->id);
        app(CouponGiver::class)->takeBack($gift, $this->owner->id);

        $page = Livewire::test(Coupons::class)
            ->assertViewHas('counts', static fn (array $counts): bool => $counts === ['all' => 4, 'active' => 1, 'used' => 1, 'expired' => 1])
            // Credit that ran out is not owed.
            ->assertViewHas('outstanding', 40.0)
            ->assertSeeHtml($this->line($active))
            ->assertDontSeeHtml($this->line($used))
            ->assertDontSeeHtml($this->line($expired))
            ->assertDontSeeHtml($this->line($void));

        $page->set('tab', 'used')
            ->assertSeeHtml($this->line($used))
            ->assertDontSeeHtml($this->line($active))
            // Nothing to spend: no Use button on the line.
            ->assertDontSeeHtml('data-coupon-use');

        $page->set('tab', 'expired')
            ->assertSeeHtml($this->line($expired))
            ->assertDontSeeHtml($this->line($used))
            ->assertDontSeeHtml('data-coupon-use');

        // A customer whose every coupon was taken back is on file under All only.
        $page->set('tab', 'all')
            ->assertSeeHtml($this->line($active))
            ->assertSeeHtml($this->line($used))
            ->assertSeeHtml($this->line($expired))
            ->assertSeeHtml($this->line($void))
            ->assertSee('Taken back');
    }

    public function test_the_list_is_cut_into_pages_of_customers(): void
    {
        foreach (range(1, Coupons::PER_PAGE + 1) as $n) {
            $this->coupon($this->customer('Demo Guest ' . $n, '+973 3900 ' . str_pad((string) $n, 4, '0', STR_PAD_LEFT)), 'CPN-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT), 10);
        }

        Livewire::test(Coupons::class)
            ->assertViewHas('rows', static fn (LengthAwarePaginator $rows): bool => $rows->total() === Coupons::PER_PAGE + 1
                && $rows->count() === Coupons::PER_PAGE
                && $rows->currentPage() === 1)
            // The newest coupon's customer leads; the oldest is on the next page.
            ->assertSee('Demo Guest ' . (Coupons::PER_PAGE + 1))
            ->assertDontSee('CPN-0001')
            ->call('gotoPage', 2)
            ->assertViewHas('rows', static fn (LengthAwarePaginator $rows): bool => $rows->count() === 1 && $rows->currentPage() === 2)
            ->assertSee('CPN-0001')
            // A search starts again from the first page.
            ->set('search', 'CPN-0005')
            ->assertViewHas('rows', static fn (LengthAwarePaginator $rows): bool => $rows->count() === 1 && $rows->currentPage() === 1);
    }

    /* ── Customer's coupons ──────────────────────────────────────────────── */

    public function test_the_customers_box_shows_what_the_balance_is_made_of_and_where_it_was_used(): void
    {
        $helen = $this->customer();
        $first = $this->coupon($helen, 'CPN-0001', 45, Carbon::parse('2027-09-20 23:59:59'));
        $this->spend($first, 15, 'BK/00031');
        $gift = app(CouponGiver::class)->give($helen, 25, Carbon::parse('2027-12-20'), 'Apology for a late car', $this->owner->id);
        $this->coupon($helen, 'CPN-0003', 20, now()->subDay());

        Livewire::test(Coupons::class)
            ->assertDontSeeHtml('data-holder-box')
            ->call('openHolder', 'c' . $helen->id)
            ->assertSet('holderKey', 'c' . $helen->id)
            ->assertSeeHtml('data-holder-box')
            // Every coupon, each with where it came from.
            ->assertSeeHtml('data-holder-coupon="' . $first->id . '"')
            ->assertSeeHtml('data-holder-coupon="' . $gift->id . '"')
            ->assertSee('Given by the owner')
            ->assertSee('Apology for a late car')
            // The figures: 90 given, 15 used, 20 ran out, 55 left.
            ->assertSee(ValueFormat::money(90.0))
            ->assertSee(ValueFormat::money(55.0))
            ->assertSee('Ran out')
            // The part to use first.
            ->assertSee(ValueFormat::money(30.0) . ' of it must be used by 20-Sep-2027.')
            // Where it went.
            ->assertSee('BK/00031')
            ->assertSee('The customer has not been sent their coupon balance yet.')
            // The owner can take the given one back from here, not the trip's.
            ->assertSeeHtml('wire:click="takeBack(' . $gift->id . ')"')
            ->assertDontSeeHtml('wire:click="takeBack(' . $first->id . ')"')
            ->call('closeHolder')
            ->assertDontSeeHtml('data-holder-box');
    }

    public function test_a_balance_never_used_says_so(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 45);

        Livewire::test(Coupons::class)
            ->call('openHolder', 'c' . $helen->id)
            ->assertSee('Not used yet.');
    }

    #[DataProvider('notALine')]
    public function test_the_box_opens_for_a_customer_on_the_list_and_nothing_else(string $key): void
    {
        $this->coupon($this->customer(), 'CPN-0001', 45);

        Livewire::test(Coupons::class)
            ->call('openHolder', $key)
            ->assertSet('holderKey', null)
            ->assertDontSeeHtml('data-holder-box')
            ->call('openUseBalance', $key)
            ->assertSet('usingKey', null)
            ->call('openLastDay', $key)
            ->assertSet('lastDayKey', null);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notALine(): array
    {
        return [
            'a customer with no coupons' => ['c999'],
            'not a key at all' => ['1 or 1=1'],
            'empty' => [''],
        ];
    }

    /** Reading is for whoever may open the page; the rest is hidden and refused. */
    public function test_staff_who_may_only_read_see_the_box_without_its_buttons(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 45);
        $this->actingAs($this->staff('limousine.booking', write: false));

        Livewire::test(Coupons::class)
            ->assertOk()
            ->assertDontSeeHtml('data-coupon-use')
            ->assertDontSeeHtml('data-holder-send')
            ->assertSeeHtml('data-holder-pdf')
            ->call('openHolder', 'c' . $helen->id)
            ->assertSeeHtml('data-holder-box')
            ->assertDontSeeHtml('data-holder-box-use')
            ->assertDontSeeHtml('data-holder-box-send')
            ->assertDontSeeHtml('data-holder-box-last-day')
            ->assertSeeHtml('data-holder-box-pdf');

        Livewire::test(Coupons::class)->call('openUseBalance', 'c' . $helen->id)->assertForbidden();
        Livewire::test(Coupons::class)->call('useBalanceFor', 'limousine')->assertForbidden();
    }

    /** Each box opens through its own checked action, never by a value sent from the browser. */
    #[DataProvider('boxKeys')]
    public function test_the_browser_cannot_open_a_box_by_naming_a_customer(string $property): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 45);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(Coupons::class)->set($property, 'c' . $helen->id);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function boxKeys(): array
    {
        return ['the customer\'s box' => ['holderKey'], 'the use box' => ['usingKey'], 'the last day box' => ['lastDayKey']];
    }

    /* ── Using the balance ───────────────────────────────────────────────── */

    public function test_use_asks_what_for_and_opens_the_form_with_the_balance_in_use(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->coupon($helen, 'CPN-0002', 52, null);

        Livewire::test(Coupons::class)
            ->call('openUseBalance', 'c' . $helen->id)
            ->assertSet('usingKey', 'c' . $helen->id)
            ->assertSeeHtml('data-coupon-balance-use-box')
            ->assertSee(ValueFormat::money(86.0))
            ->call('useBalanceFor', 'limousine')
            ->assertSet('usingKey', null)
            // Who they are, and nothing else: no code to carry or mistype.
            ->assertRedirect('/app/limousine/booking/new?customer=' . $helen->id . '&balance=1');

        Livewire::test(Coupons::class)
            ->call('openUseBalance', 'c' . $helen->id)
            ->call('useBalanceFor', 'rental')
            ->assertRedirect('/app/rental/order/new?customer=' . $helen->id . '&balance=1');
    }

    public function test_nothing_is_opened_for_a_balance_with_nothing_to_spend(): void
    {
        $expired = $this->customer('Expired Demo');
        $this->coupon($expired, 'CPN-0001', 25, now()->subDay());
        $nobody = $this->coupon(null, 'CPN-0002', 15);

        Livewire::test(Coupons::class)
            ->call('openUseBalance', 'c' . $expired->id)
            ->assertSet('usingKey', null)
            // A coupon with nobody on it is spent by its code, in its own box.
            ->call('openUseBalance', 'n' . $nobody->id)
            ->assertSet('usingKey', null)
            ->assertDontSeeHtml('data-coupon-balance-use-box')
            // Asked without the box open: nowhere to go.
            ->call('useBalanceFor', 'limousine')
            ->assertNoRedirect();
    }

    /** The balance ran out between the box opening and the choice: it goes nowhere. */
    public function test_a_balance_that_went_while_the_box_was_open_is_not_carried(): void
    {
        $helen = $this->customer();
        $coupon = $this->coupon($helen, 'CPN-0001', 34);

        $page = Livewire::test(Coupons::class)->call('openUseBalance', 'c' . $helen->id);
        $this->spend($coupon, 34);

        $page->call('useBalanceFor', 'limousine')
            ->assertNoRedirect()
            ->assertSet('usingKey', null);
    }

    /** One box at a time: from a coupon's details to spending what the customer holds. */
    public function test_a_customers_coupon_is_spent_as_part_of_their_balance(): void
    {
        $helen = $this->customer();
        $coupon = $this->coupon($helen, 'CPN-0001', 34);
        $nobody = $this->coupon(null, 'CPN-0002', 15);

        Livewire::test(Coupons::class)
            ->call('openHolder', 'c' . $helen->id)
            ->call('openDetails', $coupon->id)
            ->assertSet('holderKey', null)
            ->assertSeeHtml('data-coupon-details-box')
            ->assertSeeHtml('data-coupon-details-back')
            ->assertSeeHtml('wire:click="openUseBalance(\'c' . $helen->id . '\')"')
            ->assertDontSeeHtml('wire:click="openUse(' . $coupon->id . ')"')
            // …and back to everything they hold.
            ->call('openHolder', 'c' . $helen->id)
            ->assertSet('detailsId', null)
            ->assertSeeHtml('data-holder-box')
            // A coupon with nobody on it is still spent by itself.
            ->call('openDetails', $nobody->id)
            ->assertDontSeeHtml('data-coupon-details-back')
            ->assertSeeHtml('wire:click="openUse(' . $nobody->id . ')"');
    }

    /* ── The last day ────────────────────────────────────────────────────── */

    /**
     * What a customer holds for the last-day tests: two parts to spend (ending
     * on different days), and three that a new date must leave alone.
     *
     * @return array{helen: LimoCustomer, a: LimoCoupon, b: LimoCoupon, ranOut: LimoCoupon, usedUp: LimoCoupon, takenBack: LimoCoupon}
     */
    private function holding(): array
    {
        $helen = $this->customer();
        $a = $this->coupon($helen, 'CPN-0001', 40, Carbon::parse('2027-03-01 23:59:59'));
        $b = $this->coupon($helen, 'CPN-0002', 25, Carbon::parse('2027-09-01 23:59:59'));
        $ranOut = $this->coupon($helen, 'CPN-0003', 30, Carbon::parse('2026-11-30 23:59:59'));
        $usedUp = $this->coupon($helen, 'CPN-0004', 10, Carbon::parse('2027-06-01 23:59:59'));
        $this->spend($usedUp, 10);
        $takenBack = app(CouponGiver::class)->give($helen, 20, Carbon::parse('2027-06-01'), 'Apology', $this->owner->id);
        app(CouponGiver::class)->takeBack($takenBack, $this->owner->id);

        return ['helen' => $helen, 'a' => $a, 'b' => $b, 'ranOut' => $ranOut, 'usedUp' => $usedUp, 'takenBack' => $takenBack];
    }

    public function test_the_owner_gives_what_a_customer_holds_a_new_last_day(): void
    {
        $held = $this->holding();
        $key = 'c' . $held['helen']->id;

        Livewire::test(Coupons::class)
            ->assertSeeHtml('data-holder-last-day')
            ->call('openLastDay', $key)
            ->assertSet('lastDayKey', $key)
            // Opens on what it is today: the first day any of it ends.
            ->assertSet('lastDayMode', Coupons::LAST_DAY_DATE)
            ->assertSet('lastDayDate', '2027-03-01')
            ->assertSeeHtml('data-last-day-box')
            ->set('lastDayDate', '2028-01-31')
            ->call('saveLastDay')
            ->assertHasNoErrors()
            ->assertSet('lastDayKey', null)
            ->assertSee('Helen Friberg: the coupon balance of ' . ValueFormat::money(65.0) . ' is now valid until 31-Jan-2028.');

        // Everything that can still be spent ends on the new day, to its last second.
        $this->assertSame('2028-01-31 23:59:59', $held['a']->fresh()?->expires_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2028-01-31 23:59:59', $held['b']->fresh()?->expires_at?->format('Y-m-d H:i:s'));
        // Credit that ran out stays run out, and a date changes nothing on the other two.
        $this->assertSame('2026-11-30', $held['ranOut']->fresh()?->expires_at?->toDateString());
        $this->assertSame('2027-06-01', $held['usedUp']->fresh()?->expires_at?->toDateString());
        $this->assertSame('2027-06-01', $held['takenBack']->fresh()?->expires_at?->toDateString());
        $this->assertSame(65.0, CouponBalance::ofCustomer((int) $held['helen']->id)?->balance());

        $log = ActivityLog::query()->where('action', 'updated')->where('subject', 'Coupon balance of Helen Friberg')->sole();
        $this->assertStringContainsString('31-Jan-2028', (string) $log->description);
        $this->assertStringContainsString('01-Mar-2027', (string) $log->description);
    }

    public function test_the_owner_gives_what_a_customer_holds_no_last_day(): void
    {
        $held = $this->holding();
        $key = 'c' . $held['helen']->id;

        Livewire::test(Coupons::class)
            ->call('openLastDay', $key)
            ->set('lastDayMode', Coupons::LAST_DAY_NONE)
            // The date field is gone with the choice: whatever it held is not read.
            ->set('lastDayDate', '')
            ->call('saveLastDay')
            ->assertHasNoErrors()
            ->assertSee('Helen Friberg: the coupon balance of ' . ValueFormat::money(65.0) . ' now has no last day.')
            // The line says so.
            ->assertSee('No limit');

        $this->assertNull($held['a']->fresh()?->expires_at);
        $this->assertNull($held['b']->fresh()?->expires_at);
        $this->assertSame('2026-11-30', $held['ranOut']->fresh()?->expires_at?->toDateString());

        $holding = CouponBalance::ofCustomer((int) $held['helen']->id);
        $this->assertTrue($holding?->hasNoLimit());
        $this->assertSame(65.0, $holding?->balance());

        // A year and a day on, it is all still there to spend.
        $this->travelTo(Carbon::parse('2028-12-11 09:00:00'));
        $this->assertSame(65.0, CouponBalance::ofCustomer((int) $held['helen']->id)?->balance());
        $this->assertTrue($held['a']->fresh()?->isUsable());

        // And the box opens on "No limit" the next time.
        Livewire::test(Coupons::class)
            ->call('openLastDay', $key)
            ->assertSet('lastDayMode', Coupons::LAST_DAY_NONE);
    }

    /** It opens on what it is today, so Save pressed by mistake writes nothing. */
    public function test_saving_the_last_day_it_already_has_changes_nothing(): void
    {
        $helen = $this->customer();
        // A coupon from a cancelled trip ends at the hour its booking was made.
        $coupon = $this->coupon($helen, 'CPN-0001', 40, Carbon::parse('2027-03-01 14:25:00'));
        $before = $coupon->fresh()?->updated_at;

        $this->travel(1)->hours();
        Livewire::test(Coupons::class)
            ->call('openLastDay', 'c' . $helen->id)
            ->assertSet('lastDayDate', '2027-03-01')
            ->call('saveLastDay')
            ->assertHasNoErrors();

        $this->assertSame('2027-03-01 14:25:00', $coupon->fresh()?->expires_at?->format('Y-m-d H:i:s'));
        $this->assertEquals($before, $coupon->fresh()?->updated_at);
        $this->assertSame(0, ActivityLog::query()->where('subject', 'Coupon balance of Helen Friberg')->count());
    }

    public function test_a_last_day_that_has_passed_is_refused(): void
    {
        $held = $this->holding();

        Livewire::test(Coupons::class)
            ->call('openLastDay', 'c' . $held['helen']->id)
            ->set('lastDayDate', '2026-12-09')
            ->call('saveLastDay')
            ->assertHasErrors(['lastDayDate'])
            ->assertSet('lastDayKey', 'c' . $held['helen']->id)
            ->set('lastDayDate', 'next week')
            ->call('saveLastDay')
            ->assertHasErrors(['lastDayDate'])
            ->set('lastDayMode', 'forever')
            ->call('saveLastDay')
            ->assertHasErrors(['lastDayMode']);

        $this->assertSame('2027-03-01', $held['a']->fresh()?->expires_at?->toDateString());
        $this->assertSame('2027-09-01', $held['b']->fresh()?->expires_at?->toDateString());
    }

    /** Today is still a day it can be used. */
    public function test_today_can_be_the_last_day(): void
    {
        $held = $this->holding();

        Livewire::test(Coupons::class)
            ->call('openLastDay', 'c' . $held['helen']->id)
            ->set('lastDayDate', '2026-12-10')
            ->call('saveLastDay')
            ->assertHasNoErrors();

        $this->assertTrue($held['a']->fresh()?->isUsable());
        $this->travelTo(Carbon::parse('2026-12-11 00:00:01'));
        $this->assertFalse($held['a']->fresh()?->isUsable());
    }

    /**
     * @return array<string, array{0: array<string, bool>}>
     */
    public static function notTheOwner(): array
    {
        return [
            'an administrator' => [['is_admin' => true]],
            'a member of staff' => [['is_admin' => false]],
        ];
    }

    /**
     * @param  array<string, bool>  $attributes
     */
    #[DataProvider('notTheOwner')]
    public function test_nobody_but_the_owner_changes_the_last_day(array $attributes): void
    {
        $held = $this->holding();
        $key = 'c' . $held['helen']->id;

        // Somebody who may open the page and work on bookings, but is not the owner.
        $this->grantEveryone('limousine.booking');
        $this->actingAs(User::factory()->create($attributes));

        Livewire::test(Coupons::class)
            ->assertOk()
            ->assertDontSeeHtml('data-holder-last-day')
            ->call('openHolder', $key)
            ->assertDontSeeHtml('data-holder-box-last-day');

        Livewire::test(Coupons::class)->call('openLastDay', $key)->assertForbidden();
        Livewire::test(Coupons::class)
            ->set('lastDayMode', Coupons::LAST_DAY_NONE)
            ->call('saveLastDay')
            ->assertForbidden();

        $this->assertSame('2027-03-01', $held['a']->fresh()?->expires_at?->toDateString());
    }

    /* ── "No limit" when giving ──────────────────────────────────────────── */

    public function test_the_owner_gives_a_coupon_with_no_last_day(): void
    {
        $helen = $this->customer();

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->assertSet('giftNoLimit', false)
            ->assertSeeHtml('data-give-no-limit')
            ->assertSeeHtml('data-give-until="')
            ->set('giftCustomer', (string) $helen->id)
            ->set('giftAmount', '40')
            ->set('giftReason', 'A loyal customer')
            ->set('giftNoLimit', true)
            // The date gives way to the words; whatever it held is not read.
            ->assertDontSeeHtml('data-give-until="')
            ->assertSeeHtml('data-give-until-none')
            ->assertSee('with no last day.')
            ->set('giftUntil', '')
            ->call('giveCoupon')
            ->assertHasNoErrors()
            ->assertSet('giving', false);

        $coupon = LimoCoupon::query()->sole();
        $this->assertNull($coupon->expires_at);
        $this->assertTrue($coupon->isGift());
        $this->assertSame(40.0, (float) $coupon->amount);

        $this->travelTo(Carbon::parse('2031-01-01 09:00:00'));
        $this->assertTrue($coupon->fresh()?->isUsable());

        $log = ActivityLog::query()->where('action', 'created')->where('subject', 'Coupon ' . $coupon->code)->sole();
        $this->assertStringContainsString('valid until No limit', (string) $log->description);
    }

    public function test_without_the_tick_a_last_day_is_still_asked_for(): void
    {
        $helen = $this->customer();

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftCustomer', (string) $helen->id)
            ->set('giftAmount', '40')
            ->set('giftReason', 'A loyal customer')
            ->set('giftUntil', '')
            ->call('giveCoupon')
            ->assertHasErrors(['giftUntil']);

        $this->assertSame(0, LimoCoupon::query()->count());
    }

    /** The tick is cleared with the rest when the box is opened again. */
    public function test_the_tick_does_not_stay_for_the_next_coupon(): void
    {
        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftNoLimit', true)
            ->call('closeGive')
            ->call('openGive')
            ->assertSet('giftNoLimit', false)
            ->assertSet('giftUntil', '2027-12-10');
    }

    public function test_the_box_says_what_the_customer_already_holds_and_the_message_says_the_new_balance(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 40);
        $newcomer = $this->customer('Newcomer Demo', '+973 3900 9999');

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->assertDontSeeHtml('data-give-holding')
            ->set('giftCustomer', (string) $newcomer->id)
            ->assertDontSeeHtml('data-give-holding')
            ->set('giftCustomer', (string) $helen->id)
            ->assertSeeHtml('data-give-holding')
            ->assertSee('This customer already has a coupon balance of ' . ValueFormat::money(40.0) . '. The new coupon is added to it.')
            ->set('giftAmount', '25')
            ->set('giftReason', 'A loyal customer')
            ->call('giveCoupon')
            ->assertHasNoErrors()
            // One line per customer: the figure on it is the balance, and the message says so.
            ->assertSee('Their coupon balance is now ' . ValueFormat::money(65.0) . '.')
            ->assertViewHas('rows', static fn (LengthAwarePaginator $rows): bool => $rows->total() === 1);
    }

    /* ── "No limit" for a refund on an old booking ───────────────────────── */

    /** A booking made thirteen months ago, its one trip cancelled early with a refund on record. */
    private function oldRefundedTrip(LimoCustomer $customer): LimoLeg
    {
        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id,
            'pickup_at' => now()->addDays(5),
            'status' => LimoBooking::STATUS_CONFIRMED,
            'advance' => 45.0,
            'payment_status' => LimoBooking::PAYMENT_UNPAID,
        ]);
        $leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class,
            'legable_id' => $booking->id,
            'sequence' => 0,
            'status' => LimoLeg::STATUS_CONFIRMED,
            'service_type' => LimoLeg::TYPE_TRANSFER,
            'start_at' => now()->addDays(5),
            'from_location' => 'Demo Hotel',
            'to_location' => 'Bahrain Airport',
            'rate' => 45.0, 'line_total' => 45.0, 'net_amount' => 45.0,
        ]);
        $booking->recalcTotal();
        $booking->save();
        $booking->syncPaymentFromAdvance();
        $booking->syncInvoice();

        $leg->setRelation('legable', $booking->refresh());
        $result = app(TripCancellation::class)->cancel($leg, 'changed plans', false);
        $this->assertSame(TripCancellation::OUTCOME_REFUNDED, $result['outcome']);

        // Its coupon's year runs from the booking: already over.
        LimoBooking::query()->whereKey($booking->id)->update(['created_at' => now()->subMonths(13)]);

        return LimoLeg::query()->with('legable')->findOrFail($leg->id);
    }

    public function test_a_refund_on_an_old_booking_becomes_a_coupon_once_no_limit_is_ticked(): void
    {
        $helen = $this->customer();
        $trip = $this->oldRefundedTrip($helen);

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            // A dated coupon would already be out of date: refused, and the way out is said.
            ->assertSet('giftMode', Coupons::MODE_GIFT)
            ->assertSeeHtml('data-give-instead-refusal')
            ->assertSee('would already be out of date')
            ->assertSeeHtml('data-give-instead-no-limit-hint')
            ->assertSeeHtml('data-give-no-limit')
            ->set('giftNoLimit', true)
            ->assertDontSeeHtml('data-give-instead-refusal')
            ->assertDontSeeHtml('data-give-instead-no-limit-hint')
            ->set('giftMode', Coupons::MODE_INSTEAD)
            ->assertSeeHtml('data-give-instead>')
            ->assertSee('instead, with no last day.')
            ->call('giveCoupon')
            ->assertHasNoErrors()
            ->assertSet('giving', false);

        $coupon = LimoCoupon::query()->sole();
        $this->assertNull($coupon->expires_at);
        $this->assertFalse($coupon->isGift());
        $this->assertSame(45.0, (float) $coupon->amount);
        $this->assertSame((int) $helen->id, (int) $coupon->customer_id);
        $this->assertTrue($coupon->isUsable());
        $this->assertSame(LimoLeg::REFUND_COUPON, $trip->fresh()?->refund_outcome);
    }

    /** Ticked before the trip is chosen: the coupon is offered in place of the refund straight away. */
    public function test_with_the_tick_already_on_the_old_refund_is_offered_as_the_coupon_first(): void
    {
        $trip = $this->oldRefundedTrip($this->customer());

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftNoLimit', true)
            ->set('giftTrip', (string) $trip->id)
            ->assertSet('giftMode', Coupons::MODE_INSTEAD)
            ->assertSeeHtml('data-give-instead>')
            // The tick cleared again: the box must not show one choice and hold another.
            ->set('giftNoLimit', false)
            ->assertSet('giftMode', Coupons::MODE_GIFT)
            ->assertDontSeeHtml('data-give-instead>')
            ->assertSeeHtml('data-give-instead-refusal');

        $this->assertSame(0, LimoCoupon::query()->count());
    }

    /** A request that asks for it without the tick is refused by the service, not only by the box. */
    public function test_the_old_refund_is_never_made_a_dated_coupon(): void
    {
        $trip = $this->oldRefundedTrip($this->customer());

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftTrip', (string) $trip->id)
            ->set('giftMode', Coupons::MODE_INSTEAD)
            ->call('giveCoupon')
            ->assertHasErrors(['giftTrip']);

        $this->assertSame(0, LimoCoupon::query()->count());
        $this->assertSame(LimoLeg::REFUND_REFUNDED, $trip->fresh()?->refund_outcome);
    }

    /* ── The "saved" bar on the bookings list ────────────────────────────── */

    private function bookingForm(LimoCustomer $customer): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::test(BookingForm::class)
            ->set('customer_id', $customer->id)
            ->set('requested_by', 'Office')
            ->set('legs.0.from_location', 'Hotel')
            ->set('legs.0.to_location', 'Bahrain Airport')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('legs.0.rate', '60')
            ->set('legs.0.car_details', 'Sedan');
    }

    public function test_a_booking_that_used_the_balance_offers_to_send_the_customer_the_new_figure(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 100);

        $this->bookingForm($helen)->call('useCouponBalance')->call('save')->assertHasNoErrors();

        Livewire::test(Bookings::class)
            ->assertSee('Coupon balance used: ' . ValueFormat::money(60.0) . ' off. ' . ValueFormat::money(40.0) . ' left for the customer.')
            ->assertSeeHtml('data-banner-send-balance')
            // The button names the customer whose paper it sends; nothing is sent by itself.
            ->assertSeeHtml('customerId: ' . $helen->id . ' }')
            ->assertSee('Email the customer their new balance');
    }

    public function test_a_booking_that_used_no_credit_has_no_send_button(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 100);

        // Offered on the form, not taken.
        $this->bookingForm($helen)->call('save')->assertHasNoErrors();

        Livewire::test(Bookings::class)
            ->assertSee('Booking done successfully')
            ->assertDontSeeHtml('data-banner-send-balance');
    }

    /** A coupon of theirs spent by its code moves their balance too. */
    public function test_a_coupon_spent_by_its_code_offers_the_send_button_as_well(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 100);

        $this->bookingForm($helen)
            ->set('couponCode', 'CPN-0001')
            ->call('applyCoupon')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame((int) $helen->id, session('coupon_balance_customer'));
        Livewire::test(Bookings::class)->assertSeeHtml('data-banner-send-balance');
    }
}
