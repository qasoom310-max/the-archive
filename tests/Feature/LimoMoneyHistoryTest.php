<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Erp\Settings\SettingManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Commissions;
use Modules\Limousine\Livewire\MoneyHistory;
use Modules\Limousine\Livewire\MoneyPay;
use Modules\Limousine\Livewire\MoneyToPay;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoDriverPayment;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPayWait;
use Modules\Limousine\Support\MoneyOwed;
use Modules\Limousine\Support\PayeeHistory;
use Tests\TestCase;

/**
 * Money to pay: the "All names" tab and the history of one name (what its
 * trips came to, what was paid, what is owed, its trips day by day and every
 * payment made to it, whichever page recorded the payment).
 */
final class LimoMoneyHistoryTest extends TestCase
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
        // The amounts read as the desk reads them: in BD.
        Setting::set('currency.default', 'BHD');
        app(ModuleManager::class)->install('limousine');
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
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
     * @param  array<string, mixed>  $with
     */
    private function trip(string $when, array $with = [], string $status = LimoLeg::STATUS_COMPLETED): LimoLeg
    {
        $customer = LimoCustomer::query()->firstOrCreate(['name' => 'Customer One']);
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'status' => LimoBooking::STATUS_CONFIRMED]);
        $leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $booking->id, 'sequence' => 0,
            'status' => $status, 'start_at' => $when, 'service_type' => LimoLeg::TYPE_TRANSFER,
            'from_location' => 'Hotel One', 'to_location' => 'Airport',
            'rate' => 50, 'net_amount' => 50,
        ]);
        $leg->forceFill($with)->saveQuietly();

        return $leg->refresh();
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function driverTrip(string $when, ?float $pay, ?LimoDriver $driver = null, string $status = LimoLeg::STATUS_COMPLETED, array $with = []): LimoLeg
    {
        $driver ??= $this->driver;

        return $this->trip($when, ['driver_id' => $driver->id, 'driver' => $driver->name, 'driver_payment' => $pay] + $with, $status);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function companyTrip(string $when, string $company, ?float $cost, string $status = LimoLeg::STATUS_COMPLETED, array $with = []): LimoLeg
    {
        return $this->trip($when, ['car_id' => null, 'vehicle' => 'GMC, black', 'outside_company' => $company, 'outside_cost' => $cost] + $with, $status);
    }

    private function agentTrip(string $when, LimoAgent $agent, ?float $commission, string $status = LimoLeg::STATUS_COMPLETED): LimoLeg
    {
        return $this->trip($when, ['agent_id' => $agent->id, 'agent_commission' => $commission], $status);
    }

    /** Upload a proof the way the pay page does, and return its token. */
    private function proof(string $name = 'transfer.jpg'): string
    {
        return (string) $this->post('/app/limousine/money_to_pay/proof', ['file' => UploadedFile::fake()->image($name)])
            ->assertOk()
            ->json('token');
    }

    private function payPage(string $who): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::withQueryParams(['who' => $who])->test(MoneyPay::class);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function historyPage(string $who, array $query = []): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::withQueryParams(['who' => $who] + $query)->test(MoneyHistory::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function history(string $who, ?string $from = null, ?string $to = null): array
    {
        [$kind, $key] = MoneyOwed::parseId($who) ?? ['', ''];
        $history = app(PayeeHistory::class)->of(
            $kind,
            $key,
            $from !== null ? Carbon::parse($from)->startOfDay() : null,
            $to !== null ? Carbon::parse($to)->endOfDay() : null,
        );
        $this->assertNotNull($history);

        return $history;
    }

    /** A date as the page writes it inside a sentence: kept whole, so Arabic does not read it back to front. */
    private function day(string $date): string
    {
        return "\u{2066}" . $date . "\u{2069}";
    }

    /** A name as the page writes it inside a sentence: kept whole, whichever way it reads. */
    private function whole(string $name): string
    {
        return "\u{2068}" . $name . "\u{2069}";
    }

    /**
     * @param  array<string, mixed>  $history
     * @return array<int, string> trip id => state
     */
    private function states(array $history): array
    {
        return array_column($history['trips'], 'state', 'id');
    }

    // ── The "All names" tab ─────────────────────────────────────────────────

    public function test_all_names_lists_everyone_with_trips_or_payments_owed_something_or_not(): void
    {
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);
        $ahead = LimoDriver::query()->create(['name' => 'Driver Ahead', 'pay_type' => LimoDriver::PAY_TYPE_COMMISSION]);
        // A driver with no trip and no payment has no story yet.
        LimoDriver::query()->create(['name' => 'Driver Idle', 'pay_type' => LimoDriver::PAY_TYPE_COMMISSION]);

        // Owed 30 of 50.
        $this->driverTrip('2026-12-10 09:00:00', 20);
        $this->driverTrip('2026-12-12 09:00:00', 30);
        LimoDriverPayment::query()->create(['driver_id' => $this->driver->id, 'amount' => 20, 'paid_on' => '2026-12-13', 'method' => 'cash']);

        // Paid more than his trip came to.
        $this->driverTrip('2026-12-11 09:00:00', 10, $ahead);
        LimoDriverPayment::query()->create(['driver_id' => $ahead->id, 'amount' => 25, 'paid_on' => '2026-12-13', 'method' => 'cash']);

        // Paid in full: off the waiting list, still a name.
        $this->companyTrip('2026-12-05 09:00:00', 'Company A', 65);
        $this->payPage('company:companya')->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();

        $this->agentTrip('2026-12-17 09:00:00', $agent, 5);

        $names = app(MoneyOwed::class)->names();

        // The most owed first, then by name.
        $this->assertSame(
            ['driver:' . $this->driver->id, 'agent:' . $agent->id, 'company:companya', 'driver:' . $ahead->id],
            array_column($names, 'id'),
        );
        $this->assertSame([30.0, 5.0, 0.0, 0.0], array_column($names, 'owed'));
        $this->assertSame([50.0, 5.0, 65.0, 10.0], array_column($names, 'earned'));
        $this->assertSame([20.0, 0.0, 65.0, 25.0], array_column($names, 'paid'));
        $this->assertSame([0.0, 0.0, 0.0, 15.0], array_column($names, 'ahead'));
        $this->assertSame([2, 1, 1, 1], array_column($names, 'trips'));

        // What is owed here is what the waiting list shows for the name.
        $waiting = array_column(app(MoneyOwed::class)->waiting(), 'amount', 'id');
        foreach ($names as $row) {
            $this->assertSame($waiting[$row['id']] ?? 0.0, $row['owed'], $row['id']);
        }

        $page = Livewire::test(MoneyToPay::class)
            ->call('setTab', 'names')
            ->assertOk()
            ->assertSet('tab', 'names')
            ->assertSeeInOrder(['Driver One', 'Agent One', 'Company A', 'Driver Ahead'])
            ->assertDontSee('Driver Idle')
            ->assertSee('30.00 BD owed')
            ->assertSee('Trips came to 50.00 BD · Paid 20.00 BD')
            ->assertSee('Nothing owed')
            ->assertSee('Paid ahead 15.00 BD')
            // On this tab the figure on each section is how many names it holds.
            ->assertViewHas('counts', static fn (array $counts): bool => $counts == ['all' => 4, 'driver' => 2, 'company' => 1, 'agent' => 1])
            // The way into each name's history.
            ->assertSeeHtml('money_to_pay/history?who=company%3Acompanya')
            ->assertSeeHtml('money_to_pay/history?who=driver%3A' . $this->driver->id)
            ->assertSeeHtml('money_to_pay/history?who=agent%3A' . $agent->id);

        // Narrowed to one section, like the other two tabs.
        $page->call('setShow', 'company')
            ->assertSee('Company A')
            ->assertDontSee('Driver One')
            ->assertDontSee('Agent One')
            ->assertViewHas('everyone', static fn (?array $rows): bool => $rows !== null && array_column($rows, 'id') === ['company:companya']);

        // The tab is kept in the address, so Back and a refresh return to it.
        Livewire::withQueryParams(['tab' => 'names', 'show' => 'agent'])->test(MoneyToPay::class)
            ->assertSee('Agent One')
            ->assertDontSee('Company A');

        // A tab or a section nobody offers, typed in the address, falls back to the whole waiting list.
        Livewire::withQueryParams(['tab' => 'nonsense', 'show' => 'nonsense'])->test(MoneyToPay::class)
            ->assertOk()
            ->assertSet('tab', 'waiting')
            ->assertSet('show', 'all')
            ->assertSeeHtml('data-waiting-list')
            ->assertSee('Driver One')
            ->assertSee('Agent One');
    }

    public function test_an_empty_all_names_tab_says_so(): void
    {
        Livewire::test(MoneyToPay::class)
            ->call('setTab', 'names')
            ->assertSee('No names yet.');

        $this->driverTrip('2026-12-10 09:00:00', 20);

        Livewire::test(MoneyToPay::class)
            ->call('setTab', 'names')
            ->call('setShow', 'company')
            ->assertSee('No names in this section yet.')
            ->assertDontSee('No names yet.');
    }

    public function test_the_waiting_list_and_the_payments_list_lead_to_the_history(): void
    {
        $this->driverTrip('2026-12-10 09:00:00', 20);
        $this->companyTrip('2026-12-05 09:00:00', 'Company A', 65);
        $this->payPage('company:companya')->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();

        Livewire::test(MoneyToPay::class)
            ->assertSeeHtml('data-history')
            ->assertSeeHtml('money_to_pay/history?who=driver%3A' . $this->driver->id)
            ->call('setTab', 'paid')
            ->assertSeeHtml('data-payment-history')
            ->assertSeeHtml('money_to_pay/history?who=company%3Acompanya');
    }

    // ── A driver ────────────────────────────────────────────────────────────

    public function test_a_drivers_history_shows_his_trips_day_by_day_and_every_payment(): void
    {
        $who = 'driver:' . $this->driver->id;

        $first = $this->driverTrip('2026-12-01 09:00:00', 20);
        $second = $this->driverTrip('2026-12-01 15:00:00', 30);
        $third = $this->driverTrip('2026-12-03 09:00:00', 40);
        $noAmount = $this->driverTrip('2026-12-05 09:00:00', null);
        $nothing = $this->driverTrip('2026-12-06 09:00:00', null, null, LimoLeg::STATUS_COMPLETED, ['driver_pay_answer' => LimoLeg::PAY_NOTHING]);
        $ahead = $this->driverTrip('2026-12-25 09:00:00', 15, null, LimoLeg::STATUS_CONFIRMED);
        // Neither of these is his to be paid for: cancelled, and before the list started.
        $cancelled = $this->driverTrip('2026-12-07 09:00:00', 99, null, LimoLeg::STATUS_CANCELLED);
        $old = $this->driverTrip('2026-10-20 09:00:00', 50);

        // The first trip paid on Money to pay, with its proof.
        $this->payPage($who)
            ->set('ticked.t' . $second->id, false)
            ->set('ticked.t' . $third->id, false)
            ->call('attachProof', $this->proof())
            ->call('save')
            ->assertHasNoErrors();
        $payout = LimoPayout::query()->sole();

        // Ten more handed over on the older Driver payments page, naming no trip.
        LimoDriverPayment::query()->create([
            'driver_id' => $this->driver->id, 'amount' => 10, 'paid_on' => '2026-12-10', 'method' => 'cash',
            'requested_by_user_id' => $this->staff->id, 'recorded_by_user_id' => $this->accountant->id, 'note' => 'Fuel money',
        ]);

        $history = $this->history($who);

        // The three figures, and they are the list's own.
        $this->assertSame(90.0, $history['earned']);
        $this->assertSame(30.0, $history['paid']);
        $this->assertSame(60.0, $history['owed']);
        $this->assertSame(0.0, $history['ahead']);
        $this->assertSame(3, $history['earned_trips']);
        $this->assertSame(2, $history['waiting_trips']);
        $this->assertSame('2026-12-01 15:00', $history['oldest_waiting']?->format('Y-m-d H:i'));
        $this->assertSame(app(MoneyOwed::class)->find('driver', (string) $this->driver->id)['amount'] ?? null, $history['owed']);
        $this->assertSame('2026-11-01', $history['counted_from']?->toDateString());

        // With no period asked for, every trip still waiting is in sight.
        $this->assertSame('2026-12-01 00:00', $history['from']->format('Y-m-d H:i'));
        $this->assertSame('2026-12-31 23:59', $history['to']->format('Y-m-d H:i'));

        // His trips, the oldest first; the cancelled one and the one before the list started are not his to be paid for.
        $this->assertSame([$first->id, $second->id, $third->id, $noAmount->id, $nothing->id, $ahead->id], array_column($history['trips'], 'id'));
        $this->assertSame([
            $first->id => PayeeHistory::PAID,
            // The ten that named no trip came off the oldest trip still open.
            $second->id => PayeeHistory::PART,
            $third->id => PayeeHistory::WAITING,
            $noAmount->id => PayeeHistory::NO_AMOUNT,
            $nothing->id => PayeeHistory::NOTHING,
            $ahead->id => PayeeHistory::AHEAD,
        ], $this->states($history));
        $trips = array_column($history['trips'], null, 'id');
        $this->assertSame('PAY/00001', $trips[$first->id]['paid_by']);
        $this->assertSame(20.0, $trips[$second->id]['left']);
        $this->assertNull($trips[$noAmount->id]['amount']);
        // A trip not driven yet, or with no amount, is not in the period's amount.
        $this->assertSame(90.0, $history['period_total']);

        // Every payment once, the newest first, whichever page recorded it.
        $this->assertCount(2, $history['payments']);
        [$here, $there] = $history['payments'];
        $this->assertSame([PayeeHistory::SOURCE_HERE, 'PAY/00001', 20.0, true, 1, 'Owner One'], [$here['source'], $here['reference'], $here['amount'], $here['proof'], $here['trips'], $here['by']]);
        $this->assertSame($payout->id, $here['payout_id']);
        $this->assertSame([PayeeHistory::SOURCE_DRIVER_PAGE, 10.0, false, 'Accountant One', 'Staff One', 'Fuel money'], [$there['source'], $there['amount'], $there['proof'], $there['by'], $there['asked_by'], $there['note']]);
        $this->assertNull($there['payout_id']);
        // The payments not cancelled add up to the Paid figure.
        $this->assertSame($history['paid'], round((float) array_sum(array_column(array_filter($history['payments'], static fn (array $p): bool => ! $p['cancelled']), 'amount')), 3));

        $this->historyPage($who)
            ->assertOk()
            ->assertSee('History of ' . $this->whole('Driver One'))
            ->assertSeeInOrder(['Trips came to', '90.00 BD', 'Paid', '30.00 BD', 'Owed now', '60.00 BD'])
            ->assertSee('3 trips driven since ' . $this->day('1-Nov-2026'))
            ->assertSee('2 trips waiting, the oldest from ' . $this->day('1-Dec-2026'))
            ->assertSee('Trips before ' . $this->day('1-Nov-2026') . ' were paid outside the system, so they are not counted.')
            ->assertSee('Every trip still waiting is in this period.')
            // Day by day, each day with its own total.
            ->assertSeeHtml('data-day="2026-12-01"')
            ->assertSeeHtml('data-day="2026-12-03"')
            ->assertDontSeeHtml('data-day="2026-12-07"')
            ->assertDontSeeHtml('data-day="2026-10-20"')
            ->assertSee('50.00 BD')
            ->assertSee('Part paid, 20.00 BD left')
            ->assertSee('Not paid yet')
            ->assertSee('No amount yet')
            ->assertSee('Nothing to pay')
            ->assertSee('Not driven yet')
            ->assertSee('In this period: 6 trips, 90.00 BD.')
            // The payments.
            ->assertSee('Paid on Money to pay')
            ->assertSee('Recorded on Driver payments')
            ->assertSee('by ' . $this->whole('Accountant One'))
            ->assertSee('asked for by ' . $this->whole('Staff One'))
            ->assertSee('Fuel money')
            ->assertSeeHtml('/app/limousine/money_to_pay/payment/' . $payout->id . '/proof')
            // Pay is one press away while something is owed.
            ->assertSeeHtml('data-pay-now')
            ->assertSeeHtml('money_to_pay/pay?who=driver%3A' . $this->driver->id);

        $this->assertNotNull($cancelled->id);
        $this->assertNotNull($old->id);
    }

    public function test_a_trip_with_no_amount_reads_no_amount_only_where_the_list_keeps_it_as_cannot_be_paid(): void
    {
        // A driver on a salary is owed nothing per trip…
        $salaried = LimoDriver::query()->create(['name' => 'Driver Salary', 'pay_type' => LimoDriver::PAY_TYPE_COMPANY]);
        $plain = $this->driverTrip('2026-12-02 09:00:00', null, $salaried);
        // …unless the trip was answered "not agreed yet".
        $notAgreed = $this->driverTrip('2026-12-03 09:00:00', null, $salaried, LimoLeg::STATUS_COMPLETED, ['driver_pay_answer' => LimoLeg::PAY_NOT_AGREED]);

        $states = $this->states($this->history('driver:' . $salaried->id, '2026-12-01', '2026-12-31'));
        $this->assertSame([$plain->id => PayeeHistory::NOTHING, $notAgreed->id => PayeeHistory::NO_AMOUNT], $states);

        // Another company's trip never asked about, whose cost was typed for its driver, is that driver's.
        $viaDriver = $this->companyTrip('2026-12-04 09:00:00', 'Company A', null, LimoLeg::STATUS_COMPLETED, ['driver_id' => $this->driver->id, 'driver' => 'Driver One', 'driver_payment' => 30]);
        $missing = $this->companyTrip('2026-12-05 09:00:00', 'Company A', null);
        $answered = $this->companyTrip('2026-12-06 09:00:00', 'Company A', null, LimoLeg::STATUS_COMPLETED, ['outside_cost_answer' => LimoLeg::PAY_NOTHING]);
        $priced = $this->companyTrip('2026-12-07 09:00:00', 'Company A', 65);

        $states = $this->states($this->history('company:companya', '2026-12-01', '2026-12-31'));
        $this->assertSame([
            $viaDriver->id => PayeeHistory::NOTHING,
            $missing->id => PayeeHistory::NO_AMOUNT,
            $answered->id => PayeeHistory::NOTHING,
            $priced->id => PayeeHistory::WAITING,
        ], $states);

        // The red "no amount yet" is on exactly the trips the list keeps as "cannot be paid yet".
        $blocked = [];
        foreach (app(MoneyOwed::class)->blocked(null, true) as $row) {
            foreach ($row['lines'] as $line) {
                $blocked[] = $line['leg_id'];
            }
        }
        sort($blocked);
        $this->assertSame([$notAgreed->id, $missing->id], $blocked);
    }

    // ── Another company ─────────────────────────────────────────────────────

    public function test_a_companys_history_keeps_a_cancelled_payment_in_sight_and_counts_from_the_start_date(): void
    {
        $first = $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $second = $this->companyTrip('2026-12-02 09:00:00', 'Company A', 40);
        // The same company typed another way.
        $third = $this->companyTrip('2026-12-03 09:00:00', 'company a.', 10);
        // Before the list started, and somebody else's.
        $old = $this->companyTrip('2026-10-20 09:00:00', 'Company A', 500);
        $other = $this->companyTrip('2026-12-04 09:00:00', 'Company B', 70);

        // Everything paid by mistake, cancelled, then only the first trip paid.
        $this->payPage('company:companya')->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();
        $wrong = LimoPayout::query()->sole();
        Livewire::test(MoneyToPay::class)->call('openCancel', $wrong->id)->set('cancelReason', 'Sent to the wrong company')->call('confirmCancel')->assertHasNoErrors();

        $this->actingAs($this->accountant);
        $this->payPage('company:companya')
            ->set('ticked.t' . $second->id, false)
            ->set('ticked.t' . $third->id, false)
            ->call('attachProof', $this->proof('again.jpg'))
            ->call('save')
            ->assertHasNoErrors();
        $this->actingAs($this->owner);

        $history = $this->history('company:companya');

        $this->assertSame('Company A', $history['name']);
        $this->assertSame(115.0, $history['earned']);
        $this->assertSame(65.0, $history['paid']);
        $this->assertSame(50.0, $history['owed']);
        $this->assertSame(3, $history['earned_trips']);
        $this->assertSame([
            $first->id => PayeeHistory::PAID,
            $second->id => PayeeHistory::WAITING,
            $third->id => PayeeHistory::WAITING,
        ], $this->states($history));
        $this->assertSame('PAY/00002', array_column($history['trips'], 'paid_by', 'id')[$first->id]);

        // Both payments are listed, the cancelled one with who cancelled it and why.
        $this->assertSame(['PAY/00002', 'PAY/00001'], array_column($history['payments'], 'reference'));
        $this->assertSame([false, true], array_column($history['payments'], 'cancelled'));
        $this->assertSame('Sent to the wrong company', $history['payments'][1]['cancel_reason']);
        $this->assertSame('Owner One', $history['payments'][1]['cancelled_by']);
        $this->assertSame('Accountant One', $history['payments'][0]['by']);

        // Asking for an earlier period does not bring back a trip from before the list started.
        $wide = $this->history('company:companya', '2026-01-01', '2026-12-31');
        $this->assertSame([$first->id, $second->id, $third->id], array_column($wide['trips'], 'id'));

        $this->historyPage('company:companya')
            ->assertOk()
            ->assertSee('History of ' . $this->whole('Company A'))
            ->assertSeeInOrder(['115.00 BD', '65.00 BD', '50.00 BD'])
            ->assertSee('Cancelled by Owner One: Sent to the wrong company')
            ->assertSee('PAY/00002')
            ->assertSee('Trips before ' . $this->day('1-Nov-2026') . ' were paid outside the system, so they are not counted.')
            ->assertDontSee('500.00 BD')
            ->assertDontSee('70.00 BD');

        $this->assertNotNull($old->id);
        $this->assertNotNull($other->id);
    }

    public function test_a_company_no_trip_names_any_more_keeps_its_history_under_the_name_it_was_paid_under(): void
    {
        $leg = $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $this->payPage('company:companya')->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();

        // The trip is given to another company afterwards.
        $leg->forceFill(['outside_company' => 'Company B'])->saveQuietly();

        $history = $this->history('company:companya');
        $this->assertSame('Company A', $history['name']);
        // The paid trip stays with the name it was paid under.
        $this->assertSame([$leg->id => PayeeHistory::PAID], $this->states($history));
        $this->assertSame(65.0, $history['paid']);
        $this->assertSame(0.0, $history['owed']);
    }

    // ── A person who brought a job ──────────────────────────────────────────

    public function test_a_commission_history_shows_what_the_older_page_marked_paid_and_what_was_paid_here(): void
    {
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);
        $who = 'agent:' . $agent->id;

        $first = $this->agentTrip('2026-12-01 09:00:00', $agent, 5);
        $second = $this->agentTrip('2026-12-02 09:00:00', $agent, 7);
        $third = $this->agentTrip('2026-12-10 09:00:00', $agent, 3);
        $noAmount = $this->agentTrip('2026-12-11 09:00:00', $agent, null);
        // Brought over from the old system: nobody is asked for its amount.
        $old = $this->agentTrip('2026-09-10 09:00:00', $agent, null);

        // 5 December: "Mark paid" on the older Commissions page pays what is owed that day.
        Carbon::setTestNow(Carbon::parse('2026-12-05 10:00:00'));
        Livewire::test(Commissions::class)->call('markPaid', $agent->id);
        $this->assertNotNull($first->refresh()->agent_paid_at);
        $this->assertNotNull($second->refresh()->agent_paid_at);
        $this->assertNull($third->refresh()->agent_paid_at);
        $expense = LimoExpense::query()->sole();

        // 19 December: the third trip paid on Money to pay, with its proof.
        Carbon::setTestNow(Carbon::parse('2026-12-19 12:00:00'));
        $this->payPage($who)->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();
        $payout = LimoPayout::query()->sole();

        $history = $this->history($who);

        $this->assertSame(15.0, $history['earned']);
        $this->assertSame(15.0, $history['paid']);
        $this->assertSame(0.0, $history['owed']);
        $this->assertSame(3, $history['earned_trips']);
        // A commission has no start date.
        $this->assertNull($history['counted_from']);

        $this->assertSame([
            $first->id => PayeeHistory::PAID,
            $second->id => PayeeHistory::PAID,
            $third->id => PayeeHistory::PAID,
            $noAmount->id => PayeeHistory::NO_AMOUNT,
        ], $this->states($history));
        $paidBy = array_column($history['trips'], 'paid_by', 'id');
        $this->assertSame('PAY/00001', $paidBy[$third->id]);
        $this->assertSame('', $paidBy[$first->id]);

        // Two payments: the one made here, and the two trips marked paid together on the older page.
        $this->assertCount(2, $history['payments']);
        [$here, $mark] = $history['payments'];
        $this->assertSame([PayeeHistory::SOURCE_HERE, 'PAY/00001', 3.0, true, 1], [$here['source'], $here['reference'], $here['amount'], $here['proof'], $here['trips']]);
        $this->assertSame($payout->id, $here['payout_id']);
        $this->assertSame([PayeeHistory::SOURCE_COMMISSION_PAGE, (string) $expense->reference, 12.0, false, 2, 'Owner One'], [$mark['source'], $mark['reference'], $mark['amount'], $mark['proof'], $mark['trips'], $mark['by']]);
        $this->assertSame('2026-12-05', $mark['at']?->toDateString());
        $this->assertSame($history['paid'], round((float) array_sum(array_column($history['payments'], 'amount')), 3));

        // Further back, the old trip is listed and nobody is asked for its amount.
        $wide = $this->history($who, '2026-09-01', '2026-12-31');
        $this->assertSame(PayeeHistory::NOTHING, $this->states($wide)[$old->id]);

        $this->historyPage($who)
            ->assertOk()
            ->assertSee('History of ' . $this->whole('Agent One'))
            ->assertSee('Marked paid on Commissions')
            ->assertSee('Paid on Money to pay')
            ->assertSee('Nothing is waiting.')
            ->assertSee('No amount yet')
            ->assertDontSee('were paid outside the system')
            // Nothing owed: no Pay button.
            ->assertDontSeeHtml('data-pay-now');
    }

    // ── The period ──────────────────────────────────────────────────────────

    public function test_the_period_follows_the_month_arrows_and_the_typed_dates(): void
    {
        $who = 'driver:' . $this->driver->id;
        $november = $this->driverTrip('2026-11-10 09:00:00', 20);
        $december = $this->driverTrip('2026-12-03 09:00:00', 30);

        $ids = static fn (array $history): array => array_column($history['trips'], 'id');

        // Opened with no period: from the month of the oldest trip still waiting.
        $page = $this->historyPage($who)
            ->assertViewHas('chosen', true)
            ->assertViewHas('history', fn (array $h): bool => $ids($h) === [$november->id, $december->id] && $h['from']->format('Y-m-d') === '2026-11-01' && $h['to']->format('Y-m-d') === '2026-12-31')
            ->assertDontSeeHtml('data-show-waiting');

        // One month back from the page's own choice is last month.
        $page->call('shiftMonth', -1)
            ->assertSet('month', '2026-11')
            ->assertViewHas('chosen', false)
            ->assertViewHas('isMonth', true)
            ->assertViewHas('history', fn (array $h): bool => $ids($h) === [$november->id] && $h['to']->format('Y-m-d') === '2026-11-30')
            ->assertSee('November 2026')
            ->assertSeeHtml('data-show-waiting');

        // The arrows move one month at a time, whatever the browser sends.
        $page->call('shiftMonth', 5)
            ->assertSet('month', '2026-12')
            ->assertViewHas('history', fn (array $h): bool => $ids($h) === [$december->id]);

        // Typed dates win over the month.
        $page->set('from', '2026-11-05')->set('to', '2026-11-30')
            ->assertViewHas('isMonth', false)
            ->assertViewHas('history', fn (array $h): bool => $ids($h) === [$november->id] && $h['from']->format('Y-m-d H:i') === '2026-11-05 00:00' && $h['to']->format('Y-m-d H:i') === '2026-11-30 23:59');

        // Typed the wrong way round, they are read the right way round.
        $page->set('from', '2026-12-31')->set('to', '2026-12-01')
            ->assertViewHas('history', fn (array $h): bool => $ids($h) === [$december->id]);

        // A month arrow clears the typed dates, and steps from the month they were in.
        $page->set('from', '2026-11-05')->set('to', '2026-11-30')
            ->call('shiftMonth', 1)
            ->assertSet('from', '')
            ->assertSet('to', '')
            ->assertSet('month', '2026-12');

        // Back to everything still waiting.
        $page->call('showWaiting')
            ->assertSet('month', '')
            ->assertViewHas('chosen', true)
            ->assertViewHas('history', fn (array $h): bool => $ids($h) === [$november->id, $december->id]);

        // The period is kept in the address; nonsense there is ignored.
        $this->historyPage($who, ['month' => '2026-11'])
            ->assertViewHas('history', fn (array $h): bool => $ids($h) === [$november->id]);
        $this->historyPage($who, ['month' => 'nonsense', 'from' => 'x', 'to' => '2026-99-99'])
            ->assertOk()
            ->assertViewHas('chosen', true);

        // An empty period says so.
        $this->historyPage($who, ['month' => '2026-08'])->assertSee('No trips in this period.');
    }

    public function test_a_period_too_long_for_one_page_is_cut_and_says_so(): void
    {
        $who = 'driver:' . $this->driver->id;
        $first = $this->driverTrip('2026-12-01 09:00:00', 20);
        $second = $this->driverTrip('2026-12-02 09:00:00', 30);
        $this->driverTrip('2026-12-03 09:00:00', 40);

        $whole = app(PayeeHistory::class)->of('driver', (string) $this->driver->id);
        $this->assertNotNull($whole);
        $this->assertFalse($whole['cut']);
        $this->assertCount(3, $whole['trips']);

        // Asked for no more than two: the oldest two, and the page is told there are more.
        $cut = app(PayeeHistory::class)->of('driver', (string) $this->driver->id, null, null, null, 2);
        $this->assertNotNull($cut);
        $this->assertTrue($cut['cut']);
        $this->assertSame([$first->id, $second->id], array_column($cut['trips'], 'id'));
        // The three figures at the top are never cut: they are not read from the trips listed.
        $this->assertSame(90.0, $cut['earned']);
        $this->assertSame(90.0, $cut['owed']);
        $this->assertSame(50.0, $cut['period_total']);

        // The same cut for a company and for a commission.
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $date) {
            $this->companyTrip($date . ' 10:00:00', 'Company A', 10);
            $this->agentTrip($date . ' 11:00:00', $agent, 5);
        }
        foreach ([['company', 'companya'], ['agent', (string) $agent->id]] as [$kind, $key]) {
            $cut = app(PayeeHistory::class)->of($kind, $key, null, null, null, 2);
            $this->assertNotNull($cut);
            $this->assertTrue($cut['cut'], $kind);
            $this->assertCount(2, $cut['trips'], $kind);
        }

        // The page itself lists a normal period whole, with no warning.
        $this->historyPage($who)->assertDontSeeHtml('data-history-cut')->assertSee('In this period: 3 trips, 90.00 BD.');

        // What the page writes when a period is cut.
        $html = view('limousine::money-history', ['history' => ['cut' => true] + $cut, 'chosen' => true, 'isMonth' => false, 'refusal' => null])->render();
        $this->assertStringContainsString('data-history-cut', $html);
        $this->assertStringContainsString('This period has more than 2 trips. The first 2 are shown: choose a shorter period to see the rest.', $html);
        $this->assertStringContainsString('The trips shown: 2 trips, 10.00 BD.', $html);
    }

    // ── Who may open it ─────────────────────────────────────────────────────

    public function test_only_the_owner_and_the_accountant_open_a_history_and_every_action_checks_again(): void
    {
        $this->driverTrip('2026-12-10 09:00:00', 20);
        $who = 'driver:' . $this->driver->id;
        $url = '/app/limousine/money_to_pay/history?who=' . $who;

        // Granting the whole app does not open it, and neither does being an administrator.
        $this->grantEveryone('limousine.booking', 'limousine.driver', 'limousine.expense', LimoPayout::MODEL_KEY);
        $admin = User::factory()->create(['name' => 'Admin One', 'is_admin' => true]);

        foreach ([$this->staff, $admin] as $user) {
            $this->actingAs($user);
            $this->get($url)->assertForbidden();
            $this->historyPage($who)->assertForbidden();
        }

        foreach ([$this->owner, $this->accountant] as $user) {
            $this->actingAs($user);
            $this->get($url)->assertOk()->assertSee('History of ' . $this->whole('Driver One'));
        }

        // A page opened while allowed stops answering the moment the person is not.
        foreach ([['shiftMonth', -1], ['showWaiting'], ['$refresh']] as $call) {
            foreach ([$this->staff, $admin] as $user) {
                $this->actingAs($this->owner);
                $page = $this->historyPage($who)->assertOk();

                $this->actingAs($user);
                $page->call(...$call)->assertForbidden();
            }
        }
    }

    public function test_a_signed_out_visit_goes_to_the_sign_in_page(): void
    {
        auth()->logout();

        $this->get('/app/limousine/money_to_pay/history?who=driver:' . $this->driver->id)->assertRedirect('/login');
    }

    public function test_an_address_that_names_nobody_is_refused_or_says_so(): void
    {
        // Not a name at all.
        $this->get('/app/limousine/money_to_pay/history')->assertNotFound();
        $this->get('/app/limousine/money_to_pay/history?who=nonsense')->assertNotFound();
        $this->get('/app/limousine/money_to_pay/history?who[]=driver:1')->assertNotFound();

        // The right shape, but nobody we know.
        foreach (['driver:999999', 'agent:999999', 'company:nobodyatall'] as $who) {
            $this->historyPage($who)
                ->assertOk()
                ->assertSee('Nobody by this name is on Money to pay.')
                ->assertDontSeeHtml('data-history-figures');
        }

        // The name cannot be swapped from the browser once the page is open.
        $this->driverTrip('2026-12-10 09:00:00', 20);
        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        $this->historyPage('driver:' . $this->driver->id)->set('key', '999');
    }

    public function test_a_name_asked_to_wait_is_not_offered_pay_on_its_history(): void
    {
        $this->driverTrip('2026-12-10 09:00:00', 20);
        $who = 'driver:' . $this->driver->id;

        $this->historyPage($who)->assertSeeHtml('data-pay-now')->assertDontSeeHtml('data-history-wait');

        LimoPayWait::query()->create([
            'payee_kind' => 'driver', 'driver_id' => $this->driver->id, 'payee_name' => 'Driver One',
            'until' => '2026-12-28', 'reason' => 'Waiting for his invoice', 'amount' => 20, 'held_by_user_id' => $this->owner->id,
        ]);

        $this->historyPage($who)
            ->assertDontSeeHtml('data-pay-now')
            ->assertSeeHtml('data-history-wait')
            ->assertSee('Waiting for his invoice');
    }

    public function test_a_start_clean_answer_reads_as_paid_before_the_list_started(): void
    {
        $first = $this->driverTrip('2026-12-01 09:00:00', 20);
        $second = $this->driverTrip('2026-12-02 09:00:00', 30);
        $who = 'driver:' . $this->driver->id;

        Livewire::test(\Modules\Limousine\Livewire\MoneyStartClean::class)
            ->set('answer', 'all_paid')
            ->call('save')
            ->assertHasNoErrors();

        $history = $this->history($who);
        $this->assertSame(50.0, $history['earned']);
        $this->assertSame(50.0, $history['paid']);
        $this->assertSame(0.0, $history['owed']);
        $this->assertSame([$first->id => PayeeHistory::PAID, $second->id => PayeeHistory::PAID], $this->states($history));
        $this->assertSame('Before the list started', array_column($history['trips'], 'paid_by', 'id')[$first->id]);

        // One line for it, not two: Driver payments carries the same money.
        $this->assertCount(1, $history['payments']);
        $this->assertTrue($history['payments'][0]['before_start']);
        $this->assertSame(PayeeHistory::SOURCE_HERE, $history['payments'][0]['source']);

        $this->historyPage($who)
            ->assertSee('Before the list started')
            ->assertSee('Paid before the list started, not written down.')
            ->assertDontSeeHtml('data-pay-now');
    }
}
