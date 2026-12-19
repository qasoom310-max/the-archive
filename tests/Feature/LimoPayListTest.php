<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Erp\Settings\SettingManager;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Commissions;
use Modules\Limousine\Livewire\DriverPayments;
use Modules\Limousine\Livewire\MoneyPay;
use Modules\Limousine\Livewire\MoneyPayList;
use Modules\Limousine\Livewire\MoneyToPay;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBankAmount;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoDriverPayment;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPayApproval;
use Modules\Limousine\Models\LimoPayApprovalName;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPayWait;
use Modules\Limousine\Models\LimoStartCleanAnswer;
use Modules\Limousine\Services\PayListWriter;
use Modules\Limousine\Support\MoneyOwed;
use Modules\Limousine\Support\PayList;
use Tests\TestCase;

/**
 * Monday's pay list: the three figures (in the bank today, to pay, left after
 * paying), the owner's one yes, "wait until a day" for one name, and what the
 * Money to pay and Pay pages show of both. The yes and the wait are the
 * owner's alone; the page is for the owner and the accountant.
 *
 * @phpstan-import-type Picture from PayList
 */
final class LimoPayListTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $accountant;

    private User $staff;

    private LimoDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        app(SettingManager::class)->flush();
        Setting::set('currency.default', 'BHD');
        app(ModuleManager::class)->install('limousine');
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
        // A Saturday: the pay day ahead is Monday 21 December.
        Carbon::setTestNow(Carbon::parse('2026-12-19 12:00:00'));
        Storage::fake(LimoPayout::PROOF_DISK);

        $this->owner = User::factory()->create(['name' => 'Owner One', 'is_admin' => true, 'is_super_admin' => true]);
        $this->accountant = User::factory()->create(['name' => 'Accountant One', 'is_accountant' => true]);
        $this->staff = User::factory()->create(['name' => 'Staff One']);
        $this->actingAs($this->owner);

        $this->driver = LimoDriver::query()->create(['name' => 'Driver One', 'pay_type' => LimoDriver::PAY_TYPE_COMMISSION, 'commission_amount' => 20]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * The list started on this day: Start clean settled its first name then,
     * so a trip driven later is recorded properly and can be said yes to.
     */
    private function listStartedOn(string $when): void
    {
        $answer = LimoStartCleanAnswer::query()->create([
            'payee_kind' => LimoPayout::PAYEE_COMPANY, 'company_key' => 'firstanswered', 'payee_name' => 'First Answered',
            'answer' => LimoStartCleanAnswer::ALL_PAID, 'system_amount' => 0, 'system_trips' => 0,
            'answered_by_user_id' => $this->owner->id,
        ]);
        $answer->forceFill(['created_at' => $when, 'updated_at' => $when])->saveQuietly();
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function trip(string $when, array $with = []): LimoLeg
    {
        $customer = LimoCustomer::query()->firstOrCreate(['name' => 'Customer One']);
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'status' => LimoBooking::STATUS_CONFIRMED]);
        $leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $booking->id, 'sequence' => 0,
            'status' => LimoLeg::STATUS_COMPLETED, 'start_at' => $when, 'service_type' => LimoLeg::TYPE_TRANSFER,
            'from_location' => 'Hotel One', 'to_location' => 'Airport',
            'rate' => 50, 'net_amount' => 50,
        ]);
        $leg->forceFill($with)->saveQuietly();

        return $leg->refresh();
    }

    private function driverTrip(string $when, float $pay): LimoLeg
    {
        return $this->trip($when, ['driver_id' => $this->driver->id, 'driver' => $this->driver->name, 'driver_payment' => $pay]);
    }

    private function companyTrip(string $when, string $company, float $cost): LimoLeg
    {
        return $this->trip($when, ['car_id' => null, 'vehicle' => 'GMC, black', 'outside_company' => $company, 'outside_cost' => $cost]);
    }

    /** Three names waiting, all from after the list started: 105 + 50 + 5 = 160. */
    private function threeNames(): LimoAgent
    {
        $this->listStartedOn('2026-12-01 08:00:00');
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);

        $this->companyTrip('2026-12-05 09:00:00', 'Company A', 65);
        $this->companyTrip('2026-12-15 09:00:00', 'Company A', 40);
        $this->driverTrip('2026-12-10 09:00:00', 20);
        $this->driverTrip('2026-12-12 09:00:00', 30);
        $this->trip('2026-12-17 09:00:00', ['agent_id' => $agent->id, 'agent_commission' => 5]);

        return $agent;
    }

    /** @return Picture */
    private function picture(): array
    {
        return app(PayList::class)->picture();
    }

    /** The owner's yes to whatever waits for it now. */
    private function yes(): LimoPayApproval
    {
        return app(PayListWriter::class)->sayYes($this->owner, $this->picture()['to_pay_mark']);
    }

    /**
     * Pay what the Pay page ticks for one name, with a proof.
     *
     * @param  list<string>  $leaveOut  lines to untick first
     */
    private function pay(string $who, array $leaveOut = []): void
    {
        $token = (string) $this->post('/app/limousine/money_to_pay/proof', ['file' => UploadedFile::fake()->image('transfer.jpg')])->assertOk()->json('token');

        $page = Livewire::withQueryParams(['who' => $who])->test(MoneyPay::class);
        foreach ($leaveOut as $line) {
            $page->set('ticked.' . $line, false);
        }
        $page->call('attachProof', $token)->call('save')->assertHasNoErrors();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private static function ids(array $rows): array
    {
        return array_column($rows, 'id');
    }

    // ── Who opens it, and the pay day ───────────────────────────────────────

    public function test_only_the_owner_and_the_accountant_open_the_list(): void
    {
        Livewire::test(MoneyPayList::class)->assertOk();
        $this->get('/app/limousine/money_to_pay/pay-list')->assertOk()->assertSee("Monday's pay list");

        $this->actingAs($this->accountant);
        Livewire::test(MoneyPayList::class)->assertOk();

        $this->actingAs($this->staff);
        Livewire::test(MoneyPayList::class)->assertForbidden();
        $this->get('/app/limousine/money_to_pay/pay-list')->assertForbidden();

        // An admin who is neither the owner nor the accountant is kept out too.
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Livewire::test(MoneyPayList::class)->assertForbidden();
    }

    public function test_the_pay_day_is_today_on_a_monday_and_the_next_monday_on_any_other_day(): void
    {
        $this->assertSame('2026-12-21', PayList::payDay(Carbon::parse('2026-12-19 12:00:00'))->toDateString());
        $this->assertSame('2026-12-21', PayList::payDay(Carbon::parse('2026-12-20 23:59:00'))->toDateString());
        $this->assertSame('2026-12-21', PayList::payDay(Carbon::parse('2026-12-21 00:00:00'))->toDateString());
        $this->assertSame('2026-12-28', PayList::payDay(Carbon::parse('2026-12-22 08:00:00'))->toDateString());

        Livewire::test(MoneyPayList::class)->assertSee('Next pay day: Mon 21 Dec.');

        Carbon::setTestNow(Carbon::parse('2026-12-21 09:00:00'));
        Livewire::test(MoneyPayList::class)->assertSee('Pay day is today, Mon 21 Dec.')->assertSee('To pay today');
    }

    // ── The three figures ───────────────────────────────────────────────────

    public function test_the_list_shows_who_waits_for_the_yes_longest_waiting_first(): void
    {
        $agent = $this->threeNames();

        $picture = $this->picture();
        $this->assertSame(['company:companya', 'driver:' . $this->driver->id, 'agent:' . $agent->id], self::ids($picture['to_pay']));
        $this->assertSame([105.0, 50.0, 5.0], array_column($picture['to_pay'], 'amount'));
        $this->assertSame(160000, $picture['to_pay_fils']);
        $this->assertSame([], $picture['approved']);
        $this->assertSame([], $picture['held']);
        $this->assertSame([], $picture['unanswered']);
        // Nobody typed the bank amount: what is left is not known, never a guess.
        $this->assertNull($picture['bank']);
        $this->assertNull($picture['left']);

        Livewire::test(MoneyPayList::class)
            ->assertOk()
            ->assertSeeInOrder(['Company A', 'Driver One', 'Agent One'])
            ->assertSee('To pay on Mon 21 Dec')
            ->assertSee('3 names')
            ->assertSee('160.00 BD')
            ->assertSee('waiting 14 days')
            ->assertSee('Not typed today')
            ->assertSee('Not known yet')
            ->assertSee('Not prepared yet')
            ->assertSee('Yes, pay all 3')
            // What the list does not hold is said on the page.
            ->assertSee('Rent, salaries, other monthly bills and the petty cash are not in it');
    }

    public function test_the_bank_amount_is_typed_by_a_person_and_kept_with_who_typed_it(): void
    {
        $this->threeNames();

        $this->actingAs($this->accountant);
        Livewire::test(MoneyPayList::class)
            ->call('openBank')
            ->set('bankAmount', '6,930')
            ->call('saveBank')
            ->assertHasNoErrors()
            ->assertSee('6,930.00 BD')
            ->assertSee('Prepared by Accountant One')
            // 6,930 less the 160 waiting.
            ->assertSee('6,770.00 BD');

        $bank = LimoBankAmount::query()->sole();
        $this->assertSame(6930.0, $bank->amount);
        $this->assertSame($this->accountant->id, $bank->typed_by_user_id);
        $this->assertSame(6770.0, $this->picture()['left']);

        // A second amount is a new row: the first one stays.
        $this->actingAs($this->owner);
        Livewire::test(MoneyPayList::class)->call('openBank')->set('bankAmount', '7000.500')->call('saveBank')->assertHasNoErrors();
        $this->assertSame(2, LimoBankAmount::query()->count());
        $this->assertSame(7000.5, $this->picture()['bank']['amount'] ?? null);
        $this->assertSame('Owner One', $this->picture()['bank']['by'] ?? null);

        // The figure itself is not written to the activity list every admin reads.
        if (Schema::hasTable('activity_logs')) {
            $this->assertSame(0, \Illuminate\Support\Facades\DB::table('activity_logs')->where('description', 'like', '%6,930%')->orWhere('description', 'like', '%7,000%')->count());
        }

        $this->actingAs($this->staff);
        $this->expectException(AuthorizationException::class);
        app(PayListWriter::class)->typeBank($this->staff, '100');
    }

    public function test_an_amount_that_is_not_plainly_a_number_is_refused_not_guessed(): void
    {
        $this->assertSame(6930.0, PayListWriter::amount('6930'));
        $this->assertSame(6930.0, PayListWriter::amount(' 6,930 '));
        $this->assertSame(1234567.891, PayListWriter::amount('1,234,567.891'));
        $this->assertSame(0.0, PayListWriter::amount('0'));
        $this->assertSame(6930.5, PayListWriter::amount('٦٩٣٠٫٥'));
        $this->assertSame(6930.0, PayListWriter::amount('٦٬٩٣٠'));

        // One and a half, or fifteen? Not guessed.
        $this->assertNull(PayListWriter::amount('1,5'));
        $this->assertNull(PayListWriter::amount('69,30'));
        $this->assertNull(PayListWriter::amount('12.3456'));
        $this->assertNull(PayListWriter::amount('-5'));
        $this->assertNull(PayListWriter::amount('abc'));
        $this->assertNull(PayListWriter::amount(''));
        $this->assertNull(PayListWriter::amount('1e5'));

        Livewire::test(MoneyPayList::class)
            ->call('openBank')
            ->set('bankAmount', '1,5')
            ->call('saveBank')
            ->assertHasErrors(['bankAmount'])
            ->set('bankAmount', '')
            ->call('saveBank')
            ->assertHasErrors(['bankAmount']);

        $this->assertSame(0, LimoBankAmount::query()->count());
    }

    public function test_yesterdays_bank_amount_is_not_in_the_bank_today(): void
    {
        $this->threeNames();
        app(PayListWriter::class)->typeBank($this->owner, '6930');
        $this->assertSame(6770.0, $this->picture()['left']);

        Carbon::setTestNow(Carbon::parse('2026-12-20 09:00:00'));

        $picture = $this->picture();
        $this->assertFalse($picture['bank']['today'] ?? true);
        $this->assertNull($picture['left']);

        Livewire::test(MoneyPayList::class)
            ->assertSee('Not typed today')
            ->assertSee('Last typed: 6,930.00 BD on Sat 19 Dec. That is not today.')
            ->assertSee('Not known yet')
            ->assertDontSee('6,770.00 BD');
    }

    public function test_not_enough_in_the_bank_is_said_and_does_not_stop_the_yes(): void
    {
        $this->threeNames();
        app(PayListWriter::class)->typeBank($this->owner, '100');

        $this->assertSame(-60.0, $this->picture()['left']);

        Livewire::test(MoneyPayList::class)
            ->assertSee('There is not enough in the bank: paying everything here needs 60.00 BD more.')
            ->call('sayYes')
            ->assertHasNoErrors();

        $this->assertSame(100.0, LimoPayApproval::query()->sole()->bank_amount);
        // Still short after the yes: the money said yes to has not left the bank yet.
        $this->assertSame(-60.0, $this->picture()['left']);
    }

    // ── The yes ─────────────────────────────────────────────────────────────

    public function test_one_yes_from_the_owner_covers_every_name_waiting_and_moves_them_to_be_paid(): void
    {
        $agent = $this->threeNames();
        app(PayListWriter::class)->typeBank($this->accountant, '500');

        Livewire::test(MoneyPayList::class)
            ->assertSee('Yes, pay all 3')
            ->call('sayYes')
            ->assertHasNoErrors()
            ->assertSee('Yes kept for 3 names, 160.00 BD.')
            ->assertSee('Nobody is waiting for a yes right now.')
            ->assertSee('Yes given, not paid yet')
            ->assertSee('Yes on Sat 19 Dec')
            ->assertSee('Last yes: Sat 19 Dec at 12:00, by Owner One. 3 names, 160.00 BD.')
            ->assertSee('In the bank that day: 500.00 BD.')
            ->assertDontSee('Yes, pay all');

        $approval = LimoPayApproval::query()->sole();
        $this->assertSame(3, $approval->names);
        $this->assertSame(160.0, $approval->total);
        $this->assertSame(500.0, $approval->bank_amount);
        $this->assertSame('2026-12-21', $approval->pay_day->toDateString());
        $this->assertSame($this->owner->id, $approval->approved_by_user_id);

        $names = LimoPayApprovalName::query()->orderBy('id')->get();
        $this->assertSame(['Company A', 'Driver One', 'Agent One'], $names->pluck('payee_name')->all());
        $this->assertSame([105.0, 50.0, 5.0], $names->pluck('amount')->all());
        // Each line as the owner saw it: what was left on it, and the trip's whole worth.
        $this->assertSame([['left' => 65000, 'full' => 65000], ['left' => 40000, 'full' => 40000]], array_values($names[0]->lines));
        $this->assertSame(105.0, $names[0]->owed);
        $this->assertSame(0.0, $names[0]->paid_before);
        $this->assertSame('companya', $names[0]->company_key);
        $this->assertSame($this->driver->id, $names[1]->driver_id);
        $this->assertSame($agent->id, $names[2]->agent_id);

        $picture = $this->picture();
        $this->assertSame([], $picture['to_pay']);
        $this->assertSame(['company:companya', 'driver:' . $this->driver->id, 'agent:' . $agent->id], self::ids($picture['approved']));
        $this->assertSame(160000, $picture['approved_fils']);
        // 500 in the bank, 160 said yes to and not paid yet.
        $this->assertSame(340.0, $picture['left']);
    }

    public function test_the_yes_and_the_wait_are_the_owners_alone(): void
    {
        $this->threeNames();

        $this->actingAs($this->accountant);
        Livewire::test(MoneyPayList::class)
            ->assertDontSee('Yes, pay all')
            ->assertSee('Only the owner can say yes.')
            ->assertSee("Waiting for the owner's yes")
            ->call('sayYes')
            ->assertForbidden();
        Livewire::test(MoneyPayList::class)->call('openWait', 'company:companya')->assertForbidden();
        Livewire::test(MoneyPayList::class)->call('saveWait')->assertForbidden();
        Livewire::test(MoneyPayList::class)->call('stopWaiting', 1)->assertForbidden();

        $this->assertSame(0, LimoPayApproval::query()->count());
        $this->assertSame(0, LimoPayWait::query()->count());

        // The rule holds below the page too.
        $writer = app(PayListWriter::class);
        foreach ([
            fn () => $writer->sayYes($this->accountant, $this->picture()['to_pay_mark']),
            fn () => $writer->wait($this->accountant, 'company', 'companya', '2026-12-24', 'No'),
            fn () => $writer->stopWaiting($this->accountant, 1),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The accountant was let through.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_yes_to_a_list_that_changed_since_it_was_read_is_refused(): void
    {
        $this->threeNames();

        $page = Livewire::test(MoneyPayList::class)->assertSee('160.00 BD');

        // A trip is driven while the page is open: the yes would be to another total.
        $this->driverTrip('2026-12-19 10:00:00', 25);

        $page->call('sayYes')->assertHasErrors(['yes']);
        $this->assertSame(0, LimoPayApproval::query()->count());

        // Read again, then yes.
        $page->assertSee('185.00 BD')->call('sayYes')->assertHasNoErrors();
        $this->assertSame(185.0, LimoPayApproval::query()->sole()->total);

        // Nothing left to say yes to.
        try {
            app(PayListWriter::class)->sayYes($this->owner, $this->picture()['to_pay_mark']);
            $this->fail('A yes to nobody was kept.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('yes', $e->errors());
        }
        $this->assertSame(1, LimoPayApproval::query()->count());
    }

    public function test_a_yes_never_lands_on_the_same_total_made_of_other_trips(): void
    {
        $this->listStartedOn('2026-12-01 08:00:00');
        $shown = $this->driverTrip('2026-12-10 09:00:00', 50);

        $page = Livewire::test(MoneyPayList::class)->assertSee('Yes, pay this 1 name');

        // The trip on the page is cancelled and another one of the same amount
        // is driven: one name and 50.00 as before, but not what was read.
        $shown->forceFill(['status' => LimoLeg::STATUS_CANCELLED])->saveQuietly();
        $this->driverTrip('2026-12-11 09:00:00', 50);
        $this->assertSame(50000, $this->picture()['to_pay_fils']);

        $page->call('sayYes')->assertHasErrors(['yes']);
        $this->assertSame(0, LimoPayApproval::query()->count());
    }

    public function test_a_trip_driven_after_the_yes_waits_for_the_next_yes(): void
    {
        $this->listStartedOn('2026-12-01 08:00:00');
        $who = 'driver:' . $this->driver->id;
        $this->driverTrip('2026-12-10 09:00:00', 20);
        $this->driverTrip('2026-12-12 09:00:00', 30);
        $this->yes();

        Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00'));
        $late = $this->driverTrip('2026-12-20 09:00:00', 25);

        // The same name stands in both groups: 50 said yes to, 25 new.
        $picture = $this->picture();
        $this->assertSame([$who], self::ids($picture['approved']));
        $this->assertSame(50.0, $picture['approved'][0]['amount']);
        $this->assertSame([$who], self::ids($picture['to_pay']));
        $this->assertSame(25.0, $picture['to_pay'][0]['amount']);
        $this->assertSame(75.0, $picture['to_pay'][0]['full']);
        $this->assertSame(['t' . $late->id], array_column($picture['to_pay'][0]['lines'], 'id'));

        // The accountant reads the same line, worded for someone who is not the owner.
        $this->actingAs($this->accountant);
        Livewire::test(MoneyPayList::class)
            ->assertSee("New since the owner's last yes. This name is owed 75.00 BD in all.")
            ->assertDontSee('New since your last yes');
        $this->actingAs($this->owner);

        Livewire::test(MoneyPayList::class)
            ->assertSee('New since your last yes. This name is owed 75.00 BD in all.')
            ->assertSee('Yes, pay this 1 name')
            ->call('sayYes')
            ->assertHasNoErrors()
            ->assertSee('Yes kept for 1 name, 25.00 BD.');

        $picture = $this->picture();
        $this->assertSame([], $picture['to_pay']);
        $this->assertSame(75.0, $picture['approved'][0]['amount']);
        // The oldest yes still waiting for a payment is the one shown.
        $this->assertSame('2026-12-19', $picture['approved'][0]['yes_at']?->toDateString());
        $this->assertSame('2026-12-20', $picture['approved'][0]['yes_last']?->toDateString());

        // The yes came on two days, so no page says all of it was agreed on the first one.
        Livewire::test(MoneyPayList::class)->assertSee('First yes on Sat 19 Dec');
        Livewire::test(MoneyToPay::class)
            ->assertSee('The owner said yes, the first time on Sat 19 Dec')
            ->assertDontSee('The owner said yes on Sat 19 Dec');
        Livewire::withQueryParams(['who' => $who])->test(MoneyPay::class)
            ->assertSee('The owner said yes to 75.00 BD. The first yes was on Sat 19 Dec.')
            ->assertDontSee('The owner said yes to 75.00 BD on Sat 19 Dec');
    }

    public function test_an_amount_raised_after_the_yes_is_covered_only_up_to_what_the_owner_saw(): void
    {
        $this->listStartedOn('2026-12-01 08:00:00');
        $leg = $this->companyTrip('2026-12-05 09:00:00', 'Company A', 65);
        $this->yes();

        $leg->forceFill(['outside_cost' => 80])->saveQuietly();

        $picture = $this->picture();
        $this->assertSame(65.0, $picture['approved'][0]['amount']);
        $this->assertSame(15.0, $picture['to_pay'][0]['amount']);
        $this->assertStringContainsString('The amount went up after the yes', $picture['to_pay'][0]['lines'][0]['note']);

        // Lowered below the yes: the yes covers what is owed now, no more.
        $leg->forceFill(['outside_cost' => 40])->saveQuietly();
        $picture = $this->picture();
        $this->assertSame(40.0, $picture['approved'][0]['amount']);
        $this->assertSame([], $picture['to_pay']);

        // Raised again and said yes to: the whole amount is covered.
        $leg->forceFill(['outside_cost' => 80])->saveQuietly();
        $this->yes();
        $picture = $this->picture();
        $this->assertSame(80.0, $picture['approved'][0]['amount']);
        $this->assertSame([], $picture['to_pay']);
        $this->assertSame(15.0, LimoPayApprovalName::query()->orderByDesc('id')->first()?->amount);
    }

    public function test_money_that_reached_a_trip_without_naming_it_uses_the_yes_up(): void
    {
        $this->listStartedOn('2026-12-01 08:00:00');
        $who = 'driver:' . $this->driver->id;
        $leg = $this->driverTrip('2026-12-10 09:00:00', 50);
        $this->yes();
        $this->assertSame(50.0, $this->picture()['approved'][0]['amount']);

        // Paid from the older Driver payments page, which names no trip.
        LimoDriverPayment::query()->create(['driver_id' => $this->driver->id, 'amount' => 50, 'paid_on' => '2026-12-19', 'method' => 'cash']);
        $picture = $this->picture();
        $this->assertSame([], $picture['approved']);
        $this->assertSame([], $picture['to_pay']);

        // The trip is then raised. The owner said yes to 50 for it and 50 was
        // paid: the 50 more was never seen, so it is not under that yes.
        $leg->forceFill(['driver_payment' => 100])->saveQuietly();
        $picture = $this->picture();
        $this->assertSame([], $picture['approved']);
        $this->assertSame([$who], self::ids($picture['to_pay']));
        $this->assertSame(50.0, $picture['to_pay'][0]['amount']);

        // Part paid the same way, on a trip seen in full: the yes
        // covers what is still left of it, no more.
        $this->yes();
        LimoDriverPayment::query()->create(['driver_id' => $this->driver->id, 'amount' => 20, 'paid_on' => '2026-12-19', 'method' => 'cash']);
        $picture = $this->picture();
        $this->assertSame(30.0, $picture['approved'][0]['amount']);
        $this->assertSame([], $picture['to_pay']);
    }

    public function test_left_from_before_is_held_to_what_the_owner_saw_for_the_name(): void
    {
        $this->listStartedOn('2026-12-01 08:00:00');
        $who = 'company:companya';
        $first = $this->companyTrip('2026-12-05 09:00:00', 'Company A', 65);
        $this->yes();
        $this->pay($who);
        $this->assertSame([], $this->picture()['approved']);

        // The paid trip turns out to be worth more. The difference is "left
        // from before": no yes has seen it.
        $first->forceFill(['outside_cost' => 80])->saveQuietly();
        $picture = $this->picture();
        $this->assertSame([], $picture['approved']);
        $this->assertSame(15.0, $picture['to_pay'][0]['amount']);
        $this->assertSame([MoneyOwed::REST], array_column($picture['to_pay'][0]['lines'], 'id'));

        // The owner says yes to it, together with a second trip.
        $this->companyTrip('2026-12-15 09:00:00', 'Company A', 40);
        $this->yes();
        $picture = $this->picture();
        $this->assertSame(55.0, $picture['approved'][0]['amount']);
        $this->assertSame([], $picture['to_pay']);

        // Paying the trip alone leaves the 15 under its yes.
        $this->pay($who, [MoneyOwed::REST]);
        $this->assertSame(40.0, LimoPayout::query()->orderByDesc('id')->first()?->amount);
        $picture = $this->picture();
        $this->assertSame(15.0, $picture['approved'][0]['amount']);
        $this->assertSame([], $picture['to_pay']);

        // It is paid, and the old trip is raised once more: 15 again, but
        // not the 15 the yes was given to.
        $this->pay($who);
        $this->assertSame([], $this->picture()['approved']);
        $first->forceFill(['outside_cost' => 95])->saveQuietly();
        $picture = $this->picture();
        $this->assertSame([], $picture['approved']);
        $this->assertSame(15.0, $picture['to_pay'][0]['amount']);
    }

    public function test_paying_takes_a_name_out_of_the_yes_group_and_cancelling_the_payment_brings_it_back(): void
    {
        $agent = $this->threeNames();
        $this->yes();
        app(PayListWriter::class)->typeBank($this->owner, '500');

        $this->pay('company:companya');

        $picture = $this->picture();
        $this->assertSame(['driver:' . $this->driver->id, 'agent:' . $agent->id], self::ids($picture['approved']));
        $this->assertSame(55000, $picture['approved_fils']);
        // The 105 left the bank with the payment: 500 − 105 − the 55 still to pay.
        $this->assertSame(340.0, $picture['left']);

        $payout = LimoPayout::query()->sole();
        Livewire::test(MoneyToPay::class)->call('openCancel', $payout->id)->set('cancelReason', 'Sent to the wrong company')->call('confirmCancel')->assertHasNoErrors();

        // The trips wait again, and the yes the owner gave them still stands.
        $picture = $this->picture();
        $this->assertContains('company:companya', self::ids($picture['approved']));
        $this->assertSame([], $picture['to_pay']);
        $this->assertSame(160000, $picture['approved_fils']);
    }

    public function test_left_after_paying_does_not_rise_when_a_payment_is_saved(): void
    {
        $this->threeNames();
        $this->yes();
        app(PayListWriter::class)->typeBank($this->owner, '500');
        $this->assertSame(340.0, $this->picture()['left']);

        // An hour later the accountant sends Company A its 105 from the bank.
        Carbon::setTestNow(Carbon::parse('2026-12-19 13:00:00'));
        $this->pay('company:companya');

        $picture = $this->picture();
        $this->assertSame(500.0, $picture['bank']['amount'] ?? null);
        $this->assertSame(105.0, $picture['bank']['paid_since'] ?? null);
        $this->assertSame(395.0, $picture['bank']['now'] ?? null);
        $this->assertSame(340.0, $picture['left']);

        Livewire::test(MoneyPayList::class)
            ->assertSee('Less: paid since it was typed')
            ->assertSee('105.00 BD')
            ->assertSee('Payments, bills and petty cash written down after 12:00 today.')
            ->assertSee('340.00 BD')
            ->assertDontSee('445.00 BD');

        // Typed again, the bank is read fresh: nothing comes off twice.
        Carbon::setTestNow(Carbon::parse('2026-12-19 14:00:00'));
        app(PayListWriter::class)->typeBank($this->owner, '395');
        $picture = $this->picture();
        $this->assertSame(0.0, $picture['bank']['paid_since'] ?? null);
        $this->assertSame(340.0, $picture['left']);
        Livewire::test(MoneyPayList::class)->assertDontSee('Less: paid since it was typed');
    }

    public function test_only_money_that_left_the_bank_since_the_typing_is_taken_off(): void
    {
        $agent = $this->threeNames();
        $this->yes();
        // Written down before the bank was read: already in its figure.
        $before = \App\Models\ExpensePayment::query()->create(['name' => 'Office rent', 'period' => '2026-12', 'amount' => 70, 'paid_on' => '2026-12-19']);
        $before->forceFill(['created_at' => '2026-12-19 09:00:00'])->saveQuietly();

        Carbon::setTestNow(Carbon::parse('2026-12-19 12:00:00'));
        app(PayListWriter::class)->typeBank($this->owner, '1000');
        $since = static fn (): float => (float) (app(PayList::class)->picture()['bank']['paid_since'] ?? -1.0);
        $this->assertSame(0.0, $since());

        Carbon::setTestNow(Carbon::parse('2026-12-19 13:00:00'));

        // A driver paid on Money to pay writes a payment and a driver payment: the same 50, once.
        $this->pay('driver:' . $this->driver->id);
        $this->assertSame(1, LimoDriverPayment::query()->count());
        $this->assertSame(50.0, $since());

        // The person who brought a job, paid on Money to pay: the trip is stamped by that payment, counted once.
        $this->pay('agent:' . $agent->id);
        $this->assertSame(55.0, $since());

        // Cash does not come out of the bank.
        LimoDriverPayment::query()->create(['driver_id' => $this->driver->id, 'amount' => 11, 'paid_on' => '2026-12-19', 'method' => 'cash', 'recorded_by_user_id' => $this->owner->id]);
        $this->assertSame(55.0, $since());

        // A transfer written on the older Driver payments page does.
        LimoDriverPayment::query()->create(['driver_id' => $this->driver->id, 'amount' => 12, 'paid_on' => '2026-12-19', 'method' => 'transfer', 'recorded_by_user_id' => $this->owner->id]);
        $this->assertSame(67.0, $since());

        // Commission marked paid on the older Commissions page keeps no "how": it is taken off.
        $second = LimoAgent::query()->create(['name' => 'Agent Two']);
        $this->trip('2026-12-18 09:00:00', ['agent_id' => $second->id, 'agent_commission' => 8]);
        Livewire::test(Commissions::class)->call('markPaid', $second->id);
        $this->assertNotNull(LimoLeg::query()->where('agent_id', $second->id)->sole()->agent_paid_at);
        $this->assertSame(75.0, $since());

        // A monthly bill marked paid today, and money put into the petty cash box.
        \App\Models\ExpensePayment::query()->create(['name' => 'Electricity', 'period' => '2026-12', 'amount' => 30, 'paid_on' => '2026-12-19']);
        \Modules\Limousine\Models\LimoPettyTopup::query()->create(['date' => '2026-12-19', 'amount' => 10]);
        $this->assertSame(115.0, $since());

        // Written down now for a payment made yesterday: the bank's own figure had it.
        \App\Models\ExpensePayment::query()->create(['name' => 'Water', 'period' => '2026-11', 'amount' => 99, 'paid_on' => '2026-12-18']);
        $this->assertSame(115.0, $since());

        // A cancelled payment is back in the bank.
        $payout = LimoPayout::query()->where('payee_kind', LimoPayout::PAYEE_DRIVER)->sole();
        Livewire::test(MoneyToPay::class)->call('openCancel', $payout->id)->set('cancelReason', 'Sent twice')->call('confirmCancel')->assertHasNoErrors();
        $this->assertSame(65.0, $since());
    }

    // ── Wait until a day ────────────────────────────────────────────────────

    public function test_wait_until_a_day_holds_one_name_back_with_a_reason(): void
    {
        $agent = $this->threeNames();

        $page = Livewire::test(MoneyPayList::class)
            ->call('openWait', 'company:companya')
            ->assertSee('This name is not paid until that day.')
            // No day, no reason: nothing is kept, and both are asked for at once.
            ->call('saveWait')
            ->assertHasErrors(['waitUntil', 'waitReason'])
            ->assertSee('Choose the day to wait until.')
            ->assertSee('Say why this name waits.')
            ->set('waitUntil', '2026-12-24')
            ->assertSee('That is Thursday 24 December.')
            ->call('saveWait')
            ->assertHasErrors(['waitReason'])
            ->set('waitReason', 'Their bill is not agreed yet')
            ->call('saveWait')
            ->assertHasNoErrors()
            ->assertSee('Company A waits until Thu 24 Dec.')
            ->assertSee('Waiting until a day')
            ->assertSee('Until Thu 24 Dec')
            ->assertSee('asked by Owner One')
            ->assertSee('Their bill is not agreed yet')
            // The yes is now for the two names left.
            ->assertSee('Yes, pay all 2')
            ->assertSee('55.00 BD');

        $wait = LimoPayWait::query()->sole();
        $this->assertSame('companya', $wait->company_key);
        $this->assertSame('Company A', $wait->payee_name);
        $this->assertSame('2026-12-24', $wait->until->toDateString());
        $this->assertSame(105.0, $wait->amount);
        $this->assertSame($this->owner->id, $wait->held_by_user_id);

        $picture = $this->picture();
        $this->assertSame(['company:companya'], self::ids($picture['held']));
        $this->assertSame(['driver:' . $this->driver->id, 'agent:' . $agent->id], self::ids($picture['to_pay']));
        $this->assertSame(55000, $picture['to_pay_fils']);

        // The yes does not reach the name that waits.
        $page->call('sayYes')->assertHasNoErrors();
        $this->assertSame(2, LimoPayApproval::query()->sole()->names);
        $this->assertSame(['company:companya'], self::ids($this->picture()['held']));

        // On its day the name is back on the list by itself.
        Carbon::setTestNow(Carbon::parse('2026-12-24 08:00:00'));
        $picture = $this->picture();
        $this->assertSame([], $picture['held']);
        $this->assertSame(['company:companya'], self::ids($picture['to_pay']));
    }

    public function test_the_day_to_wait_until_must_be_a_real_day_ahead_and_not_too_far(): void
    {
        $this->threeNames();
        $writer = app(PayListWriter::class);

        foreach (['', 'tomorrow', '2026-02-31', '2026-12-19', '2026-12-01', '2027-06-01'] as $until) {
            try {
                $writer->wait($this->owner, 'company', 'companya', $until, 'Reason');
                $this->fail('Kept a wait until "' . $until . '".');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('waitUntil', $e->errors());
            }
        }

        // A name nobody owes anything cannot be asked to wait.
        try {
            $writer->wait($this->owner, 'company', 'nobody', '2026-12-24', 'Reason');
            $this->fail('Kept a wait for a name that is not waiting.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('waitUntil', $e->errors());
        }

        $this->assertSame(0, LimoPayWait::query()->count());

        // Ninety days ahead is the furthest.
        $writer->wait($this->owner, 'company', 'companya', '2027-03-19', 'Reason');
        $this->assertSame(1, LimoPayWait::query()->count());
    }

    public function test_a_name_asked_to_wait_cannot_be_paid_until_its_day_or_until_the_owner_ends_the_wait(): void
    {
        $this->threeNames();
        $writer = app(PayListWriter::class);
        $wait = $writer->wait($this->owner, 'company', 'companya', '2026-12-24', 'Their bill is not agreed yet');

        // Money to pay says so and offers no Pay for it.
        Livewire::test(MoneyToPay::class)
            ->assertSee('The owner asked to wait until Thu 24 Dec')
            ->assertDontSeeHtml('data-pay="company:companya"')
            ->assertSeeHtml('data-pay="driver:' . $this->driver->id . '"');

        // The Pay page says why, and saving is refused for the accountant and the owner alike.
        $this->actingAs($this->accountant);
        $token = (string) $this->post('/app/limousine/money_to_pay/proof', ['file' => UploadedFile::fake()->image('transfer.jpg')])->assertOk()->json('token');
        Livewire::withQueryParams(['who' => 'company:companya'])->test(MoneyPay::class)
            ->assertSee('The owner asked to wait with this name until Thu 24 Dec.')
            ->assertSee('Reason: Their bill is not agreed yet')
            ->call('attachProof', $token)
            ->call('save')
            ->assertHasErrors(['ticked'])
            ->assertNoRedirect();
        $this->assertSame(0, LimoPayout::query()->count());

        // The owner ends the wait: the name is back on the list and can be paid.
        $this->actingAs($this->owner);
        Livewire::test(MoneyPayList::class)
            ->call('stopWaiting', $wait->id)
            ->assertSee('Company A is back on the list, waiting for your yes.')
            ->assertDontSee('Waiting until a day');

        $wait->refresh();
        $this->assertNotNull($wait->ended_at);
        $this->assertSame($this->owner->id, $wait->ended_by_user_id);
        $this->assertContains('company:companya', self::ids($this->picture()['to_pay']));

        $this->pay('company:companya');
        $this->assertSame(105.0, LimoPayout::query()->sole()->amount);
    }

    public function test_the_two_older_pages_refuse_a_name_asked_to_wait_as_well(): void
    {
        $agent = $this->threeNames();
        $asker = User::factory()->create(['name' => 'Asker One', 'can_request_driver_payments' => true]);
        $writer = app(PayListWriter::class);
        $writer->wait($this->owner, 'driver', (string) $this->driver->id, '2026-12-24', 'A fine is not settled yet');
        $writer->wait($this->owner, 'agent', (string) $agent->id, '2026-12-24', 'The job is disputed');

        // Driver payments, "Record payment".
        Livewire::test(DriverPayments::class)
            ->call('openPay', $this->driver->id)
            ->set('amount', '50')
            ->set('requestedBy', (string) $asker->id)
            ->set('paidOn', '2026-12-19')
            ->set('method', 'cash')
            ->call('savePay')
            ->assertHasErrors(['amount'])
            ->assertSee('The owner asked to wait with this name until Thu 24 Dec. Reason: A fine is not settled yet');
        $this->assertSame(0, LimoDriverPayment::query()->count());

        // Commissions, "Mark paid".
        Livewire::test(Commissions::class)
            ->call('markPaid', $agent->id)
            ->assertSee('The owner asked to wait with this name until Thu 24 Dec. Reason: The job is disputed');
        $this->assertNull(LimoLeg::query()->whereNotNull('agent_id')->sole()->agent_paid_at);

        // Once the owner ends the wait, both pages pay as before.
        foreach (LimoPayWait::query()->get() as $wait) {
            $writer->stopWaiting($this->owner, $wait->id);
        }
        Livewire::test(Commissions::class)->call('markPaid', $agent->id)->assertSee('recorded as paid to Agent One');
        $this->assertNotNull(LimoLeg::query()->whereNotNull('agent_id')->sole()->agent_paid_at);
    }

    public function test_asking_a_name_that_has_a_yes_to_wait_takes_that_yes_back(): void
    {
        $this->threeNames();
        $this->yes();
        $who = 'driver:' . $this->driver->id;
        $this->assertContains($who, self::ids($this->picture()['approved']));

        $writer = app(PayListWriter::class);
        $first = $writer->wait($this->owner, 'driver', (string) $this->driver->id, '2026-12-24', 'A fine is not settled yet');

        $name = LimoPayApprovalName::query()->where('driver_id', $this->driver->id)->sole();
        $this->assertNotNull($name->withdrawn_at);
        $this->assertSame($this->owner->id, $name->withdrawn_by_user_id);
        // The other names keep their yes.
        $this->assertSame(2, LimoPayApprovalName::query()->whereNull('withdrawn_at')->count());

        $picture = $this->picture();
        $this->assertSame([$who], self::ids($picture['held']));
        $this->assertNotContains($who, self::ids($picture['approved']));

        // A new day for the same name replaces the wait; the old one is kept, ended.
        $second = $writer->wait($this->owner, 'driver', (string) $this->driver->id, '2026-12-28', 'Still not settled');
        $this->assertNotNull($first->refresh()->ended_at);
        $this->assertSame('2026-12-28', $this->picture()['held'][0]['wait']['until']->toDateString());

        // When the wait ends, the name needs a new yes: the old one does not come back.
        $writer->stopWaiting($this->owner, $second->id);
        $picture = $this->picture();
        $this->assertSame([$who], self::ids($picture['to_pay']));
        $this->assertNotContains($who, self::ids($picture['approved']));
    }

    // ── Start clean first ───────────────────────────────────────────────────

    public function test_a_name_start_clean_has_not_settled_is_kept_out_of_the_yes(): void
    {
        // Nobody answered Start clean: every amount may be paid already.
        $this->companyTrip('2026-12-05 09:00:00', 'Company A', 65);
        $this->driverTrip('2026-12-10 09:00:00', 20);

        $picture = $this->picture();
        $this->assertSame([], $picture['to_pay']);
        $this->assertSame(['company:companya', 'driver:' . $this->driver->id], self::ids($picture['unanswered']));
        $this->assertSame(85000, $picture['unanswered_fils']);

        Livewire::test(MoneyPayList::class)
            ->assertSee('2 names are not on this list yet')
            ->assertSee('They show 85.00 BD')
            ->assertSee('Nobody is waiting for a yes right now.')
            ->assertDontSee('Yes, pay all')
            ->call('sayYes')
            ->assertHasErrors(['yes']);
        $this->assertSame(0, LimoPayApproval::query()->count());

        // The list starts between the two trips: the later one was recorded
        // properly and can be said yes to; the older one still needs its answer.
        $this->listStartedOn('2026-12-08 08:00:00');
        $picture = $this->picture();
        $this->assertSame(['driver:' . $this->driver->id], self::ids($picture['to_pay']));
        $this->assertSame(['company:companya'], self::ids($picture['unanswered']));

        Livewire::test(MoneyPayList::class)
            ->assertSee('1 name is not on this list yet')
            ->assertSee('Yes, pay this 1 name');
    }

    // ── What the other two pages show ───────────────────────────────────────

    public function test_money_to_pay_links_to_the_list_and_shows_the_owners_yes_on_each_name(): void
    {
        $this->threeNames();

        Livewire::test(MoneyToPay::class)
            ->assertSee("Monday's pay list")
            ->assertSeeHtml('data-open-pay-list')
            ->assertDontSee('The owner said yes');

        $this->yes();

        Livewire::test(MoneyToPay::class)->assertSee('The owner said yes on Sat 19 Dec');

        // A trip after the yes: the mark says how much the yes was for.
        Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00'));
        $this->driverTrip('2026-12-20 09:00:00', 25);
        Livewire::test(MoneyToPay::class)->assertSee('The owner said yes to 50.00 BD on Sat 19 Dec');
    }

    public function test_the_pay_page_ticks_what_the_yes_covers_and_leaves_later_trips_for_the_next_list(): void
    {
        $this->listStartedOn('2026-12-01 08:00:00');
        $who = 'driver:' . $this->driver->id;
        $first = $this->driverTrip('2026-12-10 09:00:00', 20);
        $second = $this->driverTrip('2026-12-12 09:00:00', 30);
        $this->companyTrip('2026-12-05 09:00:00', 'Company A', 65);

        // Before any yes was ever given: everything ticked, and no word about a yes.
        Livewire::withQueryParams(['who' => $who])->test(MoneyPay::class)
            ->assertSet('ticked', ['t' . $first->id => true, 't' . $second->id => true])
            ->assertDontSee('has not said yes')
            ->assertDontSee('The owner said yes');

        $this->yes();
        Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00'));
        $late = $this->driverTrip('2026-12-20 09:00:00', 25);
        $this->companyTrip('2026-12-20 09:30:00', 'Company B', 40);

        $this->actingAs($this->accountant);
        Livewire::withQueryParams(['who' => $who])->test(MoneyPay::class)
            ->assertSet('ticked', ['t' . $first->id => true, 't' . $second->id => true, 't' . $late->id => false])
            ->assertSee('The owner said yes to 50.00 BD on Sat 19 Dec.')
            ->assertSee("Came after the owner's yes. It waits for the next list.")
            ->assertSee('50.00 BD');

        // A name the yes never reached: said plainly, and still payable.
        Livewire::withQueryParams(['who' => 'company:companyb'])->test(MoneyPay::class)
            ->assertSee('The owner has not said yes to this name yet.')
            ->assertDontSee('The owner said yes to');

        // Paying what was ticked leaves the later trip waiting for the next yes.
        $this->pay($who);
        $this->assertSame(50.0, LimoPayout::query()->sole()->amount);
        $picture = $this->picture();
        $this->assertNotContains($who, self::ids($picture['approved']));
        $this->assertSame(25.0, collect($picture['to_pay'])->firstWhere('id', $who)['amount'] ?? null);
    }

    public function test_the_trips_of_a_name_open_from_the_list(): void
    {
        $this->threeNames();

        Livewire::test(MoneyPayList::class)
            ->call('showTrips', 'company:companya', PayList::TO_PAY)
            ->assertSeeHtml('data-trips-panel')
            ->assertSee('5-Dec-2026')
            ->assertSee('15-Dec-2026')
            ->assertSee('Hotel One → Airport')
            ->call('closeTrips')
            ->assertDontSeeHtml('data-trips-panel')
            // A made-up name or group opens nothing.
            ->call('showTrips', 'company:companya', 'everything')
            ->assertDontSeeHtml('data-trips-panel')
            ->call('showTrips', 'nonsense', PayList::TO_PAY)
            ->assertDontSeeHtml('data-trips-panel');
    }

    public function test_the_list_reads_in_arabic(): void
    {
        $this->threeNames();
        app(PayListWriter::class)->typeBank($this->owner, '500');
        app()->setLocale('ar');

        Livewire::test(MoneyPayList::class)
            ->assertOk()
            ->assertSee(__("Monday's pay list"))
            ->assertSee(__('In the bank today'))
            ->assertSee(__('Left after paying'))
            ->assertDontSee('Left after paying')
            ->assertDontSee('In the bank today');
    }

    // ── A deploy copies the code before it adds the tables ──────────────────

    public function test_the_money_pages_keep_working_before_the_lists_tables_exist(): void
    {
        $this->threeNames();
        foreach (['limo_pay_waits', 'limo_pay_approval_names', 'limo_pay_approvals', 'limo_bank_amounts'] as $table) {
            Schema::drop($table);
        }
        $this->assertFalse(PayList::tablesReady());

        Livewire::test(MoneyToPay::class)->assertOk()->assertSee('Company A')->assertDontSeeHtml('data-open-pay-list');
        Livewire::test(MoneyPayList::class)->assertNotFound();

        $this->pay('company:companya');
        $this->assertSame(105.0, LimoPayout::query()->sole()->amount);
    }
}
