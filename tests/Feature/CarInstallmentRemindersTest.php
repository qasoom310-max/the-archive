<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Mail\CustomerMailer;
use App\Erp\Modules\ModuleManager;
use App\Erp\Notifications\NotificationItem;
use App\Erp\Settings\Setting;
use App\Erp\Settings\SettingManager;
use App\Mail\CustomerDocumentMail;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Modules\Rental\Livewire\CarInstallments;
use Modules\Rental\Models\CarFinance;
use Modules\Rental\Models\CarFinancePayment;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Services\CarInstallmentReminders;
use Modules\Rental\Support\RentalNotifications;
use Tests\TestCase;

/**
 * The car installments reminder: on the day a payment is due, and every
 * morning while it is late, one email to the owner and the accountant, and a
 * line on their bell.
 */
final class CarInstallmentRemindersTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $accountant;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        app(SettingManager::class)->flush();
        Setting::set('currency.default', 'BHD');
        app(ModuleManager::class)->install('rental');
        Route::middleware('web')->group(base_path('Modules/Rental/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
        Carbon::setTestNow(Carbon::parse('2026-12-24 09:05:00'));

        $this->owner = User::factory()->create(['name' => 'Owner One', 'email' => 'owner@demo.test', 'is_admin' => true, 'is_super_admin' => true]);
        $this->accountant = User::factory()->create(['name' => 'Accountant One', 'email' => 'accounts@demo.test', 'is_accountant' => true]);
        $this->admin = User::factory()->create(['name' => 'Admin One', 'email' => 'admin@demo.test', 'is_admin' => true]);
        $this->staff = User::factory()->create(['name' => 'Staff One', 'email' => 'staff@demo.test']);
        $this->actingAs($this->owner);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function finance(string $name, string $first, string $last, float $monthly = 150.0): CarFinance
    {
        $car = Vehicle::query()->create(['name' => $name, 'plate_no' => (string) random_int(100000, 999999), 'daily_rate' => 10]);

        return CarFinance::query()->create([
            'vehicle_id' => $car->id,
            'kind' => CarFinance::KIND_INSTALLMENTS,
            'payee' => 'Bank One',
            'monthly_amount' => $monthly,
            'first_due_on' => $first,
            'last_due_on' => $last,
        ]);
    }

    private function paid(CarFinance $finance, string $dueOn, float $amount): void
    {
        CarFinancePayment::query()->create([
            'car_finance_id' => $finance->id,
            'due_on' => $dueOn,
            'amount' => $amount,
            'paid_on' => Carbon::now()->toDateString(),
            'transaction_no' => 'TRX-' . random_int(1000, 9999),
            'confirmed_by_user_id' => $this->accountant->id,
            'confirmed_at' => Carbon::now(),
        ]);
    }

    private function reminders(): CarInstallmentReminders
    {
        return app(CarInstallmentReminders::class);
    }

    public function test_nothing_due_sends_nothing(): void
    {
        $this->finance('Later Car', '2027-01-05', '2027-06-05');

        $this->assertSame(0, $this->reminders()->run());
        Mail::assertNothingSent();
    }

    public function test_on_the_due_day_the_owner_and_the_accountant_get_one_email_with_every_car(): void
    {
        $today = $this->finance('Today Car', '2026-12-24', '2027-05-24');
        $late = $this->finance('Late Car', '2026-11-10', '2027-05-10', 200.0);
        $later = $this->finance('Later Car', '2027-01-05', '2027-06-05');
        $before = (string) $today->fresh()?->getRawOriginal('updated_at');

        Carbon::setTestNow(Carbon::parse('2026-12-24 09:06:00'));
        $this->assertSame(2, $this->reminders()->run());

        Mail::assertSent(CustomerDocumentMail::class, 2);
        foreach (['owner@demo.test', 'accounts@demo.test'] as $address) {
            Mail::assertSent(CustomerDocumentMail::class, static function (CustomerDocumentMail $mail) use ($address): bool {
                $facts = $mail->document->facts;

                return $mail->hasTo($address)
                    && $mail->document->subject === 'Car installments to pay: 2 cars, 550.00 BD'
                    // The oldest first: the late car, two payments of 200.
                    && str_starts_with($facts[0][0], 'Late Car')
                    && str_contains($facts[0][1], '400.00 BD')
                    && str_contains($facts[0][1], '2 payments, the oldest was due 10 Nov 2026')
                    && str_starts_with($facts[1][0], 'Today Car')
                    && str_contains($facts[1][1], '150.00 BD · due today · Bank One')
                    && $facts[2] === ['Total to pay', '550.00 BD']
                    && $mail->document->button !== null
                    && str_ends_with($mail->document->button['url'], '/app/rental/car_installments');
            });
        }

        $this->assertSame('2026-12-24', $today->fresh()?->last_reminded_on?->toDateString());
        $this->assertSame('2026-12-24', $late->fresh()?->last_reminded_on?->toDateString());
        $this->assertNull($later->fresh()?->last_reminded_on);
        // A reminder is not a change to the car's answer.
        $this->assertSame($before, (string) $today->fresh()?->getRawOriginal('updated_at'));
    }

    public function test_it_is_sent_once_a_day_and_again_the_next_morning_while_it_is_not_paid(): void
    {
        $finance = $this->finance('Today Car', '2026-12-24', '2027-05-24');

        $this->assertSame(2, $this->reminders()->run());
        Carbon::setTestNow(Carbon::parse('2026-12-24 15:05:00'));
        $this->assertSame(0, $this->reminders()->run());
        Mail::assertSent(CustomerDocumentMail::class, 2);

        Carbon::setTestNow(Carbon::parse('2026-12-25 08:05:00'));
        $this->assertSame(2, $this->reminders()->run());
        Mail::assertSent(CustomerDocumentMail::class, 4);
        Mail::assertSent(CustomerDocumentMail::class, static fn (CustomerDocumentMail $mail): bool => str_contains($mail->document->facts[0][1], 'late, was due 24 Dec 2026'));

        // Paid: the next morning is quiet.
        $this->paid($finance, '2026-12-24', 150.0);
        Carbon::setTestNow(Carbon::parse('2026-12-26 08:05:00'));
        $this->assertSame(0, $this->reminders()->run());
        Mail::assertSent(CustomerDocumentMail::class, 4);
    }

    public function test_a_payment_taken_back_is_to_pay_again(): void
    {
        $finance = $this->finance('Today Car', '2026-12-24', '2027-05-24');
        $this->paid($finance, '2026-12-24', 150.0);
        $this->assertSame([], $this->reminders()->due());

        CarFinancePayment::query()->update(['cancelled_at' => Carbon::now(), 'cancelled_by_user_id' => $this->owner->id]);

        $this->assertCount(1, $this->reminders()->due());
    }

    public function test_nothing_goes_out_at_night(): void
    {
        $this->finance('Today Car', '2026-12-24', '2027-05-24');

        Carbon::setTestNow(Carbon::parse('2026-12-24 07:55:00'));
        $this->assertSame(0, $this->reminders()->run());
        Carbon::setTestNow(Carbon::parse('2026-12-24 20:05:00'));
        $this->assertSame(0, $this->reminders()->run());
        Mail::assertNothingSent();

        // The first run of the morning sends it.
        Carbon::setTestNow(Carbon::parse('2026-12-24 08:05:00'));
        $this->assertSame(2, $this->reminders()->run());
    }

    public function test_a_paused_person_and_one_without_an_email_are_left_out(): void
    {
        $this->finance('Today Car', '2026-12-24', '2027-05-24');
        $this->accountant->forceFill(['is_paused' => true])->save();
        User::factory()->create(['name' => 'Second Accountant', 'email' => null, 'is_accountant' => true]);

        $this->assertSame(1, $this->reminders()->run());
        Mail::assertSent(CustomerDocumentMail::class, 1);
        Mail::assertSent(CustomerDocumentMail::class, static fn (CustomerDocumentMail $mail): bool => $mail->hasTo('owner@demo.test'));
    }

    public function test_the_hold_on_customer_emails_does_not_stop_it(): void
    {
        $this->finance('Today Car', '2026-12-24', '2027-05-24');
        Setting::set(CustomerMailer::HOLD_KEY, true);

        $this->assertSame(2, $this->reminders()->run());
        Mail::assertSent(CustomerDocumentMail::class, 2);
    }

    public function test_a_day_on_which_no_email_went_out_is_not_marked_as_reminded(): void
    {
        $finance = $this->finance('Today Car', '2026-12-24', '2027-05-24');
        User::query()->update(['email' => null]);

        $this->assertSame(0, $this->reminders()->run());
        $this->assertNull($finance->fresh()?->last_reminded_on);

        // An address is added during the day: the next run sends it.
        User::query()->whereKey($this->owner->id)->update(['email' => 'owner@demo.test']);
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:05:00'));
        $this->assertSame(1, $this->reminders()->run());
        $this->assertSame('2026-12-24', $finance->fresh()?->last_reminded_on?->toDateString());
    }

    public function test_the_bell_shows_it_to_the_owner_and_the_accountant_only(): void
    {
        $bell = static fn (User $user): array => array_values(array_filter(
            app(RentalNotifications::class)->for($user),
            static fn (NotificationItem $item): bool => $item->title === 'Car installments to pay',
        ));

        $this->assertSame([], $bell($this->accountant));

        $this->finance('Today Car', '2026-12-24', '2027-05-24');
        $item = $bell($this->accountant)[0] ?? null;
        $this->assertNotNull($item);
        $this->assertSame('warning', $item->level);
        $this->assertSame('1 to pay today', $item->description);
        $this->assertStringEndsWith('/app/rental/car_installments', $item->url);
        $this->assertCount(1, $bell($this->owner));
        $this->assertSame([], $bell($this->admin));
        $this->assertSame([], $bell($this->staff));

        // A late one turns it red.
        $this->finance('Late Car', '2026-11-10', '2027-05-10');
        $item = $bell($this->owner)[0];
        $this->assertSame('critical', $item->level);
        $this->assertSame('2 to pay, late: 1', $item->description);
    }

    public function test_the_test_button_sends_the_email_to_the_person_pressing_only(): void
    {
        RateLimiter::clear('car-installments-test:' . $this->accountant->id);
        $finance = $this->finance('Today Car', '2026-12-24', '2027-05-24');

        Livewire::actingAs($this->accountant)->test(CarInstallments::class)
            ->call('sendTestReminder')
            ->assertHasNoErrors();

        Mail::assertSent(CustomerDocumentMail::class, 1);
        Mail::assertSent(CustomerDocumentMail::class, static fn (CustomerDocumentMail $mail): bool => $mail->hasTo('accounts@demo.test')
            && str_starts_with($mail->document->subject, 'Test: Car installments to pay: 1 car, 150.00 BD')
            && str_contains($mail->document->paragraphs[0], 'This is a test'));
        // A test is not the day's reminder: the real one still goes out.
        $this->assertNull($finance->fresh()?->last_reminded_on);
    }

    public function test_the_test_email_says_so_when_nothing_is_to_pay(): void
    {
        RateLimiter::clear('car-installments-test:' . $this->owner->id);

        Livewire::test(CarInstallments::class)->call('sendTestReminder')->assertHasNoErrors();

        Mail::assertSent(CustomerDocumentMail::class, static fn (CustomerDocumentMail $mail): bool => $mail->hasTo('owner@demo.test')
            && $mail->document->subject === 'Test: Car installments: nothing to pay today'
            && $mail->document->facts === []);
    }

    public function test_the_test_button_is_refused_without_an_address_after_three_presses_and_to_other_people(): void
    {
        RateLimiter::clear('car-installments-test:' . $this->owner->id);

        // Three go out, the fourth is refused.
        $page = Livewire::test(CarInstallments::class);
        $page->call('sendTestReminder')->call('sendTestReminder')->call('sendTestReminder')->assertHasNoErrors();
        $page->call('sendTestReminder')->assertHasErrors('reminder');
        Mail::assertSent(CustomerDocumentMail::class, 3);

        // No address on the account: nothing is sent, and the page says why.
        $this->accountant->forceFill(['email' => null])->save();
        Livewire::actingAs($this->accountant)->test(CarInstallments::class)
            ->call('sendTestReminder')
            ->assertHasErrors('reminder')
            ->assertSee('Your account has no email address');
        Mail::assertSent(CustomerDocumentMail::class, 3);

        Livewire::actingAs($this->staff)->test(CarInstallments::class)->assertForbidden();
    }

    public function test_the_page_names_who_gets_the_reminder_and_who_cannot_be_reached(): void
    {
        User::factory()->create(['name' => 'Second Accountant', 'email' => null, 'is_accountant' => true]);

        Livewire::test(CarInstallments::class)
            ->assertSeeHtml('data-reminder-box')
            ->assertSee('The email goes to: Owner One, Accountant One.')
            ->assertSee('Second Accountant has no email address and does not get the reminder.')
            ->assertDontSee('Admin One');

        User::query()->update(['email' => null]);
        Livewire::test(CarInstallments::class)->assertSee('Nobody gets the email');
    }

    public function test_the_reminder_runs_every_hour(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(static fn (Event $event): bool => $event->description === 'car-installment-reminders');

        $this->assertCount(1, $events);
        $this->assertSame('5 * * * *', $events->first()->expression);
    }

    public function test_arabic(): void
    {
        $this->finance('Today Car', '2026-12-24', '2027-05-24');
        app()->setLocale('ar');

        Livewire::test(CarInstallments::class)
            ->assertSee('تذكير')
            ->assertDontSee('Send me a test email')
            ->assertDontSee('The email goes to');

        $item = array_values(array_filter(
            app(RentalNotifications::class)->for($this->owner),
            static fn (NotificationItem $item): bool => str_contains($item->url, 'car_installments'),
        ))[0] ?? null;
        $this->assertNotNull($item);
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z]{3,}/', $item->title . ' ' . $item->description);
    }
}
