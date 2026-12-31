<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCouponRedemption;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Tests\TestCase;

/** The one-off deletion of coupons CPN-0007, CPN-0008 and CPN-0009 (2026-12-31). */
final class LimoDeleteCouponsTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'Modules/Limousine/database/migrations/2026_12_31_950114_delete_coupons_cpn_0007_to_0009.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    /** @return array{gift: LimoCoupon, refund: LimoCoupon, used: LimoCoupon, other: LimoCoupon, leg: LimoLeg} */
    private function scenario(): array
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Co']);
        $booking = LimoBooking::query()->create([
            'reference' => 'BK/9100', 'customer_id' => $customer->id, 'status' => LimoBooking::STATUS_CANCELLED,
            'advance' => 40, 'payment_status' => LimoBooking::PAYMENT_PAID,
        ]);
        $leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $booking->id, 'sequence' => 0,
            'reference' => '27001', 'status' => LimoLeg::STATUS_CANCELLED, 'from_location' => 'Airport',
            'rate' => 40, 'net_amount' => 40, 'refund_outcome' => LimoLeg::REFUND_COUPON, 'refund_amount' => 40,
        ]);
        $booking->recalcTotal();
        $booking->save();

        $make = static fn (string $code, array $extra = []): LimoCoupon => LimoCoupon::query()->create(array_merge([
            'code' => $code, 'kind' => LimoCoupon::KIND_GIFT, 'customer_id' => $customer->id,
            'amount' => 25, 'expires_at' => now()->addYear(),
        ], $extra));

        $used = $make('CPN-0009');
        LimoCouponRedemption::query()->create([
            'limo_coupon_id' => $used->id, 'redeemable_type' => LimoBooking::class, 'redeemable_id' => $booking->id, 'amount' => 5,
        ]);

        return [
            'gift' => $make('CPN-0007'),
            'refund' => $make('CPN-0008', [
                'kind' => LimoCoupon::KIND_REFUND, 'limo_booking_id' => $booking->id, 'limo_leg_id' => $leg->id,
                'leg_reference' => '27001', 'amount' => 40,
            ]),
            'used' => $used,
            'other' => $make('CPN-0010'),
            'leg' => $leg,
        ];
    }

    private function runFix(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    public function test_the_three_coupons_go_in_wanaan_car_rental_unless_used(): void
    {
        $c = $this->scenario();
        Setting::set('company.name', 'Wanaan Car Rental W.L.L');

        $this->runFix();

        $this->assertNull(LimoCoupon::query()->find($c['gift']->id));
        $this->assertNull(LimoCoupon::query()->find($c['refund']->id));
        // Used to pay a booking: kept, or that booking would lose the payment.
        $this->assertNotNull(LimoCoupon::query()->find($c['used']->id));
        $this->assertNotNull(LimoCoupon::query()->find($c['other']->id));
        // The cancelled trip that made CPN-0008 is now a plain cancellation.
        $this->assertSame(LimoLeg::REFUND_NONE, $c['leg']->refresh()->refund_outcome);
        $this->assertTrue(DB::table('activity_logs')->where('subject', 'Coupon CPN-0007')->exists()
            || DB::table('activity_logs')->where('description', 'like', '%Deleted at the owner%')->exists());
    }

    public function test_wanaan_ksa_and_other_databases_are_left_alone(): void
    {
        $c = $this->scenario();

        foreach (['Wanaan KSA', 'Hashtag Limo'] as $company) {
            Setting::set('company.name', $company);
            $this->runFix();
            $this->assertNotNull(LimoCoupon::query()->find($c['gift']->id));
            $this->assertNotNull(LimoCoupon::query()->find($c['refund']->id));
        }
        $this->assertSame(LimoLeg::REFUND_COUPON, $c['leg']->refresh()->refund_outcome);
    }
}
