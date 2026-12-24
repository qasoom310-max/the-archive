<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Livewire\Settings\CustomerEmailSettings;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Coupons;
use Modules\Limousine\Mail\CouponVoucherMail;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\CouponGiver;
use Modules\Limousine\Services\CouponRedeemer;
use Modules\Limousine\Services\CouponSender;
use Modules\Limousine\Services\CouponVoucherPdf;
use Modules\Limousine\Support\CouponBalance;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A coupon the owner gives to a customer of his choice.
 *
 * Until now a coupon could only come out of a cancelled, fully paid trip. The
 * owner asked for a way to give one to whoever he wants: he picks the
 * customer, the amount, the last day and writes why. Nobody else can, and he
 * can take a given coupon back.
 */
final class LimoGiveCouponTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($this->owner);
        app(ModuleManager::class)->install('limousine');

        // Module routes register at boot, gated on the module already being
        // installed, which it was not until the line above.
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function customer(string $name = 'Demo Guest', ?string $email = 'guest@example.com'): LimoCustomer
    {
        return LimoCustomer::query()->create(['name' => $name, 'phone' => '+973 0000 0000', 'email' => $email]);
    }

    private function give(LimoCustomer $customer, float $amount = 50, string $reason = 'Apology for a late car'): LimoCoupon
    {
        return app(CouponGiver::class)->give($customer, $amount, now()->addYear(), $reason, $this->owner->id);
    }

    /** A booking that still owes its whole fare. */
    private function booking(LimoCustomer $customer, float $fare): LimoBooking
    {
        $booking = LimoBooking::query()->create([
            'reference' => 'BK/00050',
            'customer_id' => $customer->id,
            'pickup_at' => now()->addDay(),
            'status' => LimoBooking::STATUS_QUEUE,
        ]);

        LimoLeg::query()->create([
            'legable_type' => LimoBooking::class,
            'legable_id' => $booking->id,
            'sequence' => 0,
            'reference' => '10050',
            'status' => LimoLeg::STATUS_QUEUE,
            'start_at' => now()->addDay(),
            'from_location' => 'Hotel',
            'to_location' => 'Airport',
            'rate' => $fare, 'net_amount' => $fare,
        ]);

        $booking->recalcTotal();
        $booking->save();

        return $booking->refresh();
    }

    /** A coupon the old way: left by a cancelled trip. */
    private function refundCoupon(LimoCustomer $customer): LimoCoupon
    {
        return LimoCoupon::query()->create([
            'code' => 'CPN-0900',
            'customer_id' => $customer->id,
            'leg_reference' => '10006',
            'amount' => 63,
            'expires_at' => now()->addMonths(12),
        ]);
    }

    /* ── Giving ──────────────────────────────────────────────────────────── */

    public function test_the_box_opens_with_one_year_from_today(): void
    {
        Carbon::setTestNow('2026-12-20 10:00:00');

        Livewire::test(Coupons::class)
            ->assertSet('giving', false)
            ->call('openGive')
            ->assertSet('giving', true)
            ->assertSet('giftUntil', '2027-12-20')
            ->assertSet('giftCustomer', '')
            ->assertSet('giftAmount', '')
            ->assertSet('giftReason', '');
    }

    public function test_the_owner_gives_a_customer_a_coupon(): void
    {
        Carbon::setTestNow('2026-12-20 10:00:00');
        $customer = $this->customer();

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftCustomer', (string) $customer->id)
            ->set('giftAmount', '45.5')
            ->set('giftUntil', '2027-03-31')
            ->set('giftReason', '  Apology for a late car  ')
            ->call('giveCoupon')
            ->assertHasNoErrors()
            ->assertSet('giving', false)
            ->assertSet('tab', 'active')
            ->assertSee('CPN-0001')
            ->assertSee('Given by the owner')
            ->assertSee('Apology for a late car');

        $coupon = LimoCoupon::query()->sole();
        $this->assertSame('CPN-0001', $coupon->code);
        $this->assertTrue($coupon->isGift());
        $this->assertSame($customer->id, $coupon->customer_id);
        $this->assertSame(45.5, $coupon->amount);
        $this->assertSame('Apology for a late car', $coupon->note);
        $this->assertSame($this->owner->id, $coupon->user_id);
        // No trip and no booking behind it.
        $this->assertNull($coupon->limo_booking_id);
        $this->assertNull($coupon->limo_leg_id);
        $this->assertNull($coupon->leg_reference);
        // Good to the END of the day the owner picked.
        $this->assertSame('2027-03-31 23:59:59', $coupon->expires_at?->format('Y-m-d H:i:s'));
        $this->assertSame('active', $coupon->state());
        $this->assertSame(45.5, $coupon->remaining());

        // Written down: who gave what to whom, and why.
        $log = ActivityLog::query()->where('action', 'created')->where('subject', 'Coupon CPN-0001')->sole();
        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertStringContainsString('Demo Guest', (string) $log->description);
        $this->assertStringContainsString('Apology for a late car', (string) $log->description);
    }

    public function test_the_coupon_is_still_good_on_its_last_day_and_not_the_day_after(): void
    {
        Carbon::setTestNow('2026-12-20 10:00:00');
        $coupon = app(CouponGiver::class)->give($this->customer(), 20, Carbon::parse('2026-12-25'), 'Loyal customer', $this->owner->id);

        Carbon::setTestNow('2026-12-25 22:00:00');
        $this->assertTrue($coupon->fresh()?->isUsable());

        Carbon::setTestNow('2026-12-26 00:00:01');
        $this->assertFalse($coupon->fresh()?->isUsable());
        $this->assertSame('expired', $coupon->fresh()?->state());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function badEntries(): array
    {
        return [
            'no amount' => ['giftAmount', '', 'giftAmount'],
            'zero' => ['giftAmount', '0', 'giftAmount'],
            'less than nothing' => ['giftAmount', '-5', 'giftAmount'],
            'not a number' => ['giftAmount', 'forty', 'giftAmount'],
            'a slipped decimal point' => ['giftAmount', '450000', 'giftAmount'],
            'a day already gone' => ['giftUntil', '2026-12-19', 'giftUntil'],
            'not a date' => ['giftUntil', 'next year', 'giftUntil'],
            'no date' => ['giftUntil', '', 'giftUntil'],
            'no reason' => ['giftReason', '   ', 'giftReason'],
            'no customer' => ['giftCustomer', '', 'giftCustomer'],
            'a customer who is not on file' => ['giftCustomer', '99999', 'giftCustomer'],
        ];
    }

    #[DataProvider('badEntries')]
    public function test_a_wrong_entry_is_refused_and_nothing_is_given(string $field, string $value, string $error): void
    {
        Carbon::setTestNow('2026-12-20 10:00:00');
        $customer = $this->customer();

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftCustomer', (string) $customer->id)
            ->set('giftAmount', '45')
            ->set('giftReason', 'Apology for a late car')
            ->set($field, $value)
            ->call('giveCoupon')
            ->assertHasErrors($error)
            ->assertSet('giving', true);

        $this->assertSame(0, LimoCoupon::query()->count());
    }

    public function test_a_customer_who_was_switched_off_cannot_be_given_one(): void
    {
        $customer = $this->customer();
        $customer->forceFill(['active' => false])->save();

        Livewire::test(Coupons::class)
            ->call('openGive')
            ->set('giftCustomer', (string) $customer->id)
            ->set('giftAmount', '45')
            ->set('giftReason', 'Apology for a late car')
            ->call('giveCoupon')
            ->assertHasErrors('giftCustomer');

        $this->assertSame(0, LimoCoupon::query()->count());
    }

    public function test_a_person_who_is_not_a_customer_yet_is_added_from_the_box(): void
    {
        $page = Livewire::test(Coupons::class)
            ->call('openGive')
            ->call('openCustomerModal')
            ->assertSet('addingCustomer', true)
            ->set('newCustomer.name', 'Demo Newcomer')
            ->set('newCustomer.phone', '+973 1111 1111')
            ->call('saveCustomer')
            ->assertHasNoErrors()
            ->assertSet('addingCustomer', false)
            // Still inside the "Give a coupon" box, with the new person chosen.
            ->assertSet('giving', true);

        $customer = LimoCustomer::query()->where('name', 'Demo Newcomer')->sole();
        $page->assertSet('giftCustomer', (string) $customer->id)
            ->set('giftAmount', '10')
            ->set('giftReason', 'Welcome')
            ->call('giveCoupon')
            ->assertHasNoErrors();

        $this->assertSame($customer->id, LimoCoupon::query()->sole()->customer_id);
    }

    public function test_the_new_customer_box_asks_for_a_name_and_a_phone(): void
    {
        Livewire::test(Coupons::class)
            ->call('openGive')
            ->call('openCustomerModal')
            ->call('saveCustomer')
            ->assertHasErrors(['newCustomer.name', 'newCustomer.phone'])
            ->assertSet('addingCustomer', true);

        $this->assertSame(0, LimoCustomer::query()->count());
    }

    /* ── Only the owner ──────────────────────────────────────────────────── */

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
    public function test_nobody_but_the_owner_can_give_or_take_back(array $attributes): void
    {
        $customer = $this->customer();
        $given = $this->give($customer);

        // Somebody who may open the page and work on bookings, but is not the owner.
        $this->grantEveryone('limousine.booking');
        $this->actingAs(User::factory()->create($attributes));

        Livewire::test(Coupons::class)
            ->assertOk()
            ->assertDontSeeHtml('data-give-coupon')
            // Taking back lives inside "Customer's coupons": they may open it and read, no more.
            ->call('openHolder', 'c' . $customer->id)
            ->assertSeeHtml('data-holder-box')
            ->assertDontSeeHtml('data-coupon-take-back');

        Livewire::test(Coupons::class)->call('openGive')->assertForbidden();
        Livewire::test(Coupons::class)->call('openCustomerModal')->assertForbidden();
        Livewire::test(Coupons::class)
            ->set('newCustomer.name', 'Demo Newcomer')
            ->set('newCustomer.phone', '+973 1111 1111')
            ->call('saveCustomer')
            ->assertForbidden();
        Livewire::test(Coupons::class)
            ->set('giftCustomer', (string) $customer->id)
            ->set('giftAmount', '45')
            ->set('giftUntil', now()->addYear()->toDateString())
            ->set('giftReason', 'Apology for a late car')
            ->call('giveCoupon')
            ->assertForbidden();
        Livewire::test(Coupons::class)->call('takeBack', $given->id)->assertForbidden();

        $this->assertSame(1, LimoCoupon::query()->count());
        $this->assertFalse($given->fresh()?->isVoided());
        $this->assertSame(1, LimoCustomer::query()->count());
    }

    /** The box opens through the checked action only, never by a value sent from the browser. */
    public function test_the_box_cannot_be_opened_from_the_browser(): void
    {
        $this->grantEveryone('limousine.booking');
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(Coupons::class)->set('giving', true);
    }

    public function test_the_owner_sees_the_button_and_the_box(): void
    {
        Livewire::test(Coupons::class)
            ->assertSeeHtml('data-give-coupon')
            ->assertDontSeeHtml('data-give-box')
            ->call('openGive')
            ->assertSeeHtml('data-give-box')
            ->call('closeGive')
            ->assertDontSeeHtml('data-give-box');
    }

    /* ── Spending ────────────────────────────────────────────────────────── */

    public function test_a_given_coupon_is_spent_like_any_other(): void
    {
        $customer = $this->customer();
        $coupon = $this->give($customer, 50);
        $booking = $this->booking($customer, 80);

        $result = app(CouponRedeemer::class)->apply($coupon->code, $booking);

        $this->assertTrue($result['ok']);
        $this->assertSame(50.0, $result['applied']);
        $this->assertSame(30.0, $booking->fresh()?->balanceDue());
        $this->assertSame(0.0, $coupon->fresh()?->remaining());
        $this->assertSame('used', $coupon->fresh()?->state());
    }

    /* ── Taking it back ──────────────────────────────────────────────────── */

    public function test_the_owner_takes_a_given_coupon_back(): void
    {
        $customer = $this->customer();
        $coupon = $this->give($customer, 50);
        // 15 of it was already spent on a trip.
        $spentOn = $this->booking($customer, 15);
        app(CouponRedeemer::class)->apply($coupon->code, $spentOn);
        $this->assertSame(35.0, $coupon->fresh()?->remaining());

        $line = 'wire:key="holder-c' . $customer->id . '"';

        Livewire::test(Coupons::class)
            // The list is one line per customer: taking back is inside
            // "Customer's coupons", on the coupon it is about.
            ->assertSeeHtml($line)
            ->assertDontSeeHtml('data-coupon-take-back')
            ->call('openHolder', 'c' . $customer->id)
            ->assertSeeHtml('data-coupon-take-back')
            ->call('takeBack', $coupon->id)
            ->assertHasNoErrors()
            ->assertSee('taken back')
            // The box stays open on the coupon, now marked, with nothing left to take back.
            ->assertSeeHtml('data-holder-box')
            ->assertSee('Taken back')
            ->assertDontSeeHtml('data-coupon-take-back')
            ->call('closeHolder')
            // It was all the customer held: gone from the Active list…
            ->assertDontSeeHtml($line)
            // …and still on file under All, marked, with nothing to use.
            ->set('tab', 'all')
            ->assertSeeHtml($line)
            ->assertSee('Taken back')
            ->assertDontSeeHtml('data-coupon-use');

        $fresh = $coupon->fresh();
        $this->assertNotNull($fresh);
        $this->assertTrue($fresh->isVoided());
        $this->assertSame($this->owner->id, $fresh->voided_by);
        $this->assertSame('void', $fresh->state());
        $this->assertSame(0.0, $fresh->remaining());
        $this->assertFalse($fresh->isUsable());
        // What was spent before stays spent on that booking.
        $this->assertSame(15.0, $fresh->used());
        $this->assertSame(0.0, $spentOn->fresh()?->balanceDue());

        // The customer's line adds up: they were given what they spent, and nothing is left.
        $holding = CouponBalance::ofCustomer((int) $customer->id);
        $this->assertNotNull($holding);
        $this->assertSame(15.0, $holding->issued());
        $this->assertSame(15.0, $holding->used());
        $this->assertSame(0.0, $holding->balance());
        $this->assertSame(CouponBalance::STATE_VOID, $holding->state());

        $log = ActivityLog::query()->where('action', 'updated')->where('subject', 'Coupon ' . $coupon->code)->sole();
        $this->assertStringContainsString('35', (string) $log->description);
    }

    public function test_a_coupon_that_was_taken_back_cannot_be_spent(): void
    {
        $customer = $this->customer();
        $coupon = $this->give($customer, 50);
        $this->assertTrue(app(CouponGiver::class)->takeBack($coupon, $this->owner->id));

        $booking = $this->booking($customer, 80);
        $result = app(CouponRedeemer::class)->apply($coupon->code, $booking);

        $this->assertFalse($result['ok']);
        $this->assertSame(CouponRedeemer::ERROR_VOID, $result['error'] ?? null);
        $this->assertSame(80.0, $booking->fresh()?->balanceDue());
        $this->assertSame(0, $coupon->redemptions()->count());

        // The page does not offer it for a booking either.
        Livewire::test(Coupons::class)
            ->call('openUse', $coupon->id)
            ->assertSet('usingId', null);
    }

    public function test_taking_back_twice_changes_nothing_the_second_time(): void
    {
        $coupon = $this->give($this->customer());

        $this->assertTrue(app(CouponGiver::class)->takeBack($coupon, $this->owner->id));
        $first = $coupon->fresh()?->voided_at;

        Carbon::setTestNow(now()->addHour());
        $this->assertFalse(app(CouponGiver::class)->takeBack($coupon, $this->owner->id));
        $this->assertEquals($first, $coupon->fresh()?->voided_at);
    }

    /** That one is undone by restoring the trip, which also puts the trip back on the bill. */
    public function test_a_coupon_from_a_cancelled_trip_is_not_taken_back_here(): void
    {
        $refund = $this->refundCoupon($this->customer());

        Livewire::test(Coupons::class)
            ->assertDontSeeHtml('data-coupon-take-back')
            ->call('takeBack', $refund->id)
            ->assertHasNoErrors();

        $this->assertFalse(app(CouponGiver::class)->takeBack($refund, $this->owner->id));
        $this->assertFalse($refund->fresh()?->isVoided());
        $this->assertSame(63.0, $refund->fresh()?->remaining());
        $this->assertFalse($refund->fresh()?->isGift());
    }

    public function test_what_was_taken_back_no_longer_counts_as_credit_we_owe(): void
    {
        $customer = $this->customer();
        $kept = $this->give($customer, 20);
        $gone = $this->give($customer, 50);
        app(CouponGiver::class)->takeBack($gone, $this->owner->id);

        // One customer, one line: it counts once, for what they can still use.
        Livewire::test(Coupons::class)
            ->assertViewHas('outstanding', 20.0)
            ->assertViewHas('counts', fn (array $counts): bool => $counts['all'] === 1 && $counts['active'] === 1)
            ->assertSee($kept->code)
            // The one taken back stays on the customer's line, struck through.
            ->assertSee($gone->code);
    }

    /* ── Codes ───────────────────────────────────────────────────────────── */

    public function test_a_code_is_never_handed_out_twice(): void
    {
        $customer = $this->customer();

        $first = $this->give($customer);
        app(CouponGiver::class)->takeBack($first, $this->owner->id);
        $second = $this->give($customer);

        $this->assertSame('CPN-0001', $first->code);
        $this->assertSame('CPN-0002', $second->code);

        // A code already on file under a later number is stepped over.
        LimoCoupon::query()->create(['code' => 'CPN-0004', 'customer_id' => $customer->id, 'amount' => 5, 'expires_at' => now()->addYear()]);
        $this->assertSame('CPN-0005', $this->give($customer)->code);
    }

    /* ── The customer's copy ─────────────────────────────────────────────── */

    public function test_the_customers_paper_is_a_plain_coupon_without_the_reason(): void
    {
        $coupon = $this->give($this->customer(), 50, 'Driver was forty minutes late');

        $data = app(CouponVoucherPdf::class)->viewData($coupon);
        $this->assertTrue($data['gift']);
        $this->assertFalse($data['voided']);
        $this->assertSame('', $data['fromTrip']);
        $this->assertSame(50.0, $data['remaining']);

        $html = view('limousine::coupon-voucher-pdf', $data)->render();
        $this->assertStringContainsString($coupon->code, $html);
        $this->assertStringNotContainsString('Refund coupon', $html);
        $this->assertStringNotContainsString('For cancelled trip', $html);
        // The reason is for staff.
        $this->assertStringNotContainsString('forty minutes late', $html);

        $this->assertStringStartsWith('%PDF-', app(CouponVoucherPdf::class)->render($coupon));
    }

    public function test_the_paper_of_a_coupon_that_was_taken_back_says_so(): void
    {
        $coupon = $this->give($this->customer(), 50);
        app(CouponGiver::class)->takeBack($coupon, $this->owner->id);

        $data = app(CouponVoucherPdf::class)->viewData($coupon->refresh());
        $this->assertTrue($data['voided']);

        $html = view('limousine::coupon-voucher-pdf', $data)->render();
        $this->assertStringContainsString('TAKEN BACK', $html);
        $this->assertStringNotContainsString('Value remaining', $html);
    }

    public function test_the_paper_of_a_cancelled_trip_coupon_reads_as_before(): void
    {
        $refund = $this->refundCoupon($this->customer());

        $data = app(CouponVoucherPdf::class)->viewData($refund);
        $this->assertFalse($data['gift']);
        $this->assertFalse($data['voided']);

        $html = view('limousine::coupon-voucher-pdf', $data)->render();
        $this->assertStringContainsString('Refund coupon', $html);
        $this->assertStringContainsString('For cancelled trip', $html);
    }

    /** "We are sorry your trip could not go ahead" would be untrue for a gift. */
    public function test_the_email_for_a_given_coupon_does_not_speak_of_a_cancelled_trip(): void
    {
        Mail::fake();
        $coupon = $this->give($this->customer(), 50, 'Driver was forty minutes late');

        app(CouponSender::class)->send($coupon, 'guest@example.com');

        Mail::assertSent(CouponVoucherMail::class, function (CouponVoucherMail $mail) use ($coupon): bool {
            $document = $mail->document();
            $body = implode(' ', [...$document->paragraphs, ...$document->outro]);

            return $mail->hasTo('guest@example.com')
                && str_contains($document->subject, 'Your coupon ' . $coupon->code)
                && $document->heading === 'A coupon for you'
                && ! str_contains($body, 'could not go ahead')
                && ! str_contains($body, 'forty minutes late');
        });
    }

    public function test_the_email_for_a_cancelled_trip_coupon_keeps_its_wording(): void
    {
        Mail::fake();
        $refund = $this->refundCoupon($this->customer());

        app(CouponSender::class)->send($refund, 'guest@example.com');

        Mail::assertSent(CouponVoucherMail::class, fn (CouponVoucherMail $mail): bool => str_contains($mail->document()->subject, 'Your credit coupon')
            && str_contains(implode(' ', $mail->document()->paragraphs), 'could not go ahead'));
    }

    public function test_the_gift_email_body_actually_renders(): void
    {
        $coupon = $this->give($this->customer(), 50);

        $html = (new CouponVoucherMail(
            coupon: $coupon,
            companyName: 'Demo Company',
            remaining: 50.0,
            pdf: '%PDF-fake',
            filename: 'coupon.pdf',
        ))->render();

        $this->assertStringContainsString($coupon->code, $html);
        $this->assertStringContainsString('A coupon for you', $html);
    }

    public function test_the_owner_emails_a_given_coupon_from_the_list(): void
    {
        Mail::fake();
        $coupon = $this->give($this->customer());

        Livewire::test(Coupons::class)
            ->call('openSend', $coupon->id)
            ->assertSet('sendEmail', 'guest@example.com')
            ->call('sendCoupon')
            ->assertHasNoErrors();

        Mail::assertSent(CouponVoucherMail::class, fn (CouponVoucherMail $mail): bool => $mail->hasTo('guest@example.com'));
        $this->assertNotNull($coupon->fresh()?->sent_at);
    }

    public function test_the_wording_of_the_gift_email_can_be_set_like_the_others(): void
    {
        $this->get('/app/settings/customer-emails')->assertOk()->assertSee('Gift coupon');

        Livewire::test(CustomerEmailSettings::class)
            ->call('openTab', 'coupon_gift')
            ->assertHasNoErrors()
            ->assertSee('A coupon for you');
    }
}
