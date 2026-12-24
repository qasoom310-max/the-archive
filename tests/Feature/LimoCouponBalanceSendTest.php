<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Mail\CustomerMailer;
use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Erp\Views\ValueFormat;
use App\Livewire\Settings\CustomerEmailSettings;
use App\Mail\CustomerDocumentMail;
use App\Models\Auth\Group;
use App\Models\Auth\ModelAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Modules\Limousine\Livewire\CouponBalanceSend;
use Modules\Limousine\Livewire\Coupons;
use Modules\Limousine\Mail\CouponBalanceMail;
use Modules\Limousine\Mail\CouponVoucherMail;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCouponRedemption;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Services\CouponBalancePdf;
use Modules\Limousine\Services\CouponGiver;
use Modules\Limousine\Services\CouponVoucherPdf;
use Modules\Limousine\Support\CouponBalance;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The customer's ONE paper for everything they hold in coupons, and the box
 * that emails it (the owner's decision, 2026-12-24).
 *
 * After each use the customer's copy shows an old figure. The office presses
 * Send: one email, one paper with the balance left, where it came from and
 * where it was used. Nothing goes out by itself.
 */
final class LimoCouponBalanceSendTest extends TestCase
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
        Setting::set('company.name', 'Demo Cars Co.');

        // Module routes register at boot, gated on the module already being
        // installed, which it was not until the line above.
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    private function customer(string $name = 'Helen Friberg', ?string $email = 'guest@example.com'): LimoCustomer
    {
        return LimoCustomer::query()->create(['name' => $name, 'phone' => '+973 3900 1234', 'email' => $email]);
    }

    /**
     * @param  Carbon|null|false  $until  the last day; null = no limit; false = 20 Sep 2027
     */
    private function coupon(?LimoCustomer $customer, string $code, float $amount, Carbon|null|false $until = false): LimoCoupon
    {
        return LimoCoupon::query()->create([
            'code' => $code,
            'customer_id' => $customer?->id,
            'leg_reference' => '7' . substr($code, -4),
            'amount' => $amount,
            'expires_at' => $until === false ? Carbon::parse('2027-09-20 23:59:59') : $until,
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

    /* ── The Send box ────────────────────────────────────────────────────── */

    public function test_the_box_opens_on_the_customers_balance_with_their_address_filled_in(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->coupon($helen, 'CPN-0002', 52);

        Livewire::test(CouponBalanceSend::class)
            // Closed until asked: it sits on three pages and draws nothing.
            ->assertDontSeeHtml('data-coupon-balance-send-box')
            ->call('open', $helen->id)
            ->assertSet('customerId', $helen->id)
            ->assertSet('email', 'guest@example.com')
            ->assertSeeHtml('data-coupon-balance-send-box')
            ->assertSee('Helen Friberg')
            ->assertSee(ValueFormat::money(86.0))
            ->assertSeeHtml('data-coupon-balance-email')
            ->assertSee('Send')
            ->call('close')
            ->assertSet('customerId', null)
            ->assertSet('email', '')
            ->assertDontSeeHtml('data-coupon-balance-send-box');
    }

    public function test_send_emails_one_paper_and_marks_what_the_customer_holds_as_sent(): void
    {
        Mail::fake();
        $helen = $this->customer();
        $first = $this->coupon($helen, 'CPN-0001', 34);
        $second = $this->coupon($helen, 'CPN-0002', 52);
        $takenBack = app(CouponGiver::class)->give($helen, 20, Carbon::parse('2027-06-01'), 'Apology', $this->owner->id);
        app(CouponGiver::class)->takeBack($takenBack, $this->owner->id);

        Livewire::test(CouponBalanceSend::class)
            ->call('open', $helen->id)
            ->call('send')
            ->assertHasNoErrors()
            ->assertSet('sentTo', 'guest@example.com')
            ->assertSeeHtml('data-coupon-balance-sent')
            ->assertSee('Sent to guest@example.com.')
            // Sent: the address field and the Send button give way to Close.
            ->assertDontSeeHtml('data-coupon-balance-email')
            ->assertDontSeeHtml('data-coupon-balance-send>')
            // The Coupons page redraws its "sent" mark.
            ->assertDispatched('coupon-balance-sent', customerId: $helen->id);

        // ONE email for everything they hold, with the figure of today.
        Mail::assertSent(CouponBalanceMail::class, 1);
        Mail::assertSent(CouponBalanceMail::class, static fn (CouponBalanceMail $mail): bool => $mail->hasTo('guest@example.com')
            && $mail->customerName === 'Helen Friberg'
            && $mail->balance === 86.0
            && $mail->lastDay === '20-Sep-2027'
            && $mail->noLimit === false
            && str_starts_with($mail->pdf, '%PDF-')
            && $mail->filename === 'coupon-balance-2026-12-10.pdf');
        Mail::assertNotSent(CouponVoucherMail::class);

        // Remembered on every coupon that still stands, so the list can say
        // whether the customer's copy is up to date. Not on one taken back.
        foreach ([$first, $second] as $coupon) {
            $this->assertSame('guest@example.com', $coupon->fresh()?->sent_to);
            $this->assertNotNull($coupon->fresh()?->sent_at);
        }
        $this->assertNull($takenBack->fresh()?->sent_at);

        $holding = CouponBalance::ofCustomer((int) $helen->id);
        $this->assertSame('guest@example.com', $holding?->sentTo());
        $this->assertFalse($holding?->changedSinceSent());
    }

    public function test_an_address_that_is_not_one_is_refused_and_nothing_goes_out(): void
    {
        Mail::fake();
        $helen = $this->customer();
        $coupon = $this->coupon($helen, 'CPN-0001', 34);

        Livewire::test(CouponBalanceSend::class)
            ->call('open', $helen->id)
            ->set('email', 'not-an-address')
            ->call('send')
            ->assertHasErrors(['email'])
            ->assertSet('sentTo', '')
            ->set('email', '')
            ->call('send')
            ->assertHasErrors(['email']);

        Mail::assertNothingSent();
        $this->assertNull($coupon->fresh()?->sent_at);
    }

    /** The address on file is often whoever placed the booking, not whoever paid. */
    public function test_a_corrected_address_is_used_and_offered_the_next_time(): void
    {
        Mail::fake();
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);

        Livewire::test(CouponBalanceSend::class)
            ->call('open', $helen->id)
            ->set('email', ' accounts@example.com ')
            ->call('send')
            ->assertHasNoErrors()
            ->assertSet('sentTo', 'accounts@example.com');

        Mail::assertSent(CouponBalanceMail::class, static fn (CouponBalanceMail $mail): bool => $mail->hasTo('accounts@example.com'));
        // The customer's own address is theirs: one that is on file is not overwritten.
        $this->assertSame('guest@example.com', $helen->fresh()?->email);

        // Next time the box offers where the paper last went.
        Livewire::test(CouponBalanceSend::class)
            ->call('open', $helen->id)
            ->assertSet('email', 'accounts@example.com')
            ->assertSee('Already sent to accounts@example.com on')
            ->assertSee('Send again')
            ->assertDontSee('The balance has changed since then.');
    }

    public function test_a_customer_with_no_address_on_file_gets_an_empty_field_and_the_typed_one_is_kept(): void
    {
        Mail::fake();
        $helen = $this->customer(email: null);
        $this->coupon($helen, 'CPN-0001', 34);

        Livewire::test(CouponBalanceSend::class)
            ->call('open', $helen->id)
            ->assertSet('email', '')
            ->call('send')
            ->assertHasErrors(['email'])
            ->set('email', 'helen@example.com')
            ->call('send')
            ->assertHasNoErrors();

        Mail::assertSent(CouponBalanceMail::class, 1);
        // Learned, so the next email to this customer already knows it.
        $this->assertSame('helen@example.com', $helen->fresh()?->email);
    }

    public function test_the_box_says_when_the_copy_the_customer_holds_is_out_of_date(): void
    {
        Mail::fake();
        $helen = $this->customer();
        $coupon = $this->coupon($helen, 'CPN-0001', 34);

        Livewire::test(CouponBalanceSend::class)->call('open', $helen->id)->call('send')->assertHasNoErrors();

        // Used after the paper went out.
        $this->travel(2)->hours();
        $this->spend($coupon, 10);

        Livewire::test(CouponBalanceSend::class)
            ->call('open', $helen->id)
            ->assertSee('Already sent to guest@example.com on')
            ->assertSee('The balance has changed since then.')
            ->assertSee(ValueFormat::money(24.0));
    }

    /** Taken back, or given a new last day: the customer's copy is wrong then too. */
    public function test_a_coupon_taken_back_or_a_new_last_day_makes_the_sent_copy_out_of_date(): void
    {
        Mail::fake();
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $gift = app(CouponGiver::class)->give($helen, 20, Carbon::parse('2027-06-01'), 'Apology', $this->owner->id);

        Livewire::test(CouponBalanceSend::class)->call('open', $helen->id)->call('send')->assertHasNoErrors();
        $this->assertFalse(CouponBalance::ofCustomer((int) $helen->id)?->changedSinceSent());

        $this->travel(2)->hours();
        app(CouponGiver::class)->takeBack($gift, $this->owner->id);
        $this->assertTrue(CouponBalance::ofCustomer((int) $helen->id)?->changedSinceSent(), 'A coupon was taken back after the paper went out.');

        // Sent again: up to date once more.
        $this->travel(1)->hours();
        Livewire::test(CouponBalanceSend::class)->call('open', $helen->id)->call('send')->assertHasNoErrors();
        $this->assertFalse(CouponBalance::ofCustomer((int) $helen->id)?->changedSinceSent());

        $this->travel(2)->hours();
        $this->assertSame(1, app(CouponGiver::class)->changeLastDay((int) $helen->id, null));
        $this->assertTrue(CouponBalance::ofCustomer((int) $helen->id)?->changedSinceSent(), 'The last day was changed after the paper went out.');
    }

    /** Mail leans on something outside the app: a failure is said in the box, not as an error page. */
    public function test_a_failed_send_is_said_in_the_box_and_nothing_is_marked_as_sent(): void
    {
        $helen = $this->customer();
        $coupon = $this->coupon($helen, 'CPN-0001', 34);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('550 Mailbox unavailable'));

        Livewire::test(CouponBalanceSend::class)
            ->call('open', $helen->id)
            ->call('send')
            ->assertHasErrors(['email'])
            ->assertSee('Could not send: 550 Mailbox unavailable')
            ->assertSet('sentTo', '')
            ->assertNotDispatched('coupon-balance-sent');

        $this->assertNull($coupon->fresh()?->sent_at);
    }

    public function test_nothing_goes_out_while_emails_to_customers_are_on_hold(): void
    {
        Mail::fake();
        Setting::set(CustomerMailer::HOLD_KEY, true);
        $helen = $this->customer();
        $coupon = $this->coupon($helen, 'CPN-0001', 34);

        Livewire::test(CouponBalanceSend::class)
            ->call('open', $helen->id)
            ->call('send')
            ->assertHasErrors(['email'])
            ->assertSee('Emails to customers are on hold for this database. Nothing was sent.');

        Mail::assertNothingSent();
        $this->assertNull($coupon->fresh()?->sent_at);
    }

    public function test_a_customer_who_never_had_a_coupon_opens_nothing(): void
    {
        $nobody = $this->customer('No Coupons Demo');

        Livewire::test(CouponBalanceSend::class)
            ->call('open', $nobody->id)
            ->assertSet('customerId', null)
            ->assertDontSeeHtml('data-coupon-balance-send-box')
            ->call('open', 999)
            ->assertSet('customerId', null)
            // Send with nobody chosen does nothing.
            ->call('send')
            ->assertHasNoErrors();
    }

    /** Opened by its own checked action, never by a customer the browser names. */
    #[DataProvider('lockedOnTheBox')]
    public function test_the_browser_cannot_set_who_the_paper_is_about(string $property, int|string $value): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(CouponBalanceSend::class)->set($property, $value);
    }

    /**
     * @return array<string, array{0: string, 1: int|string}>
     */
    public static function lockedOnTheBox(): array
    {
        return ['the customer' => ['customerId', 1], 'where it went' => ['sentTo', 'someone@example.com']];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function whoMaySend(): array
    {
        return [
            'whoever writes limousine bookings' => ['limousine.booking'],
            'whoever writes rental orders' => ['rental.order'],
        ];
    }

    /** The two places a balance is used: whoever used it sends the customer what is left. */
    #[DataProvider('whoMaySend')]
    public function test_whoever_takes_bookings_or_rental_orders_may_send_it(string $model): void
    {
        Mail::fake();
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->actingAs($this->staff($model));

        Livewire::test(CouponBalanceSend::class)
            ->call('open', $helen->id)
            ->assertSeeHtml('data-coupon-balance-send-box')
            ->call('send')
            ->assertHasNoErrors();

        Mail::assertSent(CouponBalanceMail::class, 1);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function whoMayNotSend(): array
    {
        return [
            'reads bookings only' => ['limousine.booking', false],
            'reads rental orders only' => ['rental.order', false],
            'works in another app' => ['contacts.partner', true],
        ];
    }

    #[DataProvider('whoMayNotSend')]
    public function test_nobody_else_opens_the_box_or_sends(string $model, bool $write): void
    {
        Mail::fake();
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);
        $this->actingAs($this->staff($model, $write));

        // The box sits on pages they may open: it draws nothing for them.
        Livewire::test(CouponBalanceSend::class)->assertOk()->assertDontSeeHtml('data-coupon-balance-send-box');
        Livewire::test(CouponBalanceSend::class)->call('open', $helen->id)->assertForbidden();
        Livewire::test(CouponBalanceSend::class)->call('send')->assertForbidden();

        Mail::assertNothingSent();
    }

    /* ── On the Coupons page ─────────────────────────────────────────────── */

    public function test_the_coupons_page_opens_the_box_for_the_customer_on_the_line(): void
    {
        Mail::fake();
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 34);

        $page = Livewire::test(Coupons::class)
            ->assertSeeHtml('data-holder-send')
            ->assertSeeHtml("open-coupon-balance-send', { customerId: " . $helen->id . ' })')
            ->assertSee('Email the balance to the customer')
            ->assertDontSee('Send the balance again')
            ->assertDontSeeHtml('data-coupon-sent');

        Livewire::test(CouponBalanceSend::class)->call('open', $helen->id)->call('send')->assertHasNoErrors();

        // The box says it sent: the page hears it and draws the line again.
        $page->dispatch('coupon-balance-sent', customerId: $helen->id)
            ->assertSee('Send the balance again')
            ->assertSeeHtml('data-coupon-sent')
            ->assertSeeHtml('Sent to guest@example.com on 10-Dec-26')
            ->assertDontSeeHtml('data-coupon-out-of-date');
    }

    /* ── The paper ───────────────────────────────────────────────────────── */

    public function test_the_paper_says_what_is_left_where_it_came_from_and_where_it_went(): void
    {
        $helen = $this->customer();
        $trip = $this->coupon($helen, 'CPN-0001', 45, Carbon::parse('2027-09-20 23:59:59'));
        $this->spend($trip, 15, 'BK/00031');
        $gift = app(CouponGiver::class)->give($helen, 25, null, 'Apology for a late car', $this->owner->id);
        $this->coupon($helen, 'CPN-0003', 20, now()->subDay());

        $data = app(CouponBalancePdf::class)->viewData(CouponBalance::ofCustomer((int) $helen->id) ?? $this->fail('No balance.'));

        $this->assertSame('Helen Friberg', $data['customerName']);
        $this->assertSame('10-Dec-2026', $data['date']);
        // 90 given, 15 used, 20 ran out: 55 can be spent today.
        $this->assertSame(55.0, $data['balance']);
        $this->assertSame(90.0, $data['issued']);
        $this->assertSame(15.0, $data['used']);
        $this->assertSame(20.0, $data['ranOut']);
        // One part ends on a day, the other never: the paper says so, and how much ends first.
        $this->assertFalse($data['noLimit']);
        $this->assertTrue($data['lastDaysDiffer']);
        $this->assertSame(30.0, $data['endingFirst']);
        $this->assertSame('20-Sep-2027', $data['lastDay']);

        $lines = collect($data['lines'])->keyBy('code');
        $this->assertCount(3, $lines);
        $this->assertSame(
            ['code' => 'CPN-0001', 'about' => 'Cancelled trip 70001', 'on' => '10-Dec-2026', 'amount' => 45.0, 'used' => 15.0, 'left' => 30.0, 'until' => '20-Sep-2027', 'expired' => false],
            $lines['CPN-0001'],
        );
        $this->assertSame('Credit from the company', $lines[$gift->code]['about']);
        $this->assertSame('No limit', $lines[$gift->code]['until']);
        $this->assertSame(25.0, $lines[$gift->code]['left']);
        // Ran out: listed, with nothing left to spend, and never in the balance.
        $this->assertTrue($lines['CPN-0003']['expired']);
        $this->assertSame(0.0, $lines['CPN-0003']['left']);

        $this->assertCount(1, $data['uses']);
        $this->assertSame('BK/00031', $data['uses'][0]['reference']);
        $this->assertSame(15.0, $data['uses'][0]['amount']);

        $html = view('limousine::coupon-balance-pdf', $data)->render();
        $this->assertStringContainsString('Helen Friberg', $html);
        $this->assertStringContainsString(ValueFormat::money(55.0), $html);
        $this->assertStringContainsString('Cancelled trip 70001', $html);
        $this->assertStringContainsString('BK/00031', $html);
        $this->assertStringContainsString('No limit', $html);
        $this->assertStringContainsString('Demo Cars Co.', $html);
        // The reason on a coupon is a note for staff: the customer's paper does not carry it.
        $this->assertStringNotContainsString('Apology for a late car', $html);
    }

    public function test_a_balance_with_no_last_day_says_no_limit_on_the_paper(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 45, null);

        $data = app(CouponBalancePdf::class)->viewData(CouponBalance::ofCustomer((int) $helen->id) ?? $this->fail('No balance.'));

        $this->assertTrue($data['noLimit']);
        $this->assertFalse($data['lastDaysDiffer']);
        $this->assertSame('No limit', $data['lastDay']);
        $this->assertStringContainsString('No limit', view('limousine::coupon-balance-pdf', $data)->render());
    }

    /** What was taken back is not the customer's: off the paper, unless they spent some of it first. */
    public function test_a_coupon_taken_back_is_left_off_unless_part_of_it_was_spent(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 40);
        $unused = app(CouponGiver::class)->give($helen, 20, Carbon::parse('2027-06-01'), 'Apology', $this->owner->id);
        $partSpent = app(CouponGiver::class)->give($helen, 30, Carbon::parse('2027-06-01'), 'Apology', $this->owner->id);
        $this->spend($partSpent, 12, 'BK/00040');
        app(CouponGiver::class)->takeBack($unused, $this->owner->id);
        app(CouponGiver::class)->takeBack($partSpent, $this->owner->id);

        $data = app(CouponBalancePdf::class)->viewData(CouponBalance::ofCustomer((int) $helen->id) ?? $this->fail('No balance.'));
        $lines = collect($data['lines'])->keyBy('code');

        $this->assertFalse($lines->has($unused->code));
        // The part they spent stays, so the use below it has a line to belong to.
        $this->assertSame(
            ['amount' => 12.0, 'used' => 12.0, 'left' => 0.0, 'until' => 'Taken back', 'expired' => false],
            array_intersect_key($lines[$partSpent->code], array_flip(['amount', 'used', 'left', 'until', 'expired'])),
        );
        // And the figures add up: given − used = left.
        $this->assertSame(52.0, $data['issued']);
        $this->assertSame(12.0, $data['used']);
        $this->assertSame(40.0, $data['balance']);
        $this->assertSame(0.0, $data['ranOut']);
        $this->assertSame('BK/00040', $data['uses'][0]['reference']);
    }

    public function test_the_paper_is_a_pdf_and_downloads_for_whoever_may_open_coupons(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 45);
        $this->coupon($helen, 'CPN-0002', 25, null);

        $response = $this->get('/app/limousine/coupon/customer/' . $helen->id . '/pdf')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="coupon-balance-2026-12-10.pdf"');
        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());

        // Reading is enough: the paper is handed over at the desk too.
        $this->actingAs($this->staff('limousine.booking', write: false));
        $this->get('/app/limousine/coupon/customer/' . $helen->id . '/pdf')->assertOk();
    }

    public function test_the_paper_is_not_for_people_who_cannot_open_coupons_or_customers_with_none(): void
    {
        $helen = $this->customer();
        $this->coupon($helen, 'CPN-0001', 45);
        $nobody = $this->customer('No Coupons Demo');

        // Nothing to print for a customer who never had a coupon, or who is not on file.
        $this->get('/app/limousine/coupon/customer/' . $nobody->id . '/pdf')->assertNotFound();
        $this->get('/app/limousine/coupon/customer/999/pdf')->assertNotFound();

        // Rental staff may SEND a balance they just used, but the page of coupons is not theirs.
        $this->actingAs($this->staff('rental.order'));
        $this->get('/app/limousine/coupon/customer/' . $helen->id . '/pdf')->assertForbidden();

        \Illuminate\Support\Facades\Auth::guard('web')->logout();
        $this->get('/app/limousine/coupon/customer/' . $helen->id . '/pdf')->assertRedirect('/login');
    }

    /* ── The email ───────────────────────────────────────────────────────── */

    /**
     * Mail::fake() never renders the body, so a broken template would pass
     * every test above and still fail the moment somebody presses Send.
     */
    public function test_the_email_says_the_balance_and_its_last_day_and_carries_the_paper(): void
    {
        $mail = new CouponBalanceMail(
            customerName: 'Helen Friberg',
            balance: 86.0,
            lastDay: '20-Sep-2027',
            noLimit: false,
            pdf: '%PDF-fake',
            filename: 'coupon-balance-2026-12-10.pdf',
        );

        $html = $mail->render();
        $this->assertStringContainsString('Your coupon balance', $html);
        $this->assertStringContainsString(ValueFormat::money(86.0), $html);
        $this->assertStringContainsString('Valid until 20-Sep-2027', $html);
        $this->assertStringContainsString('Helen Friberg', $html);
        $this->assertStringContainsString('coupon-balance-2026-12-10.pdf', $html);
        $this->assertSame('Demo Cars Co. — Your coupon balance', $mail->envelope()->subject);

        $attachments = $mail->attachments();
        $this->assertCount(1, $attachments);
        $this->assertSame('coupon-balance-2026-12-10.pdf', $attachments[0]->as);
    }

    public function test_the_email_of_a_balance_with_no_last_day_says_so(): void
    {
        $html = (new CouponBalanceMail(
            customerName: 'Helen Friberg',
            balance: 86.0,
            lastDay: 'No limit',
            noLimit: true,
            pdf: '%PDF-fake',
            filename: 'coupon-balance-2026-12-10.pdf',
        ))->render();

        $this->assertStringContainsString('No last day', $html);
        $this->assertStringNotContainsString('Valid until', $html);
    }

    /** Its wording is the owner's to change, like every other email to a customer. */
    public function test_its_wording_is_on_the_customer_emails_page(): void
    {
        Mail::fake();

        Livewire::test(CustomerEmailSettings::class)
            ->assertSee('Coupon balance')
            ->call('openTab', 'coupon_balance')
            ->set('types.coupon_balance.intro', 'Dear {customer}, you hold {value} with us until {valid_until}.')
            ->call('save')
            ->assertHasNoErrors()
            ->set('testEmail', 'owner@example.com')
            ->call('sendTest')
            ->assertHasNoErrors();

        Mail::assertSent(CustomerDocumentMail::class, static fn (CustomerDocumentMail $mail): bool => $mail->hasTo('owner@example.com')
            && str_contains($mail->document->subject, 'Your coupon balance'));

        $html = (new CouponBalanceMail(
            customerName: 'Helen Friberg',
            balance: 86.0,
            lastDay: '20-Sep-2027',
            noLimit: false,
            pdf: '%PDF-fake',
            filename: 'coupon-balance.pdf',
        ))->render();

        $this->assertStringContainsString('Dear Helen Friberg, you hold ' . ValueFormat::money(86.0) . ' with us until 20-Sep-2027.', $html);
    }

    /* ── One coupon's own paper and email, with no last day ──────────────── */

    public function test_one_coupons_paper_and_email_say_no_limit_instead_of_a_blank(): void
    {
        $helen = $this->customer();
        $coupon = $this->coupon($helen, 'CPN-0001', 45, null);

        $data = app(CouponVoucherPdf::class)->viewData($coupon);
        $this->assertSame('No limit', $data['expiresOn']);
        $this->assertTrue($data['noLimit']);
        $this->assertFalse($data['expired']);
        $this->assertStringContainsString('No limit', view('limousine::coupon-voucher-pdf', $data)->render());
        $this->assertStringStartsWith('%PDF-', app(CouponVoucherPdf::class)->render($coupon));

        $html = (new CouponVoucherMail(
            coupon: $coupon,
            companyName: 'Demo Cars Co.',
            remaining: 45.0,
            pdf: '%PDF-fake',
            filename: 'coupon.pdf',
        ))->render();
        $this->assertStringContainsString('No last day', $html);
        $this->assertStringNotContainsString('Valid until', $html);

        // A dated coupon still names its day.
        $dated = $this->coupon($helen, 'CPN-0002', 45);
        $this->assertSame('20-Sep-2027', app(CouponVoucherPdf::class)->viewData($dated)['expiresOn']);
        $this->assertFalse(app(CouponVoucherPdf::class)->viewData($dated)['noLimit']);
    }
}
