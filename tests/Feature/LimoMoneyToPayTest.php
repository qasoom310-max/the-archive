<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Navigation\ModuleMenu;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Erp\Settings\Setting;
use App\Erp\Settings\SettingManager;
use App\Livewire\Pages\Dashboard;
use App\Models\Ir\IrModule;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Limousine\Livewire\Commissions;
use Modules\Limousine\Livewire\DriverPayments;
use Modules\Limousine\Livewire\MoneyPay;
use Modules\Limousine\Livewire\MoneyStartClean;
use Modules\Limousine\Livewire\MoneyToPay;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoDriverPayment;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPayout;
use Modules\Limousine\Models\LimoPayoutTrip;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoStartCleanAnswer;
use Modules\Limousine\Services\MoneyPayer;
use Modules\Limousine\Support\DriverBalances;
use Modules\Limousine\Support\MoneyOwed;
use Modules\Limousine\Support\StartClean;
use Modules\Limousine\Support\TripCommissions;
use Tests\TestCase;

/**
 * Money to pay: who is waiting for money from us (outside drivers, other
 * companies, people who brought a job), paying one name with its proof,
 * cancelling a wrong payment without deleting it, and the one-time Start
 * clean. For the owner and the accountant only.
 */
final class LimoMoneyToPayTest extends TestCase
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

    private function driverTrip(string $when, ?float $pay, ?LimoDriver $driver = null, string $status = LimoLeg::STATUS_COMPLETED): LimoLeg
    {
        $driver ??= $this->driver;

        return $this->trip($when, ['driver_id' => $driver->id, 'driver' => $driver->name, 'driver_payment' => $pay], $status);
    }

    private function companyTrip(string $when, string $company, ?float $cost, string $status = LimoLeg::STATUS_COMPLETED): LimoLeg
    {
        return $this->trip($when, ['car_id' => null, 'vehicle' => 'GMC, black', 'outside_company' => $company, 'outside_cost' => $cost], $status);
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

    /**
     * @return array<string, mixed>|null
     */
    private function waitingRow(string $id): ?array
    {
        foreach (app(MoneyOwed::class)->waiting() as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }

        return null;
    }

    private function payPage(string $who): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::withQueryParams(['who' => $who])->test(MoneyPay::class);
    }

    // ── Who is on the list, and with what amount ────────────────────────────

    public function test_each_kind_of_name_is_listed_with_what_it_is_owed_longest_waiting_first(): void
    {
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);

        $this->driverTrip('2026-12-10 09:00:00', 20);
        $this->driverTrip('2026-12-12 09:00:00', 30);
        $this->companyTrip('2026-12-05 09:00:00', 'Company A', 65);
        $this->companyTrip('2026-12-15 09:00:00', 'Company A', 40);
        $this->agentTrip('2026-12-17 09:00:00', $agent, 5);

        $waiting = app(MoneyOwed::class)->waiting();

        // The name waiting longest is first.
        $this->assertSame(['company:companya', 'driver:' . $this->driver->id, 'agent:' . $agent->id], array_column($waiting, 'id'));
        $this->assertSame([105.0, 50.0, 5.0], array_column($waiting, 'amount'));
        $this->assertSame([2, 2, 1], array_column($waiting, 'trips'));
        $this->assertSame('Company A', $waiting[0]['name']);
        $this->assertSame(14, $waiting[0]['days']);
        $this->assertSame('2026-12-05', $waiting[0]['since']?->toDateString());

        Livewire::test(MoneyToPay::class)
            ->assertOk()
            ->assertSeeInOrder(['Company A', 'Driver One', 'Agent One'])
            ->assertSee('160.00 BD')
            ->assertSee('3 names')
            ->assertSee('14 days')
            ->call('setShow', 'driver')
            ->assertSee('Driver One')
            ->assertDontSee('Company A')
            ->assertDontSee('Agent One')
            // The headline stays the whole figure whatever is shown below.
            ->assertSee('160.00 BD');
    }

    public function test_a_cancelled_trip_a_trip_not_driven_yet_and_one_before_the_start_date_are_not_owed(): void
    {
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);

        // Owed.
        $this->driverTrip('2026-12-10 09:00:00', 20);
        $this->companyTrip('2026-12-10 09:00:00', 'Company A', 65);
        $this->agentTrip('2026-12-10 09:00:00', $agent, 5);

        // Cancelled.
        $this->driverTrip('2026-12-11 09:00:00', 100, null, LimoLeg::STATUS_CANCELLED);
        $this->companyTrip('2026-12-11 09:00:00', 'Company A', 100, LimoLeg::STATUS_CANCELLED);
        $this->agentTrip('2026-12-11 09:00:00', $agent, 100, LimoLeg::STATUS_CANCELLED);

        // Not driven yet.
        $this->driverTrip('2026-12-25 09:00:00', 200, null, LimoLeg::STATUS_CONFIRMED);
        $this->companyTrip('2026-12-25 09:00:00', 'Company A', 200, LimoLeg::STATUS_CONFIRMED);
        $this->agentTrip('2026-12-25 09:00:00', $agent, 200, LimoLeg::STATUS_CONFIRMED);

        // Before the day trips count from (paid outside the system).
        $this->driverTrip('2026-10-15 09:00:00', 400);
        $this->companyTrip('2026-10-15 09:00:00', 'Company A', 400);

        $this->assertSame(20.0, $this->waitingRow('driver:' . $this->driver->id)['amount'] ?? null);
        $this->assertSame(65.0, $this->waitingRow('company:companya')['amount'] ?? null);
        $this->assertSame(5.0, $this->waitingRow('agent:' . $agent->id)['amount'] ?? null);
    }

    public function test_spellings_of_one_company_are_one_name_and_the_typed_text_is_left_alone(): void
    {
        $a = $this->companyTrip('2026-12-01 09:00:00', 'Company A', 10);
        $b = $this->companyTrip('2026-12-02 09:00:00', 'company a.', 20);
        $c = $this->companyTrip('2026-12-03 09:00:00', '  COMPANY  A ', 30);
        $this->companyTrip('2026-12-04 09:00:00', 'Company A', 40);
        $this->companyTrip('2026-12-05 09:00:00', 'Company B', 7);

        $waiting = app(MoneyOwed::class)->waiting();

        $this->assertCount(2, $waiting);
        $row = $this->waitingRow('company:companya');
        $this->assertNotNull($row);
        $this->assertSame(100.0, $row['amount']);
        $this->assertSame(4, $row['trips']);
        // Shown under the spelling typed most often.
        $this->assertSame('Company A', $row['name']);

        // Nothing was renamed on the trips.
        $this->assertSame('Company A', $a->refresh()->outside_company);
        $this->assertSame('company a.', $b->refresh()->outside_company);
        $this->assertSame('  COMPANY  A ', $c->refresh()->outside_company);
    }

    public function test_the_drivers_total_is_the_driver_payments_total_also_after_a_payment_made_on_that_page(): void
    {
        $other = LimoDriver::query()->create(['name' => 'Driver Two', 'pay_type' => LimoDriver::PAY_TYPE_COMMISSION]);

        $this->driverTrip('2026-12-01 09:00:00', 20);
        $this->driverTrip('2026-12-02 09:00:00', 30);
        $this->driverTrip('2026-12-03 09:00:00', 40);
        $this->driverTrip('2026-12-04 09:00:00', 12.5, $other);

        // The older page records a payment with no trips named.
        LimoDriverPayment::query()->create(['driver_id' => $this->driver->id, 'amount' => 35, 'paid_on' => '2026-12-05', 'method' => 'cash']);

        $balances = app(DriverBalances::class)->all();
        $pageTotal = round(array_sum(array_map(static fn (array $b): float => max(0.0, $b['owed']), $balances)), 3);

        $drivers = array_values(array_filter(app(MoneyOwed::class)->waiting(), static fn (array $r): bool => $r['kind'] === 'driver'));
        $this->assertSame($pageTotal, round(array_sum(array_column($drivers, 'amount')), 3));
        $this->assertSame(67.5, $pageTotal);

        // The 35 came off the oldest trips first: 20 gone, 15 of the 30 gone.
        $row = app(MoneyOwed::class)->find('driver', (string) $this->driver->id);
        $this->assertNotNull($row);
        $this->assertSame(55.0, $row['amount']);
        $this->assertSame([15.0, 40.0], array_column($row['lines'], 'amount'));
        $this->assertSame([true, false], array_column($row['lines'], 'part'));
        $this->assertSame(55.0, $balances[$this->driver->id]['owed']);

        Livewire::test(DriverPayments::class)->assertSee('67.50 BD');
        Livewire::test(MoneyToPay::class)->assertSee('67.50 BD');
    }

    public function test_a_trip_that_names_someone_with_no_amount_cannot_be_paid_yet_and_is_listed_apart(): void
    {
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);

        $this->companyTrip('2026-12-01 09:00:00', 'Company A', null);
        $this->driverTrip('2026-12-02 09:00:00', null);
        $this->agentTrip('2026-12-03 09:00:00', $agent, null);
        // A cost typed in the Commission box for their driver shows under that driver, so the company is not flagged.
        $this->trip('2026-12-04 09:00:00', ['car_id' => null, 'outside_company' => 'Company B', 'driver_id' => $this->driver->id, 'driver' => 'Driver One', 'driver_payment' => 25]);
        // Not driven yet: nothing to chase.
        $this->companyTrip('2026-12-25 09:00:00', 'Company C', null, LimoLeg::STATUS_CONFIRMED);
        // An amount typed for a driver with no driver chosen names nobody: kept in sight under the company.
        $this->trip('2026-12-05 09:00:00', ['car_id' => null, 'outside_company' => 'Company D', 'driver_id' => null, 'driver_payment' => 18]);

        $money = app(MoneyOwed::class);
        $blocked = $money->blocked();

        $this->assertSame(['company:companya', 'driver:' . $this->driver->id, 'agent:' . $agent->id, 'company:companyd'], array_column($blocked, 'id'));
        $this->assertSame([1, 1, 1, 1], array_column($blocked, 'trips'));
        $this->assertStringContainsString('no driver is chosen', $blocked[3]['lines'][0]['note']);

        // Only the trip with an amount is owed.
        $this->assertSame(['driver:' . $this->driver->id], array_column($money->waiting(), 'id'));
        $this->assertSame(25.0, $money->waiting()[0]['amount']);

        Livewire::test(MoneyToPay::class)
            ->assertSee('Cannot be paid yet')
            ->assertSee('no amount typed')
            ->call('showTrips', 'company:companya', true)
            ->assertSee('Open the booking');
    }

    /**
     * The Assign box's answers ("Who does this trip?"): "not agreed yet" is a
     * trip somebody still waits for an amount on; "nothing to pay" is nobody
     * waiting at all.
     */
    public function test_cannot_be_paid_yet_follows_the_answers_given_in_the_assign_box(): void
    {
        $salaried = LimoDriver::query()->create(['name' => 'Driver Two', 'pay_type' => LimoDriver::PAY_TYPE_COMPANY]);

        // Answered "nothing to pay": the company, a driver paid per trip, and
        // the other company's own driver. Nobody waits for these.
        $this->trip('2026-12-01 09:00:00', [
            'car_id' => null, 'outside_company' => 'Company A', 'outside_cost' => 0, 'outside_cost_answer' => LimoLeg::PAY_NOTHING,
            'driver_id' => $this->driver->id, 'driver' => 'Driver One', 'their_driver' => true,
            'driver_payment' => 0, 'driver_pay_answer' => LimoLeg::PAY_NOTHING,
        ]);
        // A driver on a salary when it was answered, moved to per trip since.
        $moved = LimoDriver::query()->create(['name' => 'Driver Three', 'pay_type' => LimoDriver::PAY_TYPE_COMMISSION, 'commission_amount' => 10]);
        $this->trip('2026-12-02 09:00:00', ['driver_id' => $moved->id, 'driver' => 'Driver Three', 'driver_payment' => null, 'driver_pay_answer' => LimoLeg::PAY_NOTHING]);

        // "Not agreed yet" with the company, while our driver has his amount:
        // the company still waits, and the driver is owed.
        $open = $this->trip('2026-12-03 09:00:00', [
            'car_id' => null, 'outside_company' => 'Company B', 'outside_cost' => null, 'outside_cost_answer' => LimoLeg::PAY_NOT_AGREED,
            'driver_id' => $this->driver->id, 'driver' => 'Driver One', 'their_driver' => false,
            'driver_payment' => 12, 'driver_pay_answer' => LimoLeg::PAY_AMOUNT,
        ]);
        // "Not agreed yet" with a driver on a salary: he is not paid per
        // trip, and the trip is in sight all the same.
        $agree = $this->trip('2026-12-04 09:00:00', ['driver_id' => $salaried->id, 'driver' => 'Driver Two', 'driver_payment' => null, 'driver_pay_answer' => LimoLeg::PAY_NOT_AGREED]);
        // A driver on a salary with nothing asked: nobody is waiting.
        $this->trip('2026-12-05 09:00:00', ['driver_id' => $salaried->id, 'driver' => 'Driver Two']);

        $money = app(MoneyOwed::class);
        $blocked = $money->blocked(null, true);

        $this->assertSame(['company:companyb', 'driver:' . $salaried->id], array_column($blocked, 'id'));
        $this->assertSame([[$open->id], [$agree->id]], array_map(static fn (array $row): array => array_column($row['lines'], 'leg_id'), $blocked));

        // Owed: the driver's 12 alone. A zero is not a debt.
        $this->assertSame(['driver:' . $this->driver->id], array_column($money->waiting(), 'id'));
        $this->assertSame(12.0, $money->waiting()[0]['amount']);

        // Once the amount is agreed and typed, the company moves up to the list.
        $open->forceFill(['outside_cost' => 45, 'outside_cost_answer' => LimoLeg::PAY_AMOUNT])->saveQuietly();
        $this->assertSame(['driver:' . $salaried->id], array_column($money->blocked(), 'id'));
        $this->assertSame(45.0, $this->waitingRow('company:companyb')['amount'] ?? null);
    }

    // ── Paying ──────────────────────────────────────────────────────────────

    public function test_paying_some_trips_of_a_name_leaves_the_rest_on_the_list(): void
    {
        $first = $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $second = $this->companyTrip('2026-12-02 09:00:00', 'Company A', 40);
        $third = $this->companyTrip('2026-12-03 09:00:00', 'Company A', 90);

        $page = $this->payPage('company:companya')
            ->assertOk()
            ->assertSee('Pay Company A')
            ->assertSee('195.00 BD')
            ->assertSet('method', 'transfer')
            ->assertSet('paidOn', '2026-12-19')
            // All ticked to begin with.
            ->assertSet('ticked', ['t' . $first->id => true, 't' . $second->id => true, 't' . $third->id => true])
            ->set('ticked.t' . $third->id, false)
            ->assertSee('105.00 BD')
            ->assertSee('2 trips');

        $page->call('attachProof', $this->proof())
            ->assertHasNoErrors()
            ->set('paidOn', '2026-12-18')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(url('/app/limousine/money_to_pay'));

        $payout = LimoPayout::query()->sole();
        $this->assertSame('PAY/00001', $payout->reference);
        $this->assertSame('company', $payout->payee_kind);
        $this->assertSame('companya', $payout->company_key);
        $this->assertSame('Company A', $payout->payee_name);
        $this->assertSame(105.0, $payout->amount);
        $this->assertSame('transfer', $payout->method);
        $this->assertSame('2026-12-18', $payout->paid_on->toDateString());
        $this->assertSame($this->owner->id, $payout->recorded_by_user_id);
        $this->assertSame([$first->id, $second->id], $payout->trips()->orderBy('leg_id')->pluck('leg_id')->all());

        // The proof is kept on the private disk, with the payment.
        $this->assertNotNull($payout->proof_path);
        Storage::disk(LimoPayout::PROOF_DISK)->assertExists((string) $payout->proof_path);

        // The paid trips left the list; the unticked one stays.
        $row = $this->waitingRow('company:companya');
        $this->assertNotNull($row);
        $this->assertSame(90.0, $row['amount']);
        $this->assertSame(['t' . $third->id], array_column($row['lines'], 'id'));

        Livewire::test(MoneyToPay::class)
            ->assertSee('90.00 BD')
            ->call('setTab', 'paid')
            ->assertSee('PAY/00001')
            ->assertSee('105.00 BD')
            ->call('showPayout', $payout->id)
            ->assertSee('Hotel One');
    }

    public function test_there_is_no_saving_without_the_proof(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);

        $this->payPage('company:companya')
            ->call('save')
            ->assertHasErrors(['proof'])
            ->assertNoRedirect();

        // A token that was never uploaded, or someone else's, is no proof either.
        $this->payPage('company:companya')
            ->call('attachProof', str_repeat('a', 40))
            ->assertHasErrors(['proof'])
            ->call('save')
            ->assertHasErrors(['proof']);

        $token = $this->proof();
        $this->actingAs($this->accountant);
        $this->payPage('company:companya')
            ->call('attachProof', $token)
            ->assertHasErrors(['proof'])
            ->call('save')
            ->assertHasErrors(['proof']);

        $this->assertSame(0, LimoPayout::query()->count());
        $this->assertSame(65.0, $this->waitingRow('company:companya')['amount'] ?? null);

        // The rule holds below the page too: nothing is written without a file
        // this page stored, whoever calls.
        $this->actingAs($this->owner);
        $leg = LimoLeg::query()->where('outside_company', 'Company A')->sole();
        Storage::disk(LimoPayout::PROOF_DISK)->put('limo_expense_bills/other.jpg', 'x');
        $payer = app(\Modules\Limousine\Services\MoneyPayer::class);

        foreach (['', 'limo_expense_bills/other.jpg', LimoPayout::PROOF_FOLDER . '/never-uploaded.jpg', '../' . LimoPayout::PROOF_FOLDER . '/x.jpg'] as $path) {
            try {
                $payer->pay($this->owner, 'company', 'companya', ['t' . $leg->id], 65000, [
                    'method' => 'transfer', 'paid_on' => '2026-12-19', 'proof_path' => $path, 'proof_name' => 'x.jpg', 'proof_mime' => 'image/jpeg',
                ]);
                $this->fail('A payment was saved with no proof: "' . $path . '"');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('proof', $e->errors());
            }
        }
        $this->assertSame(0, LimoPayout::query()->count());
    }

    public function test_the_same_trip_cannot_be_paid_twice_and_a_changed_amount_stops_the_saving(): void
    {
        $leg = $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);

        $first = $this->payPage('company:companya')->call('attachProof', $this->proof());
        $second = $this->payPage('company:companya')->call('attachProof', $this->proof('second.jpg'));

        $first->call('save')->assertHasNoErrors();
        // The second window still shows the trip; saving it is refused.
        $second->call('save')->assertHasErrors(['ticked'])->assertNoRedirect();
        $this->assertSame(1, LimoPayout::query()->count());

        // A trip paid from another window drops off this one: the next press saves what is left.
        $second = $this->companyTrip('2026-12-02 09:00:00', 'Company B', 40);
        $third = $this->companyTrip('2026-12-03 09:00:00', 'Company B', 90);
        $slow = $this->payPage('company:companyb')->call('attachProof', $this->proof('slow.jpg'))->assertSee('130.00 BD');
        $this->payPage('company:companyb')->set('ticked.t' . $third->id, false)->call('attachProof', $this->proof('fast.jpg'))->call('save')->assertHasNoErrors();

        $slow->call('save')
            ->assertHasErrors(['ticked'])
            ->assertNoRedirect()
            ->assertSet('ticked', ['t' . $third->id => true])
            ->assertSee('90.00 BD')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame([40.0, 90.0], LimoPayout::query()->where('company_key', 'companyb')->orderBy('id')->pluck('amount')->all());
        $this->assertNull($this->waitingRow('company:companyb'));
        $this->assertSame(1, LimoPayoutTrip::query()->where('leg_id', $second->id)->count());

        // The unique key is the hard stop behind it.
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        LimoPayoutTrip::query()->create([
            'payout_id' => LimoPayout::query()->where('company_key', 'companya')->sole()->id, 'leg_id' => $leg->id, 'amount' => 65,
            'active_key' => LimoPayoutTrip::activeKey('company', 'companya', $leg->id),
        ]);
    }

    public function test_an_amount_changed_while_the_page_was_open_is_not_saved_unseen(): void
    {
        $leg = $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);

        $page = $this->payPage('company:companya')->call('attachProof', $this->proof())->assertSee('65.00 BD');

        // Someone corrects the cost on the trip meanwhile.
        $leg->forceFill(['outside_cost' => 80])->saveQuietly();

        $page->call('save')->assertHasErrors(['ticked'])->assertNoRedirect()->assertSee('80.00 BD');
        $this->assertSame(0, LimoPayout::query()->count());

        // Seen now: the second press saves the amount on screen.
        $page->call('save')->assertHasNoErrors();
        $this->assertSame(80.0, LimoPayout::query()->sole()->amount);
    }

    public function test_paying_a_driver_writes_the_same_money_on_driver_payments(): void
    {
        $first = $this->driverTrip('2026-12-01 09:00:00', 20);
        $this->driverTrip('2026-12-02 09:00:00', 30);
        $who = 'driver:' . $this->driver->id;

        $this->actingAs($this->accountant);
        $page = $this->payPage($who)->assertSee('50.00 BD');
        $page->set('ticked', ['t' . $first->id => true])
            ->set('method', 'cash')
            ->call('attachProof', $this->proof())
            ->call('save')
            ->assertHasNoErrors();

        $payout = LimoPayout::query()->sole();
        $payment = LimoDriverPayment::query()->sole();
        $this->assertSame($payment->id, $payout->driver_payment_id);
        $this->assertSame(20.0, $payment->amount);
        $this->assertSame('cash', $payment->method);
        $this->assertSame($this->accountant->id, $payment->recorded_by_user_id);
        $this->assertStringContainsString('PAY/00001', (string) $payment->note);

        // Both pages show the same 30 still owed.
        $this->assertSame(30.0, app(DriverBalances::class)->of($this->driver->id)['owed'] ?? null);
        $this->assertSame(30.0, $this->waitingRow($who)['amount'] ?? null);

        // Cash is only the way it was paid: the petty cash is untouched.
        $this->assertSame(0, LimoPettyAdvance::query()->count());
        $this->assertSame(0, LimoExpense::query()->count());
    }

    public function test_paying_a_commission_stamps_the_trips_paid_and_writes_the_commission_expense(): void
    {
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);
        $first = $this->agentTrip('2026-12-01 09:00:00', $agent, 5);
        $second = $this->agentTrip('2026-12-02 09:00:00', $agent, 7);
        $who = 'agent:' . $agent->id;

        $this->payPage($who)
            ->set('ticked.t' . $second->id, false)
            ->call('attachProof', $this->proof())
            ->call('save')
            ->assertHasNoErrors();

        $payout = LimoPayout::query()->sole();
        $this->assertSame(5.0, $payout->amount);
        $this->assertNotNull($first->refresh()->agent_paid_at);
        $this->assertSame('Owner One', $first->agent_paid_by);
        $this->assertNull($second->refresh()->agent_paid_at);

        // One Commission expense, as "Mark paid" on the Commissions page writes.
        $expense = LimoExpense::query()->sole();
        $this->assertSame(LimoExpense::CATEGORY_COMMISSION, $expense->category);
        $this->assertSame(5.0, $expense->amount);
        $this->assertSame($expense->id, $payout->expense_id);
        $this->assertSame($expense->id, (int) $first->agent_expense_id);

        // The Commissions page and this list agree on what is still owed.
        $owedThere = round((float) TripCommissions::owedQuery()->where('agent_id', $agent->id)->sum('agent_commission'), 3);
        $this->assertSame(7.0, $owedThere);
        $this->assertSame(7.0, $this->waitingRow($who)['amount'] ?? null);

        // A trip paid here is not undone on the Commissions page.
        Livewire::test(Commissions::class)
            ->call('undoPaid', $first->id)
            ->assertSee('Money to pay');
        $this->assertNotNull($first->refresh()->agent_paid_at);
    }

    public function test_the_lines_always_add_up_to_what_driver_payments_owes_whatever_is_paid_or_cancelled(): void
    {
        $first = $this->driverTrip('2026-12-01 09:00:00', 20);
        $second = $this->driverTrip('2026-12-02 09:00:00', 30);
        $third = $this->driverTrip('2026-12-03 09:00:00', 40);
        $who = 'driver:' . $this->driver->id;

        $agree = function () use ($who): float {
            $owed = app(DriverBalances::class)->of($this->driver->id)['owed'] ?? 0.0;
            $row = app(MoneyOwed::class)->find('driver', (string) $this->driver->id);
            $lines = round((float) array_sum(array_column($row['lines'] ?? [], 'amount')), 3);

            $this->assertSame(max(0.0, $owed), $lines, 'the lines add up to what Driver payments owes');
            $this->assertSame(max(0.0, $owed), $row['amount'] ?? 0.0);
            $this->assertSame(max(0.0, $owed), $this->waitingRow($who)['amount'] ?? 0.0);

            return $owed;
        };

        $this->assertSame(90.0, $agree());

        // The older page pays 35 with no trips named: the oldest trips are covered first.
        $old = LimoDriverPayment::query()->create(['driver_id' => $this->driver->id, 'amount' => 35, 'paid_on' => '2026-12-05', 'method' => 'cash']);
        $this->assertSame(55.0, $agree());

        // The half-covered trip alone is paid here: 15 of its 30.
        $this->payPage($who)
            ->assertSet('ticked', ['t' . $second->id => true, 't' . $third->id => true])
            ->set('ticked.t' . $third->id, false)
            ->assertSee('15.00 BD')
            ->assertSee('Part of this trip is already paid.')
            ->call('attachProof', $this->proof())
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(15.0, LimoPayout::query()->sole()->amount);
        $this->assertSame(40.0, $agree());

        // The older payment turns out wrong and is cancelled there. The trip
        // closed here was worth 30 and only 15 was paid for it: that 15 is
        // "left from before", and the first trip is waiting again.
        $old->forceFill(['cancelled_at' => now(), 'cancel_reason' => 'Wrong driver'])->save();
        $this->assertSame(75.0, $agree());
        $row = app(MoneyOwed::class)->find('driver', (string) $this->driver->id);
        $this->assertSame(['t' . $first->id, 't' . $third->id, MoneyOwed::REST], array_column($row['lines'] ?? [], 'id'));
        $this->assertSame([20.0, 40.0, 15.0], array_column($row['lines'] ?? [], 'amount'));

        // What is left from before is paid like any other line.
        $this->payPage($who)
            ->assertSee('Left from before')
            ->set('ticked.t' . $first->id, false)
            ->set('ticked.t' . $third->id, false)
            ->assertSee('15.00 BD')
            ->call('attachProof', $this->proof('rest.jpg'))
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(60.0, $agree());

        // An amount changed on a trip already paid shows up as the difference.
        $second->forceFill(['driver_payment' => 36])->saveQuietly();
        $this->assertSame(66.0, $agree());
        $second->forceFill(['driver_payment' => 25])->saveQuietly();
        // 5 too much was paid for it: that comes off the oldest open trip.
        $this->assertSame(55.0, $agree());
        $row = app(MoneyOwed::class)->find('driver', (string) $this->driver->id);
        $this->assertSame([15.0, 40.0], array_column($row['lines'] ?? [], 'amount'));

        // Everything left is paid: nothing waiting on either page.
        $this->payPage($who)->call('attachProof', $this->proof('all.jpg'))->call('save')->assertHasNoErrors();
        $this->assertSame(0.0, $agree());
        $this->assertNull($this->waitingRow($who));
    }

    public function test_a_cost_changed_on_a_company_trip_already_paid_shows_as_the_difference(): void
    {
        $paid = $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $this->payPage('company:companya')->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();
        $this->assertNull($this->waitingRow('company:companya'));

        // The cost goes up after the payment: the difference is owed.
        $paid->forceFill(['outside_cost' => 80])->saveQuietly();
        $row = app(MoneyOwed::class)->find('company', 'companya');
        $this->assertSame(15.0, $row['amount'] ?? null);
        $this->assertSame([MoneyOwed::REST], array_column($row['lines'] ?? [], 'id'));

        // The cost goes down: what was paid too much comes off the next trip.
        $paid->forceFill(['outside_cost' => 50])->saveQuietly();
        $this->assertNull($this->waitingRow('company:companya'));
        $next = $this->companyTrip('2026-12-10 09:00:00', 'Company A', 40);
        $row = app(MoneyOwed::class)->find('company', 'companya');
        $this->assertSame(25.0, $row['amount'] ?? null);
        $this->assertSame(['t' . $next->id], array_column($row['lines'] ?? [], 'id'));
        $this->assertTrue($row['lines'][0]['part'] ?? false);
    }

    public function test_waiting_days_are_whole_calendar_days(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-19 01:00:00'));
        $this->companyTrip('2026-12-18 23:00:00', 'Company A', 65);
        $this->companyTrip('2026-12-19 00:30:00', 'Company B', 40);

        $this->assertSame(1, $this->waitingRow('company:companya')['days'] ?? null);
        $this->assertSame(0, $this->waitingRow('company:companyb')['days'] ?? null);

        Livewire::test(MoneyToPay::class)
            // The date is kept whole, so an Arabic sentence does not read it back to front.
            ->assertSee("Waiting since \u{2066}18-Dec-2026\u{2069}")
            ->assertSee('1 day')
            ->assertSee('Today');
    }

    // ── Cancelling ──────────────────────────────────────────────────────────

    public function test_cancelling_a_payment_brings_the_trips_back_and_keeps_the_payment_visible(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $this->companyTrip('2026-12-02 09:00:00', 'Company A', 40);

        $this->payPage('company:companya')->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();
        $payout = LimoPayout::query()->sole();
        $this->assertNull($this->waitingRow('company:companya'));

        Livewire::test(MoneyToPay::class)
            ->call('setTab', 'paid')
            ->call('openCancel', $payout->id)
            ->call('confirmCancel')
            ->assertHasErrors(['cancelReason'])
            ->set('cancelReason', 'Sent to the wrong company')
            ->call('confirmCancel')
            ->assertHasNoErrors()
            // Still there, crossed out, with the reason.
            ->assertSee('PAY/00001')
            ->assertSee('Sent to the wrong company');

        $payout->refresh();
        $this->assertTrue($payout->isCancelled());
        $this->assertSame($this->owner->id, $payout->cancelled_by_user_id);
        $this->assertSame('Sent to the wrong company', $payout->cancel_reason);

        // Nothing was deleted: the payment, its trips and its proof are all on file.
        $this->assertSame(1, LimoPayout::query()->count());
        $this->assertSame(2, LimoPayoutTrip::query()->count());
        $this->assertSame(0, LimoPayoutTrip::query()->whereNotNull('active_key')->count());
        Storage::disk(LimoPayout::PROOF_DISK)->assertExists((string) $payout->proof_path);

        // The trips are waiting again, and can be paid again.
        $this->assertSame(105.0, $this->waitingRow('company:companya')['amount'] ?? null);
        $this->payPage('company:companya')->call('attachProof', $this->proof('again.jpg'))->call('save')->assertHasNoErrors();
        $this->assertSame(2, LimoPayout::query()->count());
        $this->assertNull($this->waitingRow('company:companya'));
    }

    public function test_cancelling_a_driver_payment_on_either_page_keeps_the_two_pages_together(): void
    {
        $this->driverTrip('2026-12-01 09:00:00', 20);
        $this->driverTrip('2026-12-02 09:00:00', 30);
        $who = 'driver:' . $this->driver->id;

        // Cancelled here: the row on Driver payments is cancelled with it.
        $this->payPage($who)->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();
        $payout = LimoPayout::query()->sole();
        Livewire::test(MoneyToPay::class)->call('openCancel', $payout->id)->set('cancelReason', 'Typed twice')->call('confirmCancel')->assertHasNoErrors();

        $payment = LimoDriverPayment::query()->sole();
        $this->assertTrue($payment->isCancelled());
        $this->assertSame('Typed twice', $payment->cancel_reason);
        $this->assertSame(50.0, app(DriverBalances::class)->of($this->driver->id)['owed'] ?? null);
        $this->assertSame(50.0, $this->waitingRow($who)['amount'] ?? null);
        $this->assertCount(2, $this->waitingRow($who)['lines'] ?? []);

        // Cancelled on Driver payments: the payment here goes with it, and its trips come back one by one.
        $this->payPage($who)->call('attachProof', $this->proof('again.jpg'))->call('save')->assertHasNoErrors();
        $second = LimoPayout::query()->whereNull('cancelled_at')->sole();
        $this->assertNull($this->waitingRow($who));

        Livewire::test(DriverPayments::class)
            ->call('openCancel', $second->driver_payment_id)
            ->set('cancelReason', 'Bank sent it back')
            ->call('confirmCancel')
            ->assertHasNoErrors();

        $second->refresh();
        $this->assertTrue($second->isCancelled());
        $this->assertSame('Bank sent it back', $second->cancel_reason);
        $this->assertSame(50.0, $this->waitingRow($who)['amount'] ?? null);
        $this->assertCount(2, $this->waitingRow($who)['lines'] ?? []);
    }

    public function test_cancelling_a_commission_payment_makes_the_trips_owed_again_and_takes_the_cost_off_expenses(): void
    {
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);
        $leg = $this->agentTrip('2026-12-01 09:00:00', $agent, 5);
        $who = 'agent:' . $agent->id;

        $this->payPage($who)->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();
        $payout = LimoPayout::query()->sole();
        $this->assertSame(5.0, LimoExpense::query()->sole()->amount);

        Livewire::test(MoneyToPay::class)->call('openCancel', $payout->id)->set('cancelReason', 'Wrong person')->call('confirmCancel')->assertHasNoErrors();

        $leg->refresh();
        $this->assertNull($leg->agent_paid_at);
        $this->assertNull($leg->agent_expense_id);
        $this->assertSame(5.0, $this->waitingRow($who)['amount'] ?? null);

        // The expense row stays (nothing is deleted) and counts for nothing.
        $expense = LimoExpense::query()->sole();
        $this->assertSame(0.0, $expense->amount);
        $this->assertStringContainsString('cancelled', (string) $expense->notes);
    }

    public function test_only_the_owner_cancels_a_payment(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $this->payPage('company:companya')->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();
        $payout = LimoPayout::query()->sole();

        $this->actingAs($this->accountant);
        Livewire::test(MoneyToPay::class)->assertOk()->call('openCancel', $payout->id)->assertForbidden();
        Livewire::test(MoneyToPay::class)->call('confirmCancel')->assertForbidden();

        $this->assertFalse($payout->refresh()->isCancelled());
    }

    // ── Start clean ─────────────────────────────────────────────────────────

    public function test_start_clean_all_paid_closes_what_the_list_showed_without_deleting_anything(): void
    {
        $this->driverTrip('2026-12-01 09:00:00', 20);
        $this->driverTrip('2026-12-02 09:00:00', 30);
        $who = 'driver:' . $this->driver->id;

        Livewire::test(MoneyStartClean::class)
            ->assertOk()
            ->assertSee('Name 1 of 1')
            ->assertSee('Driver One')
            ->assertSet('current', $who)
            ->set('answer', 'all_paid')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Start clean is finished.')
            ->assertSee('Answered so far');

        $answer = LimoStartCleanAnswer::query()->sole();
        $this->assertSame('all_paid', $answer->answer);
        $this->assertSame(50.0, $answer->system_amount);
        $this->assertSame(2, $answer->system_trips);
        $this->assertSame($this->owner->id, $answer->answered_by_user_id);
        $this->assertNotNull($answer->created_at);

        // Recorded as money paid before the list started: no method, no proof.
        $payout = LimoPayout::query()->sole();
        $this->assertSame($payout->id, $answer->payout_id);
        $this->assertSame(LimoPayout::KIND_BEFORE_START, $payout->kind);
        $this->assertSame(50.0, $payout->amount);
        $this->assertNull($payout->method);
        $this->assertFalse($payout->hasProof());
        $this->assertSame(2, $payout->trips()->count());

        // Driver payments carries it too, so the two pages agree at zero.
        $payment = LimoDriverPayment::query()->sole();
        $this->assertSame('before_start', $payment->method);
        $this->assertSame(0.0, app(DriverBalances::class)->of($this->driver->id)['owed'] ?? null);
        $this->assertNull($this->waitingRow($who));
        Livewire::test(DriverPayments::class)->assertSee('Before the list started');

        // The trips themselves are untouched.
        $this->assertSame(2, LimoLeg::query()->whereNotNull('driver_payment')->count());
    }

    public function test_start_clean_still_waiting_keeps_that_amount_on_the_newest_trips(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $this->companyTrip('2026-12-02 09:00:00', 'Company A', 40);
        $newest = $this->companyTrip('2026-12-03 09:00:00', 'Company A', 90);

        Livewire::test(MoneyStartClean::class)
            ->assertSee('195.00 BD')
            ->set('answer', 'still_waiting')
            ->call('save')
            ->assertHasErrors(['stillWaiting'])
            ->set('stillWaiting', '500')
            ->call('save')
            ->assertHasErrors(['stillWaiting'])
            ->set('stillWaiting', '100')
            ->call('save')
            ->assertHasNoErrors();

        $answer = LimoStartCleanAnswer::query()->sole();
        $this->assertSame('still_waiting', $answer->answer);
        $this->assertSame(100.0, $answer->still_waiting);
        $this->assertSame(195.0, $answer->system_amount);

        $payout = LimoPayout::query()->sole();
        $this->assertSame(LimoPayout::KIND_BEFORE_START, $payout->kind);
        $this->assertSame(95.0, $payout->amount);

        // 100 is still waiting: the oldest trips were covered first.
        $row = $this->waitingRow('company:companya');
        $this->assertNotNull($row);
        $this->assertSame(100.0, $row['amount']);
        $this->assertSame([10.0, 90.0], array_column($row['lines'], 'amount'));
        $this->assertSame('t' . $newest->id, $row['lines'][1]['id']);

        // "The list is right" is an answer too, and writes no payment.
        $this->companyTrip('2026-12-04 09:00:00', 'Company B', 30);
        Livewire::withQueryParams(['who' => 'company:companyb'])->test(MoneyStartClean::class)
            ->set('answer', 'still_waiting')
            ->set('stillWaiting', '30')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(1, LimoPayout::query()->count());
        $this->assertSame(30.0, $this->waitingRow('company:companyb')['amount'] ?? null);
    }

    public function test_start_clean_not_sure_keeps_the_name_and_asks_it_again_after_the_others(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $this->driverTrip('2026-12-02 09:00:00', 20);
        $driver = 'driver:' . $this->driver->id;

        $page = Livewire::test(MoneyStartClean::class)
            ->assertSee('Name 1 of 2')
            ->assertSet('current', 'company:companya')
            ->set('answer', 'not_sure')
            ->call('save')
            ->assertHasNoErrors()
            // The next name is asked; the unsure one waits behind it.
            ->assertSee('Name 2 of 2')
            ->assertSet('current', $driver);

        $this->assertSame('not_sure', LimoStartCleanAnswer::query()->sole()->answer);
        $this->assertSame(0, LimoPayout::query()->count());
        $this->assertSame(65.0, $this->waitingRow('company:companya')['amount'] ?? null);

        $page->set('answer', 'all_paid')
            ->call('save')
            ->assertHasNoErrors()
            // Back to the name that was not sure.
            ->assertSet('current', 'company:companya')
            ->assertSee('1 to ask first')
            ->set('answer', 'all_paid')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Start clean is finished.');

        // The "not sure" is kept, marked as replaced; the new answer stands beside it.
        $this->assertSame(3, LimoStartCleanAnswer::query()->count());
        $unsure = LimoStartCleanAnswer::query()->where('answer', 'not_sure')->sole();
        $this->assertNotNull($unsure->withdrawn_at);
        $this->assertSame(0, count(app(StartClean::class)->state()['pending']));
        $this->assertSame([], app(MoneyOwed::class)->waiting());
    }

    public function test_start_clean_commission_is_answered_in_whole_trips(): void
    {
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);
        $old = $this->agentTrip('2026-12-01 09:00:00', $agent, 5);
        $new = $this->agentTrip('2026-12-02 09:00:00', $agent, 7);
        $who = 'agent:' . $agent->id;

        Livewire::withQueryParams(['who' => $who])->test(MoneyStartClean::class)
            ->set('answer', 'still_waiting')
            ->set('stillWaiting', '6')
            ->call('save')
            ->assertHasErrors(['stillWaiting'])
            ->set('stillWaiting', '7')
            ->call('save')
            ->assertHasNoErrors();

        // The older trip was paid before the list started; no expense is written for that.
        $this->assertNotNull($old->refresh()->agent_paid_at);
        $this->assertNull($new->refresh()->agent_paid_at);
        $this->assertSame(0, LimoExpense::query()->count());
        $this->assertSame(7.0, $this->waitingRow($who)['amount'] ?? null);
        $this->assertSame(7.0, round((float) TripCommissions::owedQuery()->where('agent_id', $agent->id)->sum('agent_commission'), 3));
    }

    public function test_a_name_can_be_answered_again_and_the_old_answer_stays_on_file(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);

        Livewire::test(MoneyStartClean::class)->set('answer', 'all_paid')->call('save')->assertHasNoErrors();
        $first = LimoStartCleanAnswer::query()->sole();
        $this->assertNull($this->waitingRow('company:companya'));

        // Opened for that one name: it shows the answer instead of asking twice.
        $page = Livewire::withQueryParams(['who' => 'company:companya'])->test(MoneyStartClean::class)
            ->assertSee('Answer again')
            ->assertSet('current', '');
        $page->set('answer', 'all_paid')->call('save');
        $this->assertSame(1, LimoStartCleanAnswer::query()->count());

        $page->call('answerAgain', $first->id)
            ->assertHasNoErrors()
            ->assertSet('current', 'company:companya')
            ->set('answer', 'still_waiting')
            ->set('stillWaiting', '25')
            ->call('save')
            ->assertHasNoErrors();

        // Both answers and both "before the list started" rows are on file.
        $this->assertSame(2, LimoStartCleanAnswer::query()->count());
        $this->assertNotNull($first->refresh()->withdrawn_at);
        $this->assertSame($this->owner->id, $first->withdrawn_by_user_id);
        $this->assertSame(2, LimoPayout::query()->count());
        $this->assertSame(1, LimoPayout::query()->whereNotNull('cancelled_at')->count());

        $current = LimoStartCleanAnswer::query()->whereNull('withdrawn_at')->sole();
        $this->assertSame('still_waiting', $current->answer);
        $this->assertSame(25.0, $this->waitingRow('company:companya')['amount'] ?? null);
    }

    public function test_start_clean_for_a_driver_stays_in_step_with_driver_payments(): void
    {
        $this->driverTrip('2026-12-01 09:00:00', 20);
        $this->driverTrip('2026-12-02 09:00:00', 30);
        $who = 'driver:' . $this->driver->id;

        // Still waiting 30: the other 20 was handed over before the list started.
        Livewire::withQueryParams(['who' => $who])->test(MoneyStartClean::class)
            ->set('answer', 'still_waiting')
            ->set('stillWaiting', '30')
            ->call('save')
            ->assertHasNoErrors();

        $payment = LimoDriverPayment::query()->sole();
        $this->assertSame(20.0, $payment->amount);
        $this->assertSame('before_start', $payment->method);
        $this->assertSame(30.0, app(DriverBalances::class)->of($this->driver->id)['owed'] ?? null);
        $this->assertSame(30.0, $this->waitingRow($who)['amount'] ?? null);

        // Answered again: the "before the list started" row is cancelled on both pages, never deleted.
        $answer = LimoStartCleanAnswer::query()->sole();
        Livewire::withQueryParams(['who' => $who])->test(MoneyStartClean::class)->call('answerAgain', $answer->id)->assertHasNoErrors();

        $this->assertTrue($payment->refresh()->isCancelled());
        $this->assertTrue(LimoPayout::query()->sole()->isCancelled());
        $this->assertSame(50.0, app(DriverBalances::class)->of($this->driver->id)['owed'] ?? null);
        $this->assertSame(50.0, $this->waitingRow($who)['amount'] ?? null);
        $this->assertSame(1, LimoDriverPayment::query()->count());
    }

    public function test_a_name_whose_trips_all_came_after_the_list_started_is_not_asked(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        Livewire::test(MoneyStartClean::class)->set('answer', 'all_paid')->call('save')->assertHasNoErrors();

        // Three days on, a new name appears with a trip driven after the list started.
        Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00'));
        $this->companyTrip('2026-12-21 09:00:00', 'Company B', 30);
        // And an old trip of another name gets its amount typed late: that one is asked.
        $this->companyTrip('2026-12-02 09:00:00', 'Company C', 45);

        $pending = app(StartClean::class)->state()['pending'];
        $this->assertSame(['company:companyc'], array_column($pending, 'id'));

        Livewire::test(MoneyToPay::class)->assertSee('Start clean: 1 name left to answer');
    }

    public function test_a_name_owed_only_for_trips_after_the_list_started_cannot_be_answered(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        Livewire::test(MoneyStartClean::class)->set('answer', 'all_paid')->call('save')->assertHasNoErrors();

        // Three days on: a trip driven after the list started, recorded properly from its first day.
        Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00'));
        $this->companyTrip('2026-12-21 09:00:00', 'Company B', 30);
        // And an old trip of a third name whose amount was typed late.
        $this->companyTrip('2026-12-02 09:00:00', 'Company C', 45);

        // The page for that one name has nothing to ask, and says where to pay it.
        Livewire::withQueryParams(['who' => 'company:companyb'])->test(MoneyStartClean::class)
            ->assertOk()
            ->assertSet('current', '')
            ->assertSee('is from after the list started')
            ->assertDontSee('What is true today?')
            ->set('answer', 'all_paid')
            ->call('save')
            ->assertHasNoErrors();

        // Asked straight of the saving, past the page: refused all the same.
        foreach (['all_paid', 'still_waiting', 'not_sure'] as $answer) {
            try {
                app(MoneyPayer::class)->answer($this->owner, 'company', 'companyb', $answer, 10.0);
                $this->fail('An answer for trips after the list started was kept.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('answer', $e->errors());
            }
        }

        $this->assertSame(1, LimoStartCleanAnswer::query()->count());
        $this->assertSame(1, LimoPayout::query()->count());
        $this->assertSame(30.0, $this->waitingRow('company:companyb')['amount'] ?? null);

        // The list offers Start clean only for the name that still has something to answer.
        Livewire::test(MoneyToPay::class)
            ->assertSee('Company B')
            ->assertSee('Company C')
            ->assertSeeHtml('start-clean?who=company%3Acompanyc')
            ->assertDontSeeHtml('start-clean?who=company%3Acompanyb');
    }

    public function test_an_answer_speaks_only_for_the_trips_from_before_the_list_started(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $old = $this->driverTrip('2026-12-02 09:00:00', 20);
        Livewire::withQueryParams(['who' => 'company:companya'])->test(MoneyStartClean::class)->set('answer', 'all_paid')->call('save')->assertHasNoErrors();

        // Three days on, the driver who is not answered yet has driven again.
        Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00'));
        $new = $this->driverTrip('2026-12-21 09:00:00', 30);
        $who = 'driver:' . $this->driver->id;

        // (The test tool keeps the last "who" until told otherwise.)
        Livewire::withQueryParams([])->test(MoneyStartClean::class)
            ->assertSet('current', $who)
            ->assertSet('seen', 20000)
            ->assertSee('The system says we owe 20.00 BD for 1 trip.')
            ->assertSee('Another 30.00 BD is for trips after the list started.')
            // No more can be "still waiting" than the old trips are worth.
            ->set('answer', 'still_waiting')
            ->set('stillWaiting', '25')
            ->call('save')
            ->assertHasErrors(['stillWaiting'])
            ->set('answer', 'all_paid')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Start clean is finished.');

        $answer = LimoStartCleanAnswer::query()->where('payee_kind', 'driver')->sole();
        $this->assertSame(20.0, $answer->system_amount);
        $this->assertSame(1, $answer->system_trips);

        $payout = LimoPayout::query()->findOrFail($answer->payout_id);
        $this->assertSame(20.0, $payout->amount);
        $this->assertSame([$old->id], $payout->trips()->pluck('leg_id')->all());

        // The later trip is still owed in full, here and on Driver payments.
        $row = $this->waitingRow($who);
        $this->assertSame(30.0, $row['amount'] ?? null);
        $this->assertSame(['t' . $new->id], array_column($row['lines'] ?? [], 'id'));
        $this->assertSame(30.0, app(DriverBalances::class)->of($this->driver->id)['owed'] ?? null);
    }

    public function test_an_answer_is_kept_only_for_the_amount_that_was_on_screen(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);

        $page = Livewire::test(MoneyStartClean::class)
            ->assertSet('seen', 65000)
            ->set('answer', 'all_paid');

        // Meanwhile the cost of a second old trip is typed for the same company.
        $this->companyTrip('2026-12-02 09:00:00', 'Company A', 40);

        $page->call('save')->assertHasErrors(['answer'])->assertSee('The list now shows 105.00 BD for this name.');
        $this->assertSame(0, LimoStartCleanAnswer::query()->count());
        $this->assertSame(0, LimoPayout::query()->count());

        // Seen now: the second press keeps the answer for the amount on screen.
        $page->call('save')->assertHasNoErrors();
        $this->assertSame(105.0, LimoPayout::query()->sole()->amount);
    }

    public function test_only_the_owner_sets_an_answer_aside(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);

        // The accountant gives the first answer, like the owner.
        $this->actingAs($this->accountant);
        Livewire::test(MoneyStartClean::class)->set('answer', 'still_waiting')->set('stillWaiting', '25')->call('save')->assertHasNoErrors();
        $answer = LimoStartCleanAnswer::query()->sole();
        $this->assertSame($this->accountant->id, $answer->answered_by_user_id);
        $this->assertSame(25.0, $this->waitingRow('company:companya')['amount'] ?? null);

        // Taking it back cancels the row it wrote, and cancelling is the owner's.
        Livewire::withQueryParams(['who' => 'company:companya'])->test(MoneyStartClean::class)
            ->assertOk()
            ->assertSet('current', '')
            ->assertSee('Only the owner can set this answer aside and answer again.')
            ->assertDontSeeHtml('data-answer-again')
            ->assertDontSeeHtml('data-redo')
            ->call('answerAgain', $answer->id)
            ->assertForbidden();

        // A second answer does not get in past the page either.
        try {
            app(MoneyPayer::class)->answer($this->accountant, 'company', 'companya', 'all_paid');
            $this->fail('A second answer replaced the first without the owner.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Only the owner', $e->errors()['answer'][0] ?? '');
        }

        $this->assertNull($answer->refresh()->withdrawn_at);
        $this->assertSame(1, LimoStartCleanAnswer::query()->count());
        $this->assertFalse(LimoPayout::query()->sole()->isCancelled());
        $this->assertSame(25.0, $this->waitingRow('company:companya')['amount'] ?? null);

        $this->actingAs($this->owner);
        Livewire::withQueryParams(['who' => 'company:companya'])->test(MoneyStartClean::class)
            ->assertSeeHtml('data-answer-again')
            ->assertSeeHtml('data-redo')
            ->call('answerAgain', $answer->id)
            ->assertHasNoErrors();
        $this->assertNotNull($answer->refresh()->withdrawn_at);
        $this->assertTrue(LimoPayout::query()->sole()->isCancelled());
        $this->assertSame(65.0, $this->waitingRow('company:companya')['amount'] ?? null);
    }

    /**
     * The day the list started is set once. If setting the first answer aside
     * moved it, every trip driven since could be closed by an answer, with no
     * proof.
     */
    public function test_setting_an_answer_aside_does_not_move_the_day_the_list_started(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        Livewire::test(MoneyStartClean::class)->set('answer', 'all_paid')->call('save')->assertHasNoErrors();
        $started = StartClean::startedAt();
        $this->assertNotNull($started);

        // Three days on: trips driven after the list started, by a name never answered and by the first one.
        Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00'));
        $this->companyTrip('2026-12-21 09:00:00', 'Company B', 30);
        $this->companyTrip('2026-12-21 10:00:00', 'Company A', 40);

        // The owner sets the first answer, the only one, aside.
        Livewire::withQueryParams([])->test(MoneyStartClean::class)
            ->call('answerAgain', LimoStartCleanAnswer::query()->sole()->id)
            ->assertHasNoErrors();
        $this->assertNotNull(StartClean::startedAt());
        $this->assertTrue($started->equalTo(StartClean::startedAt()));

        // Only the old trip is asked about again; the trips driven since are not.
        $pending = app(StartClean::class)->state()['pending'];
        $this->assertSame(['company:companya'], array_column($pending, 'id'));
        $this->assertSame(65.0, StartClean::before($pending[0], StartClean::startedAt())['amount'] ?? null);
        try {
            app(MoneyPayer::class)->answer($this->accountant, 'company', 'companyb', 'all_paid');
            $this->fail('A trip driven after the list started was closed by an answer.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('answer', $e->errors());
        }

        Livewire::withQueryParams([])->test(MoneyStartClean::class)
            ->assertSet('current', 'company:companya')
            ->assertSet('seen', 65000)
            ->assertSee('Another 40.00 BD is for trips after the list started.')
            ->set('answer', 'all_paid')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(40.0, $this->waitingRow('company:companya')['amount'] ?? null);
        $this->assertSame(30.0, $this->waitingRow('company:companyb')['amount'] ?? null);

        // The other door: cancelling the "before the list started" row sets its answer aside too.
        $row = LimoPayout::query()->whereNull('cancelled_at')->sole();
        Livewire::test(MoneyToPay::class)->call('openCancel', $row->id)->set('cancelReason', 'Answered by mistake')->call('confirmCancel')->assertHasNoErrors();
        $this->assertSame(0, LimoStartCleanAnswer::query()->whereNull('withdrawn_at')->count());
        $this->assertTrue($started->equalTo(StartClean::startedAt()));
        $this->assertSame(['company:companya'], array_column(app(StartClean::class)->state()['pending'], 'id'));
        $this->assertSame(30.0, $this->waitingRow('company:companyb')['amount'] ?? null);
    }

    public function test_still_waiting_names_the_old_trips_it_covers_so_they_stay_paid(): void
    {
        $first = $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $this->companyTrip('2026-12-02 09:00:00', 'Company A', 40);
        $this->companyTrip('2026-12-03 09:00:00', 'Company A', 90);

        Livewire::test(MoneyStartClean::class)->set('answer', 'still_waiting')->set('stillWaiting', '100')->call('save')->assertHasNoErrors();

        // 95 was handed over before: it covers the oldest trip in full, and that trip is named.
        $payout = LimoPayout::query()->sole();
        $this->assertSame(95.0, $payout->amount);
        $this->assertSame([$first->id], $payout->trips()->pluck('leg_id')->all());

        // The company on that trip is corrected afterwards: it is not owed again, and the rest is unchanged.
        $first->forceFill(['outside_company' => 'Company B'])->saveQuietly();
        $this->assertNull($this->waitingRow('company:companyb'));
        $row = $this->waitingRow('company:companya');
        $this->assertSame(100.0, $row['amount'] ?? null);
        $this->assertSame([10.0, 90.0], array_column($row['lines'] ?? [], 'amount'));
    }

    // ── A name changed on a trip after it was paid ──────────────────────────

    public function test_a_company_trip_already_paid_is_not_owed_again_when_the_company_on_it_is_changed(): void
    {
        $paid = $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $open = $this->companyTrip('2026-12-02 09:00:00', 'Company A', 40);

        $this->payPage('company:companya')->set('ticked.t' . $open->id, false)->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();
        $payout = LimoPayout::query()->sole();
        $this->assertSame(65.0, $payout->amount);

        // The company on the paid trip is corrected afterwards.
        $paid->forceFill(['outside_company' => 'Company B'])->saveQuietly();

        // Not owed a second time under the new name, and the other trip is still owed in full.
        $this->assertNull($this->waitingRow('company:companyb'));
        $this->assertNull(app(MoneyOwed::class)->find('company', 'companyb'));
        $row = $this->waitingRow('company:companya');
        $this->assertSame(40.0, $row['amount'] ?? null);
        $this->assertSame(['t' . $open->id], array_column($row['lines'] ?? [], 'id'));
        $this->assertFalse($row['lines'][0]['part'] ?? true);

        // Asked straight of the saving: there is nothing to pay under the new name.
        Storage::disk(LimoPayout::PROOF_DISK)->put(LimoPayout::PROOF_FOLDER . '/again.jpg', 'x');
        try {
            app(MoneyPayer::class)->pay($this->owner, 'company', 'companyb', ['t' . $paid->id], 65000, [
                'method' => LimoPayout::METHODS[0], 'paid_on' => '2026-12-19',
                'proof_path' => LimoPayout::PROOF_FOLDER . '/again.jpg', 'proof_name' => 'again.jpg', 'proof_mime' => 'image/jpeg',
            ]);
            $this->fail('A trip already paid was paid a second time.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ticked', $e->errors());
        }
        $this->assertSame(1, LimoPayout::query()->count());

        // One standing payment for a company trip, whatever name it carries.
        $this->assertSame(LimoPayoutTrip::activeKey('company', 'companya', $paid->id), LimoPayoutTrip::activeKey('company', 'companyb', $paid->id));

        // The wrong payment is cancelled: only then is the trip owed again, to the name it carries now.
        Livewire::test(MoneyToPay::class)->call('openCancel', $payout->id)->set('cancelReason', 'Paid to the wrong company')->call('confirmCancel')->assertHasNoErrors();
        $this->assertSame(65.0, $this->waitingRow('company:companyb')['amount'] ?? null);
        $this->assertSame(40.0, $this->waitingRow('company:companya')['amount'] ?? null);
    }

    public function test_a_commission_paid_here_stays_paid_when_the_person_on_the_trip_is_changed(): void
    {
        $first = LimoAgent::query()->create(['name' => 'Agent One']);
        $second = LimoAgent::query()->create(['name' => 'Agent Two']);
        $leg = $this->agentTrip('2026-12-01 09:00:00', $first, 5);

        $this->payPage('agent:' . $first->id)->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();
        $payout = LimoPayout::query()->sole();

        // The person who brought the job is taken off the trip, then another is put on it.
        foreach ([null, $second->id] as $agentId) {
            $leg->forceFill(['agent_id' => $agentId])->saveQuietly();

            // Not undone on the Commissions page: the payment still stands.
            Livewire::test(Commissions::class)->call('undoPaid', $leg->id)->assertSee($payout->reference);
            $this->assertNotNull($leg->refresh()->agent_paid_at);
        }
        $this->assertNull($this->waitingRow('agent:' . $second->id));

        // Cancelled here, the trip is owed again, to the person it names now.
        Livewire::test(MoneyToPay::class)->call('openCancel', $payout->id)->set('cancelReason', 'Wrong person')->call('confirmCancel')->assertHasNoErrors();
        $this->assertNull($leg->refresh()->agent_paid_at);
        $this->assertSame(5.0, $this->waitingRow('agent:' . $second->id)['amount'] ?? null);
        $this->assertNull($this->waitingRow('agent:' . $first->id));
        $this->assertSame(0.0, LimoExpense::query()->sole()->amount);
    }

    // ── Two people saving at once ───────────────────────────────────────────

    public function test_a_saving_stopped_by_a_busy_database_is_run_again_and_then_said_plainly(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $busy = static fn (): QueryException => new QueryException('sqlite', 'insert into "limo_payouts"', [], new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked'));

        // Stopped twice, let through the third time: saved once, and nobody is shown an error.
        $stops = 2;
        LimoPayout::creating(static function () use (&$stops, $busy): void {
            if ($stops > 0) {
                $stops--;

                throw $busy();
            }
        });
        $this->payPage('company:companya')->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();
        $this->assertSame(0, $stops);
        $this->assertSame(1, LimoPayout::query()->count());
        $this->assertNull($this->waitingRow('company:companya'));

        // Still stopped after three tries: said on the page, nothing saved, no error page.
        $this->companyTrip('2026-12-02 09:00:00', 'Company B', 40);
        $stops = 99;
        $this->payPage('company:companyb')->call('attachProof', $this->proof('b.jpg'))->call('save')
            ->assertOk()
            ->assertHasErrors(['ticked'])
            ->assertNoRedirect()
            ->assertSee('Someone else is saving for this name right now.');
        $this->assertSame(96, $stops);
        $this->assertSame(1, LimoPayout::query()->count());
        $this->assertSame(40.0, $this->waitingRow('company:companyb')['amount'] ?? null);

        // The same on Start clean.
        Livewire::withQueryParams(['who' => 'company:companyb'])->test(MoneyStartClean::class)
            ->set('answer', 'all_paid')
            ->call('save')
            ->assertOk()
            ->assertHasErrors(['answer'])
            ->assertSee('Someone else is saving for this name right now.');
        $this->assertSame(93, $stops);
        $this->assertSame(0, LimoStartCleanAnswer::query()->count());
        $this->assertSame(1, LimoPayout::query()->count());
    }

    public function test_a_cancel_on_driver_payments_stopped_by_a_busy_database_cancels_nothing_and_can_be_pressed_again(): void
    {
        $this->driverTrip('2026-12-01 09:00:00', 20);
        $who = 'driver:' . $this->driver->id;
        $this->payPage($who)->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();
        $payout = LimoPayout::query()->sole();
        $payment = LimoDriverPayment::query()->sole();

        // The row on this page cannot be reached while its payment is being cancelled on the other.
        $stops = 99;
        LimoPayout::updating(static function () use (&$stops): void {
            if ($stops > 0) {
                $stops--;

                throw new QueryException('sqlite', 'update "limo_payouts"', [], new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked'));
            }
        });

        $page = Livewire::test(DriverPayments::class)
            ->call('openCancel', $payment->id)
            ->set('cancelReason', 'Bank sent it back')
            ->call('confirmCancel')
            ->assertOk()
            ->assertHasErrors(['cancelReason'])
            ->assertSee('Someone else is saving for this name right now.');

        // Tried three times, and neither page moved: the payment stands on both and the trip stays paid.
        $this->assertSame(96, $stops);
        $this->assertFalse($payment->refresh()->isCancelled());
        $this->assertFalse($payout->refresh()->isCancelled());
        $this->assertNull($this->waitingRow($who));

        // The same press a moment later cancels both.
        $stops = 0;
        $page->call('confirmCancel')->assertHasNoErrors();
        $this->assertTrue($payment->refresh()->isCancelled());
        $this->assertSame('Bank sent it back', $payment->cancel_reason);
        $this->assertTrue($payout->refresh()->isCancelled());
        $this->assertSame(20.0, $this->waitingRow($who)['amount'] ?? null);
    }

    // ── Who may open it ─────────────────────────────────────────────────────

    public function test_only_the_owner_and_the_accountant_open_the_pages_and_use_each_action(): void
    {
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $this->agentTrip('2026-12-01 09:00:00', $agent, 5);
        $token = $this->proof();
        $this->payPage('agent:' . $agent->id)->call('attachProof', $this->proof('agent.jpg'))->call('save')->assertHasNoErrors();
        $payout = LimoPayout::query()->sole();

        // Granting the whole app does not open it, and neither does being an administrator.
        $this->grantEveryone('limousine.booking', 'limousine.driver', 'limousine.expense', LimoPayout::MODEL_KEY);
        $admin = User::factory()->create(['name' => 'Admin One', 'is_admin' => true]);

        foreach ([$this->staff, $admin] as $user) {
            $this->actingAs($user);

            $this->get('/app/limousine/money_to_pay')->assertForbidden();
            $this->get('/app/limousine/money_to_pay/pay?who=company:companya')->assertForbidden();
            $this->get('/app/limousine/money_to_pay/start-clean')->assertForbidden();
            $this->post('/app/limousine/money_to_pay/proof', ['file' => UploadedFile::fake()->image('x.jpg')])->assertForbidden();
            $this->get('/app/limousine/money_to_pay/payment/' . $payout->id . '/proof')->assertForbidden();

            Livewire::test(MoneyToPay::class)->assertForbidden();
            Livewire::withQueryParams(['who' => 'company:companya'])->test(MoneyPay::class)->assertForbidden();
            Livewire::test(MoneyStartClean::class)->assertForbidden();
        }

        // A page opened while allowed stops answering the moment the person is not:
        // every action checks again, not only the opening of the page.
        $answer = LimoStartCleanAnswer::query()->create(['payee_kind' => 'company', 'company_key' => 'companya', 'payee_name' => 'Company A', 'answer' => 'not_sure']);

        $refused = function (string $component, array $query, array $call) use ($admin): void {
            foreach ([$this->staff, $admin] as $user) {
                $this->actingAs($this->owner);
                $page = Livewire::withQueryParams($query)->test($component)->assertOk();

                $this->actingAs($user);
                $page->call(...$call)->assertForbidden();
            }
        };

        foreach ([
            ['setShow', 'driver'], ['setTab', 'paid'], ['showTrips', 'company:companya'], ['closeTrips'],
            ['showPayout', $payout->id], ['closePayout'], ['openCancel', $payout->id], ['closeCancel'], ['confirmCancel'],
        ] as $call) {
            $refused(MoneyToPay::class, [], $call);
        }
        foreach ([['attachProof', $token], ['removeProof'], ['save']] as $call) {
            $refused(MoneyPay::class, ['who' => 'company:companya'], $call);
        }
        foreach ([['save'], ['answerAgain', $answer->id], ['everyName']] as $call) {
            $refused(MoneyStartClean::class, [], $call);
        }

        $this->assertSame(1, LimoPayout::query()->count());
        $this->assertFalse($payout->refresh()->isCancelled());
        $this->assertNull($answer->refresh()->withdrawn_at);
        $this->assertSame(65.0, $this->waitingRow('company:companya')['amount'] ?? null);

        // The accountant works the page like the owner.
        $this->actingAs($this->accountant);
        $this->get('/app/limousine/money_to_pay')->assertOk()->assertSee('Money to pay');
        $this->get('/app/limousine/money_to_pay/pay?who=company:companya')->assertOk();
        $this->get('/app/limousine/money_to_pay/start-clean')->assertOk();
        $this->get('/app/limousine/money_to_pay/payment/' . $payout->id . '/proof')->assertOk();
    }

    public function test_a_person_whose_right_is_taken_away_with_a_page_open_can_no_longer_change_anything(): void
    {
        // The page itself refuses to draw for such a person, so the answer is
        // "forbidden" either way. What matters here is that nothing was
        // written first: each action checks before it does anything.
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $this->companyTrip('2026-12-02 09:00:00', 'Company B', 40);
        $files = static fn (): array => Storage::disk(LimoPayout::PROOF_DISK)->allFiles(LimoPayout::PROOF_FOLDER);
        $allow = function (bool $allowed): void {
            $this->accountant->forceFill(['is_accountant' => $allowed])->save();
        };

        // Save payment, with everything ready: trips ticked, proof added.
        $this->actingAs($this->accountant);
        $page = $this->payPage('company:companya')->call('attachProof', $this->proof())->assertHasNoErrors();
        $allow(false);
        $page->call('save')->assertForbidden();
        $this->assertSame(0, LimoPayout::query()->count());
        $this->assertSame(65.0, $this->waitingRow('company:companya')['amount'] ?? null);

        // The proof on the page is not taken off, and not swapped for another.
        $allow(true);
        $kept = $this->proof('kept.jpg');
        $other = $this->proof('other.jpg');
        $before = $files();
        $this->assertCount(3, $before);
        foreach ([['removeProof'], ['attachProof', $other]] as $call) {
            $allow(true);
            $page = $this->payPage('company:companya')->call('attachProof', $kept)->assertHasNoErrors();
            $allow(false);
            $page->call(...$call)->assertForbidden();
            $this->assertSame($before, $files());
        }

        // Start clean: an answer chosen and ready to keep.
        $allow(true);
        $page = Livewire::test(MoneyStartClean::class)->set('answer', LimoStartCleanAnswer::ALL_PAID)->assertHasNoErrors();
        $allow(false);
        $page->call('save')->assertForbidden();
        $this->assertSame(0, LimoStartCleanAnswer::query()->count());
        $this->assertSame(0, LimoPayout::query()->count());

        // An answer already given is not taken back.
        $allow(true);
        Livewire::test(MoneyStartClean::class)->set('answer', LimoStartCleanAnswer::ALL_PAID)->call('save')->assertHasNoErrors();
        $answer = LimoStartCleanAnswer::query()->sole();
        $page = Livewire::test(MoneyStartClean::class)->assertOk();
        $allow(false);
        $page->call('answerAgain', $answer->id)->assertForbidden();
        $this->assertNull($answer->refresh()->withdrawn_at);
        $this->assertFalse(LimoPayout::query()->sole()->isCancelled());

        // The owner, with the cancel box open and the reason typed.
        $this->actingAs($this->owner);
        $this->payPage('company:companyb')->call('attachProof', $this->proof('b.jpg'))->call('save')->assertHasNoErrors();
        $payment = LimoPayout::query()->where('company_key', 'companyb')->sole();
        $page = Livewire::test(MoneyToPay::class)->call('openCancel', $payment->id)->set('cancelReason', 'Sent to the wrong company')->assertHasNoErrors();
        $this->owner->forceFill(['is_super_admin' => false])->save();
        $page->call('confirmCancel')->assertForbidden();
        $this->assertFalse($payment->refresh()->isCancelled());
        $this->assertNull($this->waitingRow('company:companyb'));
    }

    public function test_the_tab_shows_for_the_owner_and_the_accountant_only_beside_petty_cash(): void
    {
        $module = IrModule::query()->where('name', 'limousine')->firstOrFail();
        $menu = app(ModuleMenu::class);
        $this->grantEveryone('limousine.petty_cash', 'limousine.expense', LimoPayout::MODEL_KEY);
        $admin = User::factory()->create(['is_admin' => true]);

        $labels = array_column($menu->items($module, $this->owner), 'label');
        $this->assertContains('Money to pay', $labels);
        // Right beside Petty Cash.
        $this->assertSame(array_search('Petty Cash', $labels, true), array_search('Money to pay', $labels, true) + 1);

        $item = collect($menu->items($module, $this->accountant))->firstWhere('model', LimoPayout::MODEL_KEY);
        $this->assertNotNull($item);
        $this->assertSame(url('/app/limousine/money_to_pay'), $item['url']);

        foreach ([$this->staff, $admin] as $user) {
            $this->assertNotContains('Money to pay', array_column($menu->items($module, $user), 'label'));
        }

        // A plain download of the payments answers to the same rule, and a cancelled row says so.
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);
        $this->actingAs($this->owner);
        $this->payPage('company:companya')->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();
        app(\Modules\Limousine\Services\MoneyPayer::class)->cancel($this->owner, LimoPayout::query()->sole(), 'Sent to the wrong company');

        $csv = $this->get('/app/export/' . LimoPayout::MODEL_KEY . '/csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('PAY/00001', $csv);
        $this->assertStringContainsString('Sent to the wrong company', $csv);
        foreach ([$this->staff, $admin] as $user) {
            $this->actingAs($user);
            $this->get('/app/export/' . LimoPayout::MODEL_KEY . '/csv')->assertForbidden();
        }

        // Read only through the engine: nothing there may add, change or delete a payment.
        $access = app(AccessControl::class);
        $this->assertTrue($access->allows($this->owner, LimoPayout::MODEL_KEY, Permission::Read));
        foreach ([Permission::Write, Permission::Create, Permission::Unlink] as $permission) {
            $this->assertFalse($access->allows($this->owner, LimoPayout::MODEL_KEY, $permission));
        }
    }

    public function test_the_proof_is_private_and_takes_photos_and_pdfs_only(): void
    {
        $this->companyTrip('2026-12-01 09:00:00', 'Company A', 65);

        $this->postJson('/app/limousine/money_to_pay/proof', ['file' => UploadedFile::fake()->create('page.html', 10, 'text/html')])->assertStatus(422);
        $this->postJson('/app/limousine/money_to_pay/proof', ['file' => UploadedFile::fake()->create('picture.svg', 10, 'image/svg+xml')])->assertStatus(422);
        $this->postJson('/app/limousine/money_to_pay/proof', [])->assertStatus(422);

        $token = (string) $this->post('/app/limousine/money_to_pay/proof', ['file' => UploadedFile::fake()->create('bank.pdf', 40, 'application/pdf')])->assertOk()->json('token');

        $page = $this->payPage('company:companya')->call('attachProof', $token)->assertHasNoErrors()->assertSee('bank.pdf');

        // Replaced before saving: the first file belongs to no payment and is not kept.
        $files = Storage::disk(LimoPayout::PROOF_DISK)->allFiles(LimoPayout::PROOF_FOLDER);
        $this->assertCount(1, $files);
        $page->call('attachProof', $this->proof('photo.jpg'))->assertSee('photo.jpg');
        $after = Storage::disk(LimoPayout::PROOF_DISK)->allFiles(LimoPayout::PROOF_FOLDER);
        $this->assertCount(1, $after);
        $this->assertNotSame($files, $after);

        $page->call('save')->assertHasNoErrors();
        $payout = LimoPayout::query()->sole();
        $this->assertSame($after[0], $payout->proof_path);

        // Not on the public disk, and served only behind the page's own check.
        Storage::disk('public')->assertMissing((string) $payout->proof_path);
        $this->get('/app/limousine/money_to_pay/payment/' . $payout->id . '/proof')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/app/limousine/money_to_pay/payment/999999/proof')->assertNotFound();

        auth()->logout();
        $this->get('/app/limousine/money_to_pay/payment/' . $payout->id . '/proof')->assertRedirect();
    }

    // ── Sections, and the buttons on Home ───────────────────────────────────

    public function test_the_sections_narrow_both_tabs_and_each_shows_its_own_figure(): void
    {
        $agent = LimoAgent::query()->create(['name' => 'Agent One']);

        $this->driverTrip('2026-12-10 09:00:00', 20);
        $this->driverTrip('2026-12-12 09:00:00', 30);
        $this->companyTrip('2026-12-05 09:00:00', 'Company A', 65);
        $this->companyTrip('2026-12-06 09:00:00', 'Company B', 40);
        $this->agentTrip('2026-12-17 09:00:00', $agent, 5);

        // One company is paid, so "Payments made" has one payment, in Companies.
        $this->payPage('company:companya')->call('attachProof', $this->proof())->call('save')->assertHasNoErrors();

        $page = Livewire::test(MoneyToPay::class)
            ->assertOk()
            // The sections carry the desk's words, in the owner's order.
            ->assertSeeInOrder(['data-chip="all"', 'data-chip="agent"', 'data-chip="driver"', 'data-chip="company"'], false)
            ->assertSee('Commissions')
            ->assertDontSee('Brought jobs')
            ->assertViewHas('counts', ['all' => 3, 'driver' => 1, 'company' => 1, 'agent' => 1])
            // All sections together: no line for one section.
            ->assertDontSeeHtml('data-section-total');

        $page->call('setShow', 'driver')
            ->assertSee('Drivers: 50.00 BD waiting')
            ->assertSee('Driver One')
            ->assertDontSee('Company B')
            // The headline stays the whole figure.
            ->assertSee('95.00 BD');

        $page->call('setShow', 'agent')
            ->assertSee('Commissions: 5.00 BD waiting')
            ->assertSee('Agent One')
            ->assertDontSee('Driver One');

        // "Payments made" keeps the chosen section, and counts payments instead of names.
        $page->call('setTab', 'paid')
            ->assertSeeHtml('data-kind-chips')
            ->assertViewHas('counts', ['all' => 1, 'driver' => 0, 'company' => 1, 'agent' => 0])
            ->assertDontSee('PAY/00001')
            ->assertSee('No payments in this section yet.')
            ->call('setShow', 'company')
            ->assertSee('PAY/00001')
            ->assertSee('Company A')
            ->call('setShow', 'all')
            ->assertSee('PAY/00001');

        // A section with nobody waiting says so, without calling the whole list empty.
        $this->payPage('agent:' . $agent->id)->call('attachProof', $this->proof('agent.jpg'))->call('save')->assertHasNoErrors();
        Livewire::test(MoneyToPay::class)
            ->call('setShow', 'agent')
            ->assertSee('Nobody in this section is waiting for money.')
            ->assertDontSeeHtml('data-section-total')
            ->call('setTab', 'paid')
            ->assertSee('PAY/00002')
            ->assertDontSee('PAY/00001');

        // A name of a section that does not exist is read as "All".
        Livewire::test(MoneyToPay::class)->call('setShow', 'others')->assertSet('show', 'all');
    }

    public function test_choosing_a_section_goes_back_to_the_first_page_of_payments(): void
    {
        Livewire::test(MoneyToPay::class)
            ->call('setTab', 'paid')
            ->call('gotoPage', 2)
            ->assertSet('paginators.page', 2)
            ->call('setShow', 'company')
            ->assertSet('paginators.page', 1);
    }

    public function test_home_has_a_button_to_money_to_pay_and_to_petty_cash_only_for_who_may_open_each(): void
    {
        $moneyTile = 'data-tile="/app/limousine/money_to_pay"';
        $pettyTile = 'data-tile="/app/limousine/petty_cash"';
        $admin = User::factory()->create(['is_admin' => true]);

        // The owner opens both, and they come first.
        $this->actingAs($this->owner);
        Livewire::test(Dashboard::class)
            ->assertOk()
            ->assertSeeInOrder([$moneyTile, $pettyTile, 'data-tile="/fares"'], false)
            ->assertSee('Who we have to pay')
            ->assertSee('Cash with drivers');

        // An administrator who is not the accountant: Petty Cash, not Money to pay.
        $this->actingAs($admin);
        Livewire::test(Dashboard::class)->assertOk()->assertSeeHtml($pettyTile)->assertDontSeeHtml($moneyTile);

        // The accountant with nothing else given: Money to pay alone, and the block shows for it.
        $this->actingAs($this->accountant);
        Livewire::test(Dashboard::class)
            ->assertOk()
            ->assertSeeHtml('data-owner-tiles')
            ->assertSeeHtml($moneyTile)
            ->assertDontSeeHtml($pettyTile)
            ->assertDontSeeHtml('data-tile="/fares"');

        // Somebody with neither page: no button, and no empty block.
        $this->actingAs($this->staff);
        Livewire::test(Dashboard::class)->assertOk()->assertDontSeeHtml('data-owner-tiles');

        // Petty Cash given to the desk: its button follows, Money to pay does not.
        $this->grantEveryone('limousine.petty_cash');
        Livewire::test(Dashboard::class)->assertOk()->assertSeeHtml($pettyTile)->assertDontSeeHtml($moneyTile);
        $this->actingAs($this->accountant);
        Livewire::test(Dashboard::class)->assertOk()->assertSeeInOrder([$moneyTile, $pettyTile], false);

        // Every button leads to a page that opens for that person.
        $this->get('/app/limousine/money_to_pay')->assertOk();
        $this->get('/app/limousine/petty_cash')->assertOk();

        // In a business with no limousine desk the buttons are not there at all.
        Setting::set('company.business_type', 'cafe');
        app(SettingManager::class)->flush();
        $this->actingAs($this->owner);
        Livewire::test(Dashboard::class)->assertOk()->assertDontSeeHtml($moneyTile)->assertDontSeeHtml($pettyTile);
    }
}
