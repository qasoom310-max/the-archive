<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Livewire\Settings\UserManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Coupons;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCouponRedemption;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Tests\TestCase;

/**
 * Coupons: a person the owner named (Via, 2026-12-30) edits a coupon with a
 * reason and puts a trip number on it; everyone else cannot.
 */
final class LimoCouponEditTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'database/migrations/2026_12_30_100002_add_can_edit_coupons_to_users.php';

    private LimoCustomer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
        app(ModuleManager::class)->install('limousine');
        $this->grantEveryone('limousine.booking');

        $this->customer = LimoCustomer::query()->create(['name' => 'Demo Co']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function coupon(array $extra = []): LimoCoupon
    {
        return LimoCoupon::query()->create(array_merge([
            'code' => LimoCoupon::nextCode(),
            'kind' => LimoCoupon::KIND_GIFT,
            'customer_id' => $this->customer->id,
            'amount' => 50,
            'expires_at' => now()->addMonths(6)->endOfDay(),
            'note' => 'Goodwill',
        ], $extra));
    }

    private function via(): User
    {
        $via = User::factory()->create(['name' => 'Via', 'can_edit_coupons' => true]);
        $this->actingAs($via);

        return $via;
    }

    private function trip(?int $customerId, string $reference = '200123'): LimoLeg
    {
        $booking = LimoBooking::query()->create([
            'customer_id' => $customerId, 'fare' => 30, 'pax_name' => 'Mr Demo',
            'requested_by' => 'Customer', 'prepared_by' => 'Office',
        ]);
        $leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_COMPLETED,
            'from_location' => 'Hotel', 'to_location' => 'Airport', 'start_at' => now()->subDays(3), 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'estimated_hours' => 1, 'vehicle_details' => 'Sedan',
        ]);
        $leg->forceFill(['reference' => $reference])->saveQuietly();

        return $leg;
    }

    public function test_via_edits_a_coupon_only_with_a_reason(): void
    {
        $coupon = $this->coupon();
        $this->via();

        $page = Livewire::test(Coupons::class)
            ->assertSeeHtml('data-holder-edit')
            ->call('openEdit', $coupon->id)
            ->assertSeeHtml('data-coupon-edit-box')
            ->set('editCode', 'VIP-2027')
            ->set('editAmount', '75')
            ->set('editNoLimit', true)
            ->set('editNote', 'Long-standing customer')
            ->call('saveEdit')
            ->assertHasErrors('editReason');
        $this->assertSame(50.0, (float) $coupon->fresh()?->amount);

        $page->set('editReason', 'agreed with the customer')->call('saveEdit')->assertHasNoErrors();

        $fresh = $coupon->refresh();
        $this->assertSame('VIP-2027', $fresh->code);
        $this->assertSame(75.0, (float) $fresh->amount);
        $this->assertNull($fresh->expires_at);
        $this->assertSame('Long-standing customer', $fresh->note);
        $this->assertTrue(DB::table('activity_logs')->where('description', 'like', '%agreed with the customer%')->exists());
    }

    public function test_the_amount_cannot_go_below_what_was_used_and_codes_stay_unique(): void
    {
        $coupon = $this->coupon();
        $this->coupon(['code' => 'TAKEN-1']);
        LimoCouponRedemption::query()->create(['limo_coupon_id' => $coupon->id, 'amount' => 30, 'booking_reference' => 'BK/1']);
        $this->via();

        Livewire::test(Coupons::class)
            ->call('openEdit', $coupon->id)
            ->set('editAmount', '20')
            ->set('editReason', 'typed wrong')
            ->call('saveEdit')
            ->assertHasErrors('editAmount')
            ->set('editAmount', '40')
            ->set('editCode', 'TAKEN-1')
            ->call('saveEdit')
            ->assertHasErrors('editCode');

        $this->assertSame(50.0, (float) $coupon->fresh()?->amount);
    }

    public function test_others_cannot_edit_or_add_a_trip_number(): void
    {
        $coupon = $this->coupon();
        $this->actingAs(User::factory()->create(['name' => 'Staff', 'is_admin' => true]));

        Livewire::test(Coupons::class)
            ->assertDontSeeHtml('data-holder-edit')
            ->call('openEdit', $coupon->id)
            ->assertForbidden();
        Livewire::test(Coupons::class)->call('openTripNumber', $coupon->id)->assertForbidden();
    }

    public function test_a_taken_back_coupon_is_not_edited(): void
    {
        $coupon = $this->coupon(['voided_at' => now()]);
        $this->via();

        Livewire::test(Coupons::class)
            ->call('openEdit', $coupon->id)
            ->assertSet('editingId', null);
    }

    public function test_via_adds_a_trip_number_of_the_coupons_own_customer(): void
    {
        $coupon = $this->coupon();
        $this->trip($this->customer->id, '200123');
        $this->trip(LimoCustomer::query()->create(['name' => 'Other Co'])->id, '200999');
        $this->via();

        Livewire::test(Coupons::class)
            ->call('openTripNumber', $coupon->id)
            ->set('tripNumber', '200999')
            ->call('saveTripNumber')
            ->assertHasErrors('tripNumber')
            ->set('tripNumber', '777')
            ->call('saveTripNumber')
            ->assertHasErrors('tripNumber')
            ->set('tripNumber', '200123')
            ->call('saveTripNumber')
            ->assertHasNoErrors();

        $coupon->refresh();
        $this->assertSame('200123', $coupon->leg_reference);
        // A label only: the cancellation links stay empty.
        $this->assertNull($coupon->limo_leg_id);

        // A trip that was never cancelled is not called a cancelled one.
        Livewire::test(Coupons::class)
            ->call('openDetails', $coupon->id)
            ->assertSeeHtml('data-coupon-details-trip')
            ->assertSee('200123')
            ->assertSee('Given by the owner, about trip 200123.')
            ->assertSee('This trip is not cancelled.')
            ->assertDontSee('put back afterwards');
    }

    public function test_a_coupon_with_no_customer_takes_the_trips_customer(): void
    {
        $coupon = $this->coupon(['customer_id' => null]);
        $this->trip($this->customer->id, '200124');
        $this->via();

        Livewire::test(Coupons::class)
            ->call('openTripNumber', $coupon->id)
            ->set('tripNumber', '200124')
            ->call('saveTripNumber')
            ->assertHasNoErrors();

        $this->assertSame($this->customer->id, $coupon->fresh()?->customer_id);
    }

    public function test_a_coupon_a_cancellation_made_keeps_its_trip_first_and_takes_more(): void
    {
        $trip = $this->trip($this->customer->id, '200125');
        $coupon = $this->coupon(['kind' => LimoCoupon::KIND_REFUND, 'limo_leg_id' => $trip->id, 'leg_reference' => '200125']);
        $this->trip($this->customer->id, '200126');
        $this->trip($this->customer->id, '200127');
        $this->via();

        Livewire::test(Coupons::class)
            ->call('openTripNumber', $coupon->id)
            ->set('tripNumber', '200126')
            ->call('saveTripNumber')
            ->assertHasNoErrors();

        // In the Edit box its own trip is not on the list: it cannot be taken off.
        Livewire::test(Coupons::class)
            ->call('openEdit', $coupon->id)
            ->assertSeeHtml('data-coupon-edit-trip-fixed')
            ->assertSet('editTrips', ['200126'])
            ->set('editTrips', ['200127'])
            ->set('editReason', 'wrong extra trip')
            ->call('saveEdit')
            ->assertHasNoErrors();

        $fresh = $coupon->refresh();
        $this->assertSame('200125', $fresh->leg_reference);
        $this->assertSame($trip->id, $fresh->limo_leg_id);
        $this->assertSame(['200125', '200127'], $fresh->tripNumbers());
    }

    public function test_via_adds_more_trip_numbers_and_changes_them_in_the_edit_box(): void
    {
        $coupon = $this->coupon(['leg_reference' => '300001']);
        $this->trip($this->customer->id, '300001');
        $this->trip($this->customer->id, '300002');
        $this->trip($this->customer->id, '300003');
        $this->trip(LimoCustomer::query()->create(['name' => 'Other Co'])->id, '300999');
        $this->via();

        // "Add trip number" adds to what it carries; it does not replace it.
        Livewire::test(Coupons::class)
            ->call('openTripNumber', $coupon->id)
            ->assertSeeHtml('data-coupon-trip-current')
            ->set('tripNumber', '300002')
            ->call('saveTripNumber')
            ->assertHasNoErrors();
        $this->assertSame(['300001', '300002'], $coupon->refresh()->tripNumbers());

        $page = Livewire::test(Coupons::class)
            ->call('openEdit', $coupon->id)
            ->assertSet('editTrips', ['300001', '300002'])
            ->call('addEditTrip')
            ->set('editTrips.2', '300999')
            ->set('editReason', 'more trips paid with it')
            ->call('saveEdit')
            ->assertHasErrors('editTrips.2');
        $this->assertSame(['300001', '300002'], $coupon->refresh()->tripNumbers());

        // Another customer's trip refused; changed to theirs, the first removed.
        $page->set('editTrips.2', '300003')
            ->call('removeEditTrip', 0)
            ->assertSet('editTrips', ['300002', '300003'])
            ->set('editReason', 'more trips paid with it')
            ->call('saveEdit')
            ->assertHasNoErrors();

        $fresh = $coupon->refresh();
        $this->assertSame('300002', $fresh->leg_reference);
        $this->assertSame(['300003'], $fresh->more_trip_references);
        $this->assertTrue(DB::table('activity_logs')->where('description', 'like', '%300001, 300002 → 300002, 300003%')->exists());

        // Both shown in the details, and the search finds the coupon by either.
        Livewire::test(Coupons::class)
            ->call('openDetails', $coupon->id)
            ->assertSee('Trip numbers')
            ->assertSee('300002')
            ->assertSee('300003');
        Livewire::test(Coupons::class)->set('search', '300003')->assertSee($fresh->code);
    }

    public function test_the_same_trip_twice_is_kept_once(): void
    {
        $coupon = $this->coupon();
        $this->trip($this->customer->id, '400001');
        $this->via();

        Livewire::test(Coupons::class)
            ->call('openEdit', $coupon->id)
            ->set('editTrips', ['400001', '400001', ''])
            ->set('editReason', 'trip of the coupon')
            ->call('saveEdit')
            ->assertHasNoErrors();
        $this->assertSame(['400001'], $coupon->refresh()->tripNumbers());

        Livewire::test(Coupons::class)
            ->call('openTripNumber', $coupon->id)
            ->set('tripNumber', '400001')
            ->call('saveTripNumber')
            ->assertHasNoErrors();
        $this->assertSame(['400001'], $coupon->refresh()->tripNumbers());
    }

    public function test_the_migration_names_via_in_wanaan_only(): void
    {
        $via = User::factory()->create(['name' => 'Via', 'email' => 'v@example.com']);
        $other = User::factory()->create(['name' => 'Vian Ali', 'email' => 'vian@example.com']);

        Setting::set('company.name', 'Hashtag Limo');
        (require base_path(self::MIGRATION))->up();
        $this->assertFalse((bool) $via->fresh()?->can_edit_coupons);

        Setting::set('company.name', 'Wanaan Car Rental W.L.L');
        (require base_path(self::MIGRATION))->up();
        $this->assertTrue((bool) $via->fresh()?->can_edit_coupons);
        $this->assertFalse((bool) $other->fresh()?->can_edit_coupons);
    }

    public function test_the_owner_switches_it_per_person(): void
    {
        $staff = User::factory()->create(['is_admin' => true]);
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));

        Livewire::test(UserManager::class)
            ->assertSeeHtml('data-edit-coupons')
            ->call('toggleEditCoupons', $staff->id);
        $this->assertTrue($staff->fresh()?->canEditCoupons());

        $this->actingAs($staff->fresh());
        Livewire::test(UserManager::class)->call('toggleEditCoupons', $staff->id)->assertForbidden();
    }
}
