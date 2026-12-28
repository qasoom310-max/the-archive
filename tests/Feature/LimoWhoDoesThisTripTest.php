<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\ActivityLog;
use App\Models\Auth\ModelAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Livewire\TripCrewPanel;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoOutsideCompany;
use Modules\Limousine\Services\TripAdditions;
use Modules\Limousine\Services\TripCrew;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * "Who does this trip?" (the owner, 2026-12-19): the Assign car & driver box
 * asks it first, then asks what we pay ONCE per name (the other company, the
 * driver paid for the trip), and never saves that question unanswered.
 *
 * One section per rule the owner agreed:
 *   the three choices · must answer · one amount for their car and their
 *   driver · the amount starts empty · saving is all or nothing · leaving
 *   another company's car asks first and is written down · a closed trip's
 *   money stays open to the owner and the Accountant alone · the list of
 *   companies comes from the names already typed · old trips are untouched.
 *
 * Every name and figure here is invented.
 */
final class LimoWhoDoesThisTripTest extends TestCase
{
    use DatabaseMigrations;

    private const LIST_MIGRATION = 'Modules/Limousine/database/migrations/2026_12_19_950102_list_outside_companies_from_typed_names.php';

    private User $desk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutDefer();
        Mail::fake();
        app(ModuleManager::class)->install('rental');
        app(ModuleManager::class)->install('limousine');
        // A module's routes load at boot, before this test installed it.
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));

        // Operations: may do everything on the screen, but is neither the
        // owner nor the Accountant.
        $this->desk = User::factory()->create(['name' => 'Desk One', 'is_admin' => true]);
        $this->actingAs($this->desk);
    }

    // ── Who and what the tests work on ─────────────────────────────────

    /** @param  array<string, mixed>  $attributes */
    private function trip(array $attributes = [], string $reference = '50001'): LimoLeg
    {
        $customer = LimoCustomer::query()->firstOrCreate(['name' => 'Customer One'], ['phone' => '30000001']);
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'status' => LimoBooking::STATUS_QUEUE]);
        $leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $booking->id, 'sequence' => 0,
            'reference' => $reference,
            'status' => LimoLeg::STATUS_QUEUE, 'start_at' => now()->addDay(),
            'from_location' => 'Hotel One', 'to_location' => 'Airport', 'rate' => 30, 'net_amount' => 30,
            ...$attributes,
        ]);

        return $leg->fresh() ?? $leg;
    }

    /**
     * A trip completed three days ago: closed to everyone but the owner and
     * the Accountant.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function closedTrip(array $attributes = [], string $reference = '50001'): LimoLeg
    {
        $leg = $this->trip(['status' => LimoLeg::STATUS_COMPLETED, 'start_at' => now()->subDays(4), ...$attributes], $reference);
        $leg->forceFill(['completed_at' => now()->subDays(3)])->saveQuietly();
        LimoBooking::query()->whereKey($leg->legable_id)->update(['status' => LimoBooking::STATUS_COMPLETED]);

        return $leg->fresh() ?? $leg;
    }

    private function car(string $name = 'Car One'): Vehicle
    {
        return Vehicle::query()->create(['name' => $name, 'plate_no' => '10001', 'active' => true]);
    }

    /** A driver the drivers list has as paid per trip, with a usual amount. */
    private function perTripDriver(?float $usual = 15.0, string $name = 'Driver One'): LimoDriver
    {
        return LimoDriver::query()->create([
            'name' => $name, 'active' => true,
            'pay_type' => LimoDriver::PAY_TYPE_COMMISSION, 'commission_amount' => $usual,
        ]);
    }

    /** A driver on a salary. */
    private function salariedDriver(string $name = 'Driver Two'): LimoDriver
    {
        return LimoDriver::query()->create(['name' => $name, 'active' => true, 'pay_type' => LimoDriver::PAY_TYPE_COMPANY]);
    }

    private function owner(): User
    {
        $user = User::factory()->create(['name' => 'Owner One', 'is_admin' => true]);
        $user->forceFill(['is_super_admin' => true])->save();

        return $user;
    }

    /** The Accountant: an ordinary staff account with the app granted, and the role. */
    private function accountant(): User
    {
        $this->grantEveryone('limousine.booking');
        $user = User::factory()->create(['name' => 'Accountant One']);
        $user->forceFill(['is_accountant' => true])->save();

        return $user;
    }

    /** The box as the Bookings list opens it. */
    private function box(LimoLeg $leg): Testable
    {
        return Livewire::test(Bookings::class)->call('openAssign', $leg->id);
    }

    /** The box as the Car & driver box on the booking page opens it: it says what happened in `notice`. */
    private function panel(LimoLeg $leg): Testable
    {
        return Livewire::test(TripCrewPanel::class, ['booking' => (int) $leg->legable_id]);
    }

    /** The dialog's own HTML (the panel draws it last). */
    private function dialog(Testable $panel): string
    {
        $html = $panel->html();
        $at = strpos($html, 'data-assign-box');
        $this->assertNotFalse($at, 'The dialog is not open.');

        return substr($html, $at);
    }

    /** Put a trip in another company's car through the box, as the office does. */
    private function putInAnotherCompanysCar(LimoLeg $leg, string $company = 'Company A', string $cost = '40', ?LimoDriver $driver = null, string $drives = 'theirs'): LimoLeg
    {
        $box = $this->box($leg)
            ->call('chooseWho', 'outside')
            ->call('addOutsideCompany', $company)
            ->set('assignOutsideCost', $cost)
            ->set('assignOutsideCar', 'Car, white, 1001');
        if ($driver !== null) {
            $box->set('assignDriver', (string) $driver->id)->set('assignTheirDriver', $drives);
        }
        $box->call('saveAssign')->assertHasNoErrors();

        return $leg->fresh() ?? $leg;
    }

    /** @return list<string> */
    private function tripLog(LimoLeg $leg): array
    {
        return array_values(ActivityLog::query()->where('subject', 'Trip ' . (string) $leg->reference)->orderBy('id')
            ->pluck('description')->map(static fn (mixed $line): string => (string) $line)->all());
    }

    /**
     * Everything stored on the trip except what we pay and the time it was
     * last saved.
     *
     * @return array<string, mixed>
     */
    private function allButTheMoney(LimoLeg $leg): array
    {
        return array_diff_key($leg->getAttributes(), array_flip([
            'outside_cost', 'outside_cost_answer', 'outside_company_id', 'driver_payment', 'driver_pay_answer', 'updated_at',
        ]));
    }

    // ── The three choices ──────────────────────────────────────────────

    public function test_the_box_first_asks_who_does_the_trip_with_three_choices(): void
    {
        $leg = $this->trip();

        $panel = $this->panel($leg)->call('openAssign', $leg->id)->assertSet('assignWho', 'own');
        $html = $this->dialog($panel);

        $this->assertStringContainsString('data-assign-box="assign"', $panel->html());
        $this->assertStringContainsString('Who does this trip?', $html);
        foreach (['own' => 'Our car, our driver', 'driver' => 'Our car, outside driver', 'outside' => 'Another company&#039;s car'] as $choice => $label) {
            $this->assertStringContainsString('data-who-choice="' . $choice . '"', $html);
            $this->assertStringContainsString($label, $html);
        }
        // Nothing is asked about money until somebody is paid for the trip.
        $this->assertStringNotContainsString('data-pay-question', $html);
    }

    /**
     * IT task #7: a trip already given a driver paid for it, reopened to put
     * another driver on it. The price question used to vanish (back to "Our
     * car, our driver"); it now shows again so a new price can be given.
     */
    public function test_changing_the_driver_shows_the_price_question_again(): void
    {
        $leg = $this->trip();
        $car = $this->car();
        $first = $this->perTripDriver(15.0);
        $second = $this->salariedDriver();

        $this->box($leg)
            ->set('assignCar', (string) $car->id)
            ->set('assignDriver', (string) $first->id)
            ->call('saveAssign')->assertHasNoErrors();
        $this->assertSame(15.0, (float) $leg->fresh()?->driver_payment);

        $box = $this->box($leg)->set('assignDriver', (string) $second->id);
        $this->assertStringContainsString('data-pay-question="driver"', $box->html());
        $this->assertStringContainsString('We pay Driver Two for this trip (BD)', $box->html());

        // A new price for him: he is paid for this trip.
        $box->set('assignDriverPay', '12')
            ->assertSet('assignWho', 'driver')
            ->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame($second->id, $leg->driver_id);
        $this->assertSame(12.0, (float) $leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->driver_pay_answer);
    }

    /** Only the car changed: the question shows too, with what is on the trip. */
    public function test_changing_the_car_shows_the_price_question_again(): void
    {
        $leg = $this->trip();
        $driver = $this->salariedDriver();
        $this->box($leg)
            ->set('assignCar', (string) $this->car()->id)
            ->set('assignDriver', (string) $driver->id)
            ->call('saveAssign')->assertHasNoErrors();

        $other = Vehicle::query()->create(['name' => 'Car Two', 'plate_no' => '10002', 'active' => true]);
        $box = $this->box($leg);
        $this->assertStringNotContainsString('data-pay-question', $box->html());

        $box->set('assignCar', (string) $other->id)
            ->assertSet('assignDriverAnswer', LimoLeg::PAY_NOTHING);
        $this->assertStringContainsString('data-pay-question="driver"', $box->html());

        // "Not agreed yet" in our car: he is paid for this trip, price to follow.
        $box->set('assignDriverAnswer', LimoLeg::PAY_NOT_AGREED)
            ->assertSet('assignWho', 'driver')
            ->call('saveAssign')->assertHasNoErrors();
        $this->assertSame(LimoLeg::PAY_NOT_AGREED, $leg->fresh()?->driver_pay_answer);
        $this->assertSame($other->id, $leg->fresh()?->car_id);
    }

    public function test_our_car_and_our_driver_is_saved_as_before_with_nothing_asked(): void
    {
        $leg = $this->trip();
        $car = $this->car();
        $driver = $this->salariedDriver();

        $box = $this->box($leg)
            ->set('assignCar', (string) $car->id)
            ->set('assignDriver', (string) $driver->id)
            ->assertSet('assignWho', 'own')
            // A driver or car changed: the price question shows again (IT
            // task #7), already on "Nothing to pay" for a driver on a salary.
            ->assertSet('assignDriverAnswer', LimoLeg::PAY_NOTHING);
        $this->assertStringContainsString('data-pay-question="driver"', $box->html());

        $box->call('saveAssign')->assertHasNoErrors()->assertSet('assigningId', null);

        $leg->refresh();
        $this->assertSame($car->id, $leg->car_id);
        $this->assertSame($driver->id, $leg->driver_id);
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg->status);
        $this->assertNull($leg->outside_company);
        $this->assertNull($leg->outside_company_id);
        $this->assertNull($leg->outside_cost);
        $this->assertNull($leg->outside_cost_answer);
        $this->assertNull($leg->their_driver);
        // Not asked about, so the answer is on record: nothing to pay him. The
        // amount stays empty for a driver on a salary (see the class note in
        // TripCrew::payAnswer).
        $this->assertNull($leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_NOTHING, $leg->driver_pay_answer);
        $this->assertSame(LimoDriver::PAY_TYPE_COMPANY, $driver->fresh()?->pay_type);
    }

    public function test_our_car_with_a_driver_paid_per_trip_brings_his_usual_amount(): void
    {
        $leg = $this->trip();
        $driver = $this->perTripDriver(15.0);

        $box = $this->box($leg)
            ->set('assignCar', (string) $this->car()->id)
            ->set('assignDriver', (string) $driver->id)
            // He is paid per trip, so this IS "Our car, outside driver".
            ->assertSet('assignWho', 'driver')
            ->assertSet('assignDriverPay', '15')
            ->assertSet('assignDriverAnswer', LimoLeg::PAY_AMOUNT);
        $html = $box->html();
        $this->assertStringContainsString('We pay Driver One for this trip (BD)', $html);
        $this->assertStringContainsString('His usual amount is filled in', $html);

        // Pressing "Our car, our driver" does not make him unpaid.
        $box->call('chooseWho', 'own')->assertSet('assignWho', 'driver')->assertSet('assignDriverPay', '15');

        $box->set('assignDriverPay', '12.5')->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame(12.5, $leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->driver_pay_answer);
        // One trip's figure is not his usual amount.
        $this->assertSame(15.0, (float) $driver->fresh()?->commission_amount);

        // Opened again, it reads as it was saved.
        $this->box($leg)
            ->assertSet('assignWho', 'driver')
            ->assertSet('assignDriverPay', '12.5')
            ->assertSet('assignDriverAnswer', LimoLeg::PAY_AMOUNT);
    }

    /** The owner's rule, unchanged: an amount for a driver on a salary makes him a driver paid per trip. */
    public function test_outside_driver_chosen_by_hand_for_a_driver_on_a_salary_must_be_answered_and_moves_him_to_per_trip(): void
    {
        $leg = $this->trip();
        $car = $this->car();
        $driver = $this->salariedDriver();

        $box = $this->box($leg)
            ->call('chooseWho', 'driver')
            ->set('assignCar', (string) $car->id)
            ->set('assignDriver', (string) $driver->id)
            ->assertSet('assignWho', 'driver')
            ->assertSet('assignDriverPay', '')
            ->assertSet('assignDriverAnswer', '');
        $html = $box->html();
        $this->assertStringContainsString('We pay Driver Two for this trip (BD)', $html);
        $this->assertStringContainsString('An amount here makes him a driver paid per trip.', $html);

        $box->call('saveAssign')->assertHasErrors('assignDriverPay');
        $this->assertNull($leg->fresh()?->driver_id);
        $this->assertNull($leg->fresh()?->car_id);

        $box->set('assignDriverPay', '18')
            ->assertSet('assignDriverAnswer', LimoLeg::PAY_AMOUNT)
            ->call('saveAssign')
            ->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame(18.0, $leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->driver_pay_answer);
        $driver->refresh();
        $this->assertSame(LimoDriver::PAY_TYPE_COMMISSION, $driver->pay_type);
        $this->assertSame(18.0, (float) $driver->commission_amount);
    }

    public function test_an_amount_typed_for_our_own_driver_says_he_is_paid_for_this_trip(): void
    {
        $leg = $this->trip();
        $driver = $this->salariedDriver();

        // The way the old box was used: pick the two, type the amount.
        $this->box($leg)
            ->set('assignCar', (string) $this->car()->id)
            ->set('assignDriver', (string) $driver->id)
            ->assertSet('assignWho', 'own')
            ->set('assignDriverPay', '30')
            ->assertSet('assignWho', 'driver')
            ->call('saveAssign')
            ->assertHasNoErrors();

        $this->assertSame(30.0, $leg->fresh()?->driver_payment);
        $this->assertSame(LimoDriver::PAY_TYPE_COMMISSION, $driver->fresh()?->pay_type);
    }

    // ── One amount per name ────────────────────────────────────────────

    public function test_their_car_with_their_driver_is_one_amount_to_the_company(): void
    {
        $leg = $this->trip();
        // The other company's driver, kept on the drivers list as paid per
        // trip: the way their price used to end up typed as his "commission".
        $theirs = $this->perTripDriver(15.0, 'Driver Three');

        $panel = $this->panel($leg)->call('openAssign', $leg->id)
            ->call('chooseWho', 'outside')
            ->assertSet('assignWho', 'outside')
            ->call('addOutsideCompany', 'Company A')
            ->set('assignOutsideCar', 'Car, white, 1001')
            ->set('assignDriver', (string) $theirs->id)
            ->set('assignTheirDriver', 'theirs');

        $html = $this->dialog($panel);
        $this->assertSame(1, substr_count($html, 'data-pay-question='));
        $this->assertStringContainsString('We pay Company A for this trip (BD)', $html);
        $this->assertStringNotContainsString('data-driver-pay', $html);
        $this->assertStringContainsString('Their driver is paid by them. We pay one amount, to the company.', $html);

        $panel->set('assignOutsideCost', '40')->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $entry = LimoOutsideCompany::query()->sole();
        $this->assertNull($leg->car_id);
        $this->assertSame('Car, white, 1001', $leg->vehicle);
        $this->assertSame('Company A', $leg->outside_company);
        $this->assertSame($entry->id, $leg->outside_company_id);
        $this->assertSame(40.0, $leg->outside_cost);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->outside_cost_answer);
        $this->assertTrue($leg->their_driver);
        $this->assertSame($theirs->id, $leg->driver_id);
        // Nobody is owed anything for the driver: zero, and it says so.
        $this->assertSame(0.0, $leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_NOTHING, $leg->driver_pay_answer);
        $this->assertTrue($leg->hasCarAndDriver());
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg->status);

        // Opened again, it reads as it was saved.
        $this->box($leg)
            ->assertSet('assignWho', 'outside')
            ->assertSet('assignOutsideCompany', 'Company A')
            ->assertSet('assignOutsideCost', '40')
            ->assertSet('assignOutsideAnswer', LimoLeg::PAY_AMOUNT)
            ->assertSet('assignTheirDriver', 'theirs');
    }

    public function test_their_car_with_our_driver_paid_per_trip_asks_for_him_too_and_starts_empty(): void
    {
        $leg = $this->trip();
        $driver = $this->perTripDriver(15.0);

        $panel = $this->panel($leg)->call('openAssign', $leg->id)
            ->call('chooseWho', 'outside')
            ->call('addOutsideCompany', 'Company A')
            ->set('assignOutsideCost', '40')
            ->set('assignOutsideCar', 'Car, white, 1001')
            ->set('assignDriver', (string) $driver->id);

        // Until "Who drives?" is answered nobody knows whether he is ours to pay.
        $this->assertSame(1, substr_count($this->dialog($panel), 'data-pay-question='));

        $panel->set('assignTheirDriver', 'ours')
            // Another company's car: his usual amount is NOT filled in.
            ->assertSet('assignDriverPay', '')
            ->assertSet('assignDriverAnswer', '');
        $html = $this->dialog($panel);
        $this->assertSame(2, substr_count($html, 'data-pay-question='));
        $this->assertStringContainsString('We pay Driver One for this trip (BD)', $html);
        $this->assertStringContainsString('This is on top of what we pay the company.', $html);

        // His question is not answered: nothing at all is saved.
        $panel->call('saveAssign')->assertHasErrors('assignDriverPay');
        $this->assertNull($leg->fresh()?->outside_company);
        $this->assertNull($leg->fresh()?->driver_id);

        $panel->set('assignDriverPay', '12')->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame(40.0, $leg->outside_cost);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->outside_cost_answer);
        $this->assertFalse($leg->their_driver);
        $this->assertSame(12.0, $leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->driver_pay_answer);
        $this->assertSame(15.0, (float) $driver->fresh()?->commission_amount);
    }

    public function test_their_car_with_our_driver_on_a_salary_asks_only_for_the_company(): void
    {
        $leg = $this->trip();
        $driver = $this->salariedDriver();

        $panel = $this->panel($leg)->call('openAssign', $leg->id)
            ->call('chooseWho', 'outside')
            ->call('addOutsideCompany', 'Company A')
            ->set('assignOutsideCost', '40')
            ->set('assignOutsideCar', 'Car, white, 1001')
            ->set('assignDriver', (string) $driver->id)
            ->set('assignTheirDriver', 'ours');

        $html = $this->dialog($panel);
        $this->assertSame(1, substr_count($html, 'data-pay-question='));
        $this->assertStringContainsString('Driver Two is on a salary. Nothing extra to pay him.', $html);

        $panel->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $this->assertFalse($leg->their_driver);
        $this->assertNull($leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_NOTHING, $leg->driver_pay_answer);
        $this->assertSame(LimoDriver::PAY_TYPE_COMPANY, $driver->fresh()?->pay_type);
    }

    public function test_who_drives_must_be_said_once_a_driver_is_named(): void
    {
        $leg = $this->trip();
        $driver = $this->salariedDriver();

        $box = $this->box($leg)
            ->call('chooseWho', 'outside')
            ->call('addOutsideCompany', 'Company A')
            ->set('assignOutsideCost', '40')
            ->set('assignOutsideCar', 'Car, white, 1001')
            ->set('assignDriver', (string) $driver->id)
            ->call('saveAssign')
            ->assertHasErrors('assignTheirDriver');
        $this->assertNull($leg->fresh()?->outside_company);

        $box->set('assignTheirDriver', 'theirs')->call('saveAssign')->assertHasNoErrors();
        $this->assertTrue($leg->fresh()?->their_driver);
    }

    public function test_another_companys_car_can_be_saved_before_its_driver_is_known(): void
    {
        $leg = $this->putInAnotherCompanysCar($this->trip());

        $this->assertSame('Company A', $leg->outside_company);
        $this->assertNull($leg->driver_id);
        $this->assertNull($leg->their_driver);
        $this->assertNull($leg->driver_payment);
        $this->assertNull($leg->driver_pay_answer);
        // No driver yet, so it has not gone out.
        $this->assertSame(LimoLeg::STATUS_QUEUE, $leg->status);
    }

    // ── It cannot be saved without one of the three answers ────────────

    public function test_what_we_pay_the_company_must_be_answered_and_each_answer_is_stored(): void
    {
        LimoOutsideCompany::resolve('Company A');
        $leg = $this->trip();

        $box = $this->box($leg)
            ->call('chooseWho', 'outside')
            ->set('assignOutsideCompany', 'Company A')
            ->set('assignOutsideCar', 'Car, white, 1001');

        // An empty box is not an answer.
        $box->call('saveAssign')->assertHasErrors('assignOutsideCost');
        // "An amount" with no amount, with zero, with something that is not a number.
        $box->set('assignOutsideAnswer', LimoLeg::PAY_AMOUNT)->call('saveAssign')->assertHasErrors('assignOutsideCost');
        $box->set('assignOutsideCost', '0')->call('saveAssign')->assertHasErrors('assignOutsideCost');
        $box->set('assignOutsideCost', 'abc')->call('saveAssign')->assertHasErrors('assignOutsideCost');
        $this->assertNull($leg->fresh()?->outside_company);

        // Not agreed yet: somebody is owed an amount nobody knows yet.
        $box->set('assignOutsideAnswer', LimoLeg::PAY_NOT_AGREED)
            ->assertSet('assignOutsideCost', '')
            ->call('saveAssign')
            ->assertHasNoErrors();
        $leg->refresh();
        $this->assertSame('Company A', $leg->outside_company);
        $this->assertNull($leg->outside_cost);
        $this->assertSame(LimoLeg::PAY_NOT_AGREED, $leg->outside_cost_answer);

        // Nothing to pay: zero, and nobody is owed.
        $this->box($leg)
            ->assertSet('assignOutsideAnswer', LimoLeg::PAY_NOT_AGREED)
            ->set('assignOutsideAnswer', LimoLeg::PAY_NOTHING)
            ->call('saveAssign')
            ->assertHasNoErrors();
        $leg->refresh();
        $this->assertSame(0.0, $leg->outside_cost);
        $this->assertSame(LimoLeg::PAY_NOTHING, $leg->outside_cost_answer);

        // An amount.
        $this->box($leg)
            ->assertSet('assignOutsideAnswer', LimoLeg::PAY_NOTHING)
            ->set('assignOutsideCost', '42.5')
            ->assertSet('assignOutsideAnswer', LimoLeg::PAY_AMOUNT)
            ->call('saveAssign')
            ->assertHasNoErrors();
        $leg->refresh();
        $this->assertSame(42.5, $leg->outside_cost);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->outside_cost_answer);
    }

    public function test_what_we_pay_a_driver_takes_the_same_three_answers(): void
    {
        $leg = $this->trip();
        $car = $this->car();
        // Paid per trip, but with no usual amount: nothing to fill in.
        $driver = $this->perTripDriver(null);

        $box = $this->box($leg)
            ->set('assignCar', (string) $car->id)
            ->set('assignDriver', (string) $driver->id)
            ->assertSet('assignWho', 'driver')
            ->assertSet('assignDriverAnswer', '');
        $box->call('saveAssign')->assertHasErrors('assignDriverPay');
        $this->assertNull($leg->fresh()?->driver_id);

        $box->set('assignDriverAnswer', LimoLeg::PAY_NOT_AGREED)->call('saveAssign')->assertHasNoErrors();
        $leg->refresh();
        $this->assertSame($driver->id, $leg->driver_id);
        $this->assertNull($leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_NOT_AGREED, $leg->driver_pay_answer);
        // "Not agreed yet" is not an amount: his record keeps no usual amount.
        $this->assertNull($driver->fresh()?->commission_amount);

        $this->box($leg)
            ->assertSet('assignWho', 'driver')
            ->assertSet('assignDriverAnswer', LimoLeg::PAY_NOT_AGREED)
            ->set('assignDriverAnswer', LimoLeg::PAY_NOTHING)
            ->call('saveAssign')
            ->assertHasNoErrors();
        $leg->refresh();
        // Zero for a driver paid per trip: he is listed, with nothing owed.
        $this->assertSame(0.0, $leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_NOTHING, $leg->driver_pay_answer);

        $this->box($leg)
            ->set('assignDriverPay', '20')
            ->call('saveAssign')
            ->assertHasNoErrors();
        $leg->refresh();
        $this->assertSame(20.0, $leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->driver_pay_answer);
    }

    // ── For another company's car the amount starts empty ──────────────

    public function test_nothing_is_filled_in_for_another_companys_car(): void
    {
        LimoOutsideCompany::resolve('Company A');
        $leg = $this->trip();
        $driver = $this->perTripDriver(15.0);

        $box = $this->box($leg)
            ->set('assignCar', (string) $this->car()->id)
            ->set('assignDriver', (string) $driver->id)
            // Our car: his usual amount is there.
            ->assertSet('assignDriverPay', '15')
            ->call('chooseWho', 'outside')
            // Another company's car: it is gone, and nothing takes its place.
            ->assertSet('assignDriverPay', '')
            ->assertSet('assignDriverAnswer', '')
            ->assertSet('assignOutsideCost', '')
            ->assertSet('assignOutsideAnswer', '')
            ->set('assignOutsideCompany', 'Company A')
            ->assertSet('assignOutsideCost', '')
            ->assertSet('assignOutsideAnswer', '')
            ->set('assignTheirDriver', 'ours')
            ->assertSet('assignDriverPay', '')
            ->assertSet('assignDriverAnswer', '');

        // And back in our car, the usual amount returns.
        $box->call('chooseWho', 'driver')->assertSet('assignDriverPay', '15');
    }

    public function test_an_amount_typed_for_one_name_does_not_ride_over_to_the_next(): void
    {
        LimoOutsideCompany::resolve('Company A');
        LimoOutsideCompany::resolve('Company B');
        $leg = $this->trip();
        $first = $this->perTripDriver(15.0);
        $second = $this->perTripDriver(null, 'Driver Four');

        // The browser sends a pick together with whatever was typed just
        // before it, the pick first: one request, as here.
        $this->box($leg)
            ->set('assignCar', (string) $this->car()->id)
            ->set('assignDriver', (string) $first->id)
            ->update(updates: [
                'assignDriver' => (string) $second->id,
                'assignDriverPay' => '99',
                'assignDriverAnswer' => LimoLeg::PAY_AMOUNT,
            ])
            ->assertSet('assignDriverPay', '')
            ->assertSet('assignDriverAnswer', '');

        $this->box($leg)
            ->call('chooseWho', 'outside')
            ->set('assignOutsideCompany', 'Company A')
            ->set('assignOutsideCost', '40')
            ->update(updates: [
                'assignOutsideCompany' => 'Company B',
                'assignOutsideCost' => '41',
                'assignOutsideAnswer' => LimoLeg::PAY_AMOUNT,
            ])
            ->assertSet('assignOutsideCompany', 'Company B')
            ->assertSet('assignOutsideCost', '')
            ->assertSet('assignOutsideAnswer', '');
    }

    // ── Saving is all or nothing ───────────────────────────────────────

    public function test_a_refused_save_stores_nothing_at_all(): void
    {
        $leg = $this->trip();
        $car = $this->car();
        $salaried = $this->salariedDriver();
        $this->box($leg)
            ->set('assignCar', (string) $car->id)
            ->set('assignDriver', (string) $salaried->id)
            ->call('saveAssign')
            ->assertHasNoErrors();

        $before = $leg->fresh()?->getAttributes();
        $logged = ActivityLog::query()->count();
        $perTrip = $this->perTripDriver(15.0);

        // Everything about the trip is changed, and one question is left open.
        $box = $this->box($leg)
            ->call('chooseWho', 'outside')
            ->set('assignOutsideCompany', 'Company B')
            ->set('assignOutsideCar', 'Car, white, 1001')
            ->set('assignOutsideCost', '40')
            ->set('assignDriver', (string) $perTrip->id)
            ->set('assignTheirDriver', 'ours')
            ->call('saveAssign')
            ->assertHasErrors('assignDriverPay')
            // The box stays open on what was typed.
            ->assertSet('assigningId', $leg->id)
            ->assertSet('assignOutsideCost', '40');

        $this->assertSame($before, $leg->fresh()?->getAttributes());
        $this->assertSame($logged, ActivityLog::query()->count());
        $this->assertNull(LimoOutsideCompany::forName('Company B'));

        // Answered: all of it is stored together.
        $box->set('assignDriverPay', '12')->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $this->assertNull($leg->car_id);
        $this->assertSame('Company B', $leg->outside_company);
        $this->assertSame(LimoOutsideCompany::query()->where('name', 'Company B')->value('id'), $leg->outside_company_id);
        $this->assertSame(40.0, $leg->outside_cost);
        $this->assertSame($perTrip->id, $leg->driver_id);
        $this->assertSame(12.0, $leg->driver_payment);
    }

    /**
     * The one thing that is not a refusal, as it never was: the driver is
     * often known before the car is. He is kept, with what was answered for
     * him; the trip waits where it is, and the box says what is missing.
     */
    public function test_a_driver_named_before_the_car_is_kept_and_the_trip_waits_for_the_car(): void
    {
        $leg = $this->trip();
        $driver = $this->perTripDriver(15.0);

        $box = $this->box($leg)
            ->set('assignDriver', (string) $driver->id)
            ->call('saveAssign')
            ->assertHasErrors('assignCar')
            // Still open on the pickers, with the driver still picked.
            ->assertSet('assigningId', $leg->id)
            ->assertSet('assignDriver', (string) $driver->id);

        $leg->refresh();
        $this->assertSame($driver->id, $leg->driver_id);
        $this->assertNotNull($leg->driver);
        $this->assertSame(15.0, $leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->driver_pay_answer);
        $this->assertNull($leg->car_id);
        // Not out: a trip does not leave without a car.
        $this->assertSame(LimoLeg::STATUS_QUEUE, $leg->status);

        // The car picked next: it goes out, and what was answered stands.
        $box->set('assignCar', (string) $this->car()->id)
            ->call('saveAssign')
            ->assertHasNoErrors()
            ->assertSet('assigningId', null);
        $leg->refresh();
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg->status);
        $this->assertSame(15.0, $leg->driver_payment);
    }

    /** A question left unanswered is a refusal all the same, car or no car: nothing is kept. */
    public function test_a_driver_named_before_the_car_is_not_kept_while_his_question_is_unanswered(): void
    {
        $leg = $this->trip();
        // Paid per trip, with no usual amount to fill in.
        $driver = $this->perTripDriver(null);

        $this->box($leg)
            ->set('assignDriver', (string) $driver->id)
            ->call('saveAssign')
            ->assertHasErrors('assignDriverPay')
            ->assertHasNoErrors('assignCar');

        $leg->refresh();
        $this->assertNull($leg->driver_id);
        $this->assertNull($leg->driver);
        $this->assertNull($leg->driver_payment);
        $this->assertNull($leg->driver_pay_answer);
        $this->assertSame(LimoLeg::STATUS_QUEUE, $leg->status);
    }

    // ── A trip already out is not held up for what nobody asked ────────

    /**
     * A trip that went out before these questions existed (or from a door
     * that asks none): crewed and Active, with nothing answered.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function tripAlreadyOut(array $attributes, string $reference = '50001'): LimoLeg
    {
        $leg = $this->trip(['status' => LimoLeg::STATUS_ACTIVE, ...$attributes], $reference);
        LimoBooking::query()->whereKey($leg->legable_id)->update(['status' => LimoBooking::STATUS_ACTIVE]);

        return $leg->fresh() ?? $leg;
    }

    public function test_a_trip_already_out_in_our_car_changes_its_car_with_the_drivers_question_still_open(): void
    {
        $driver = $this->perTripDriver(15.0);
        $car = $this->car();
        $other = $this->car('Car Two');
        $leg = $this->tripAlreadyOut(['car_id' => $car->id, 'vehicle' => 'Car One', 'driver_id' => $driver->id, 'driver' => 'Driver One']);

        $this->box($leg)
            ->assertSet('assignWho', 'driver')
            // Never asked, and nothing is assumed for him: not even his usual amount.
            ->assertSet('assignDriverAnswer', '')
            ->assertSet('assignDriverPay', '')
            ->set('assignCar', (string) $other->id)
            ->call('saveAssign')
            ->assertHasNoErrors()
            ->assertSet('assigningId', null);

        $leg->refresh();
        $this->assertSame($other->id, $leg->car_id);
        $this->assertSame($driver->id, $leg->driver_id);
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg->status);
        // His question is as open as it was: nothing written, nothing guessed.
        $this->assertNull($leg->driver_payment);
        $this->assertNull($leg->driver_pay_answer);
        $this->assertSame([], $this->tripLog($leg));
        $this->assertSame(15.0, (float) $driver->fresh()?->commission_amount);

        // Answered once it is known, like any other.
        $this->box($leg)->set('assignDriverPay', '18')->call('saveAssign')->assertHasNoErrors();
        $leg->refresh();
        $this->assertSame(18.0, $leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->driver_pay_answer);
    }

    public function test_a_trip_already_out_in_another_companys_car_changes_its_car_with_its_questions_still_open(): void
    {
        $driver = $this->perTripDriver(15.0);
        // The company typed, no cost, and nobody ever said whose driver he is.
        $leg = $this->tripAlreadyOut([
            'vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A',
            'driver_id' => $driver->id, 'driver' => 'Driver One',
        ]);

        $this->box($leg)
            ->assertSet('assignWho', 'outside')
            ->assertSet('assignOutsideAnswer', '')
            ->assertSet('assignTheirDriver', '')
            ->assertSet('assignDriverAnswer', '')
            // They sent another car.
            ->set('assignOutsideCar', 'Car, black, 1002')
            ->call('saveAssign')
            ->assertHasNoErrors()
            ->assertSet('assigningId', null);

        $leg->refresh();
        $this->assertSame('Car, black, 1002', $leg->vehicle);
        $this->assertSame('Company A', $leg->outside_company);
        $this->assertSame(LimoOutsideCompany::forName('Company A')?->id, $leg->outside_company_id);
        $this->assertSame($driver->id, $leg->driver_id);
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg->status);
        // Every question is as open as it was.
        $this->assertNull($leg->outside_cost);
        $this->assertNull($leg->outside_cost_answer);
        $this->assertNull($leg->their_driver);
        $this->assertNull($leg->driver_payment);
        $this->assertNull($leg->driver_pay_answer);
        $this->assertSame([], $this->tripLog($leg));
    }

    /** Only a name that stays as it was is let through: a new name is a new question. */
    public function test_a_trip_already_out_must_still_answer_for_a_name_that_changes(): void
    {
        $driver = $this->perTripDriver(15.0);
        $other = $this->perTripDriver(null, 'Driver Four');
        $leg = $this->tripAlreadyOut([
            'vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A',
            'driver_id' => $driver->id, 'driver' => 'Driver One',
        ]);
        $saved = $leg->getAttributes();

        // Another driver: whose driver he is must be said, then what he is paid.
        $box = $this->box($leg)->set('assignDriver', (string) $other->id);
        $box->call('saveAssign')->assertHasErrors('assignTheirDriver');
        $box->set('assignTheirDriver', 'ours')->call('saveAssign')
            ->assertHasErrors('assignDriverPay')
            // The company is the same one: its question may stay open.
            ->assertHasNoErrors('assignOutsideCost');

        // Another company: what we pay THEM must be said.
        $this->box($leg)
            ->call('addOutsideCompany', 'Company B')
            ->call('saveAssign')
            ->assertHasErrors('assignOutsideCost');

        $this->assertSame($saved, $leg->fresh()?->getAttributes());

        // Our car: a driver on a salary said, by hand, to be paid for this trip.
        $salaried = $this->salariedDriver();
        $ours = $this->tripAlreadyOut([
            'car_id' => $this->car()->id, 'vehicle' => 'Car One', 'driver_id' => $salaried->id, 'driver' => 'Driver Two',
        ], '50002');
        $this->box($ours)->call('chooseWho', 'driver')->call('saveAssign')->assertHasErrors('assignDriverPay');
        $this->assertNull($ours->fresh()?->driver_pay_answer);
    }

    /** An amount typed the old way is the answer it was: saving it again changes nothing else. */
    public function test_an_old_trip_whose_driver_has_an_amount_is_saved_again_as_it_was(): void
    {
        $driver = $this->perTripDriver(15.0);
        $car = $this->car();
        $leg = $this->tripAlreadyOut([
            'car_id' => $car->id, 'vehicle' => 'Car One', 'driver_id' => $driver->id, 'driver' => 'Driver One', 'driver_payment' => 12,
        ]);

        $this->box($leg)
            ->assertSet('assignWho', 'driver')
            ->assertSet('assignDriverPay', '12')
            ->assertSet('assignDriverAnswer', LimoLeg::PAY_AMOUNT)
            ->call('saveAssign')
            ->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame(12.0, $leg->driver_payment);
        // The amount on the trip is now on record as the answer.
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->driver_pay_answer);
        $this->assertSame($car->id, $leg->car_id);
        $this->assertSame($driver->id, $leg->driver_id);
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg->status);
        $this->assertSame([], $this->tripLog($leg));
        // One trip's figure is not his usual amount.
        $this->assertSame(15.0, (float) $driver->fresh()?->commission_amount);
    }

    // ── Leaving another company's car asks first, and is written down ──

    public function test_switching_away_from_another_companys_car_asks_first_and_records_what_was_cleared(): void
    {
        $leg = $this->putInAnotherCompanysCar($this->trip(), 'Company A', '40', $this->salariedDriver(), 'theirs');
        $car = $this->car();
        $saved = $leg->getAttributes();

        $panel = $this->panel($leg)->call('openAssign', $leg->id)
            ->call('chooseWho', 'own')
            // Asked, and nothing has changed yet: on screen or on the trip.
            ->assertSet('assignAskSwitch', 'own')
            ->assertSet('assignWho', 'outside');
        $html = $this->dialog($panel);
        $this->assertStringContainsString('data-ask-switch="own"', $html);
        $this->assertStringContainsString('Take Company A off this trip?', $html);
        $this->assertStringContainsString('Company A and what we pay them (40 BD) will be cleared when you save.', $html);
        // No comes before Yes.
        $this->assertLessThan(strpos($html, 'data-ask-yes'), strpos($html, 'data-ask-no'));

        // No: it stays.
        $panel->call('cancelSwitch')->assertSet('assignAskSwitch', '')->assertSet('assignWho', 'outside');
        $this->assertSame($saved, $leg->fresh()?->getAttributes());

        // Asked again; pressing Save is not an answer.
        $panel->call('chooseWho', 'own')
            ->call('saveAssign')
            ->assertHasErrors('assignWho')
            ->assertSet('assigningId', $leg->id);
        $this->assertSame($saved, $leg->fresh()->getAttributes());

        // Yes: the box moves to our car, and says what saving will clear.
        $panel->call('confirmSwitch')
            ->assertSet('assignAskSwitch', '')
            ->assertSet('assignWho', 'own');
        $this->assertStringContainsString('data-clearing-note', $this->dialog($panel));
        // Still nothing cleared until it is saved.
        $this->assertSame($saved, $leg->fresh()->getAttributes());
        $this->assertSame([], $this->tripLog($leg));

        $panel->set('assignCar', (string) $car->id)->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame($car->id, $leg->car_id);
        $this->assertNull($leg->outside_company);
        $this->assertNull($leg->outside_company_id);
        $this->assertNull($leg->outside_cost);
        $this->assertNull($leg->outside_cost_answer);
        $this->assertNull($leg->their_driver);

        // What was cleared is in the activity log, with who and when.
        $line = ActivityLog::query()->where('subject', 'Trip 50001')->sole();
        $this->assertSame("No longer in another company's car. Cleared with it: Company A, we pay them: 40 BD.", $line->description);
        $this->assertSame($this->desk->id, $line->user_id);
        $this->assertSame('Desk One', $line->user_name);
        $this->assertNotNull($line->created_at);
    }

    /** The rule is the save's, not the screen's: a box that never asked is stopped and made to ask. */
    public function test_a_trip_put_in_another_companys_car_under_an_open_box_is_asked_about_before_it_is_cleared(): void
    {
        $leg = $this->trip();
        $car = $this->car();

        // The box is open on a trip with no car yet…
        $box = $this->box($leg)->set('assignCar', (string) $car->id);
        // …and somebody else puts the trip in another company's car meanwhile.
        $saved = $this->putInAnotherCompanysCar($leg, 'Company A', '40')->getAttributes();

        $box->call('saveAssign')
            ->assertHasErrors('assignWho')
            ->assertSet('assignAskSwitch', 'own')
            ->assertSet('assigningId', $leg->id);
        $this->assertSame($saved, $leg->fresh()?->getAttributes());
        $this->assertSame([], $this->tripLog($leg));

        $box->call('confirmSwitch')->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame($car->id, $leg->car_id);
        $this->assertNull($leg->outside_company);
        $this->assertSame(["No longer in another company's car. Cleared with it: Company A, we pay them: 40 BD."], $this->tripLog($leg));
    }

    public function test_taking_the_car_and_driver_off_another_companys_car_asks_first_too(): void
    {
        $driver = $this->salariedDriver();
        $leg = $this->putInAnotherCompanysCar($this->trip(), 'Company A', '40', $driver, 'ours');
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg->status);

        $panel = $this->panel($leg)->call('openAssign', $leg->id)
            ->call('releaseAssignedDriver')
            ->assertSet('assignAskSwitch', 'release')
            ->assertSet('assigningId', $leg->id);
        $this->assertStringContainsString('data-ask-switch="release"', $this->dialog($panel));
        $this->assertSame('Company A', $leg->fresh()?->outside_company);
        $this->assertSame($driver->id, $leg->fresh()->driver_id);

        $panel->call('confirmSwitch')->assertSet('assigningId', null);

        $leg->refresh();
        $this->assertNull($leg->outside_company);
        $this->assertNull($leg->outside_cost);
        $this->assertNull($leg->vehicle);
        $this->assertNull($leg->driver_id);
        $this->assertSame(LimoLeg::STATUS_QUEUE, $leg->status);
        $this->assertContains("No longer in another company's car. Cleared with it: Company A, we pay them: 40 BD.", $this->tripLog($leg));
    }

    public function test_changing_to_another_company_starts_the_question_again_and_is_written_down(): void
    {
        LimoOutsideCompany::resolve('Company B');
        $leg = $this->putInAnotherCompanysCar($this->trip(), 'Company A', '40');

        $box = $this->box($leg)
            ->assertSet('assignOutsideCost', '40')
            ->set('assignOutsideCompany', 'Company B')
            // 40 was agreed with Company A, not with Company B.
            ->assertSet('assignOutsideCost', '')
            ->assertSet('assignOutsideAnswer', '');
        $box->call('saveAssign')->assertHasErrors('assignOutsideCost');
        $this->assertSame('Company A', $leg->fresh()?->outside_company);

        $box->set('assignOutsideCost', '55')->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame('Company B', $leg->outside_company);
        $this->assertSame(LimoOutsideCompany::forName('Company B')?->id, $leg->outside_company_id);
        $this->assertSame(55.0, $leg->outside_cost);
        $this->assertSame(['Other company changed to Company B. Was: Company A, we pay them: 40 BD.'], $this->tripLog($leg));
    }

    public function test_a_drivers_amount_that_a_save_clears_is_said_first_and_written_down(): void
    {
        $leg = $this->trip();
        $car = $this->car();
        $first = $this->perTripDriver(15.0);
        $this->box($leg)
            ->set('assignCar', (string) $car->id)
            ->set('assignDriver', (string) $first->id)
            ->set('assignDriverPay', '20')
            ->call('saveAssign')
            ->assertHasNoErrors();

        $box = $this->box($leg)->set('assignDriver', (string) $this->salariedDriver()->id);
        $html = $box->html();
        $this->assertStringContainsString('data-clears-driver-pay', $html);
        $this->assertStringContainsString('What is recorded for Driver One on this trip (20 BD) will be cleared when you save.', $html);

        $box->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $this->assertNull($leg->driver_payment);
        $this->assertSame(['Driver changed. What we pay Driver One was cleared: 20 BD.'], $this->tripLog($leg));
    }

    /** The staff app has no such question to put: it still cannot wipe a company without a trace. */
    public function test_a_door_that_cannot_ask_still_writes_down_what_it_cleared(): void
    {
        $leg = $this->putInAnotherCompanysCar($this->trip(), 'Company A', '40');
        $car = $this->car();
        $driver = $this->salariedDriver();

        $result = app(TripCrew::class)->assign($leg, $car->id, $driver->id, null);

        $this->assertSame([], $result['errors']);
        $leg->refresh();
        $this->assertSame($car->id, $leg->car_id);
        $this->assertNull($leg->outside_company);
        $this->assertSame(["No longer in another company's car. Cleared with it: Company A, we pay them: 40 BD."], $this->tripLog($leg));
        // It asked nothing about pay, so no answer is on record for the driver.
        $this->assertNull($leg->driver_payment);
        $this->assertNull($leg->driver_pay_answer);
    }

    public function test_a_door_that_asks_nothing_is_not_made_to_answer(): void
    {
        $leg = $this->trip();
        $car = $this->car();
        $driver = $this->perTripDriver(15.0);

        // No pay field at all (the staff app's plain assign).
        $result = app(TripCrew::class)->assign($leg, $car->id, $driver->id, null);
        $this->assertSame([], $result['errors']);
        $leg->refresh();
        $this->assertSame($driver->id, $leg->driver_id);
        $this->assertNull($leg->driver_payment);
        $this->assertNull($leg->driver_pay_answer);

        // An amount given there is an answer.
        $result = app(TripCrew::class)->assign($leg, $car->id, $driver->id, '12');
        $this->assertSame([], $result['errors']);
        $leg->refresh();
        $this->assertSame(12.0, $leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->driver_pay_answer);

        // And it stays when the same door saves the trip again without one.
        app(TripCrew::class)->assign($leg, $car->id, $driver->id, null);
        $leg->refresh();
        $this->assertSame(12.0, $leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->driver_pay_answer);
    }

    // ── A closed trip: what we pay stays open to two people ────────────

    public function test_a_closed_trip_stays_closed_to_everyone_else(): void
    {
        $driver = $this->salariedDriver();
        $leg = $this->closedTrip([
            'vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A',
            'driver_id' => $driver->id, 'driver' => 'Driver Two',
        ]);
        $saved = $leg->getAttributes();

        // Operations, with every right on the screen.
        $this->panel($leg)
            ->assertDontSeeHtml('data-crew-pay')
            ->call('openAssign', $leg->id)
            ->assertSet('assigningId', null)
            ->assertSet('notice', 'That trip is closed — its car and driver can no longer be changed.');

        // And the rule itself, whatever the screen shows.
        $result = app(TripCrew::class)->correctPay($leg, [
            'company_answer' => LimoLeg::PAY_AMOUNT, 'cost' => '65', 'driver_answer' => LimoLeg::PAY_NOTHING, 'pay' => '',
        ]);
        $this->assertNotSame([], $result['errors']);
        $this->assertFalse($result['changed']);
        $this->assertSame($saved, $leg->fresh()?->getAttributes());
        $this->assertSame(0, ActivityLog::query()->where('action', 'booking_corrected')->count());
    }

    public function test_the_owner_adds_what_we_pay_on_a_closed_trip_and_it_is_recorded(): void
    {
        $driver = $this->salariedDriver();
        // An old trip: the company typed, no cost anywhere, never asked.
        $leg = $this->closedTrip([
            'vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A',
            'driver_id' => $driver->id, 'driver' => 'Driver Two',
        ]);
        $before = $this->allButTheMoney($leg);
        $owner = $this->owner();
        $this->actingAs($owner);

        $panel = $this->panel($leg)
            ->assertSeeHtml('data-crew-pay')
            ->call('openAssign', $leg->id)
            ->assertSet('assigningId', $leg->id)
            ->assertSet('assignPayOnly', true)
            ->assertSet('assignOutsideAnswer', '');

        $html = $this->dialog($panel);
        $this->assertStringContainsString('data-assign-box="pay"', $panel->html());
        $this->assertStringContainsString('What we pay for this trip', $html);
        $this->assertStringContainsString('We pay Company A for this trip (BD)', $html);
        // Only the money: no choices, no pickers, no "take off".
        $this->assertStringNotContainsString('data-who-choice', $html);
        $this->assertStringNotContainsString('data-company-picker', $html);
        $this->assertStringNotContainsString('data-release-driver', $html);
        $this->assertStringNotContainsString('wire:model.live="assignDriver"', $html);

        $panel->set('assignOutsideCost', '65')
            ->set('assignPayReason', 'Their bill came after the trip')
            ->call('saveAssign')
            ->assertHasNoErrors()
            ->assertSet('assigningId', null)
            ->assertSet('notice', 'What we pay for this trip is saved. It is in the activity log with your name and the time.');

        $leg->refresh();
        $this->assertSame(65.0, $leg->outside_cost);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->outside_cost_answer);
        // The typed name stays as typed; the trip is now linked to the list.
        $this->assertSame('Company A', $leg->outside_company);
        $this->assertSame(LimoOutsideCompany::forName('Company A')?->id, $leg->outside_company_id);
        // The driver on a salary: nothing owed, now on record.
        $this->assertNull($leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_NOTHING, $leg->driver_pay_answer);
        // Nothing else about the trip moved.
        $this->assertSame($before, $this->allButTheMoney($leg));

        $line = ActivityLog::query()->where('action', 'booking_corrected')->sole();
        $this->assertSame('Trip 50001', $line->subject);
        $this->assertSame(
            // (Driver Two is on a salary and nothing was recorded for him: that
            // already said "nothing to pay", so it is not written as a change.)
            'What we pay corrected on a locked trip by Owner One: Company A: 65 BD (was: no answer). Reason: Their bill came after the trip',
            $line->description,
        );
        $this->assertSame($owner->id, $line->user_id);
        $this->assertSame('Owner One', $line->user_name);
        $this->assertNotNull($line->created_at);
    }

    public function test_the_accountant_corrects_it_too_and_only_the_money_can_change(): void
    {
        $driver = $this->salariedDriver();
        $other = $this->salariedDriver('Driver Five');
        // The company's price was typed as the driver's amount, the old way.
        $leg = $this->closedTrip([
            'vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A',
            'driver_id' => $driver->id, 'driver' => 'Driver Two', 'driver_payment' => 40,
        ]);
        $before = $this->allButTheMoney($leg);
        $lists = LimoOutsideCompany::query()->count();
        $this->actingAs($this->accountant());

        $panel = $this->panel($leg)->call('openAssign', $leg->id)
            ->assertSet('assignPayOnly', true)
            ->assertSet('assignDriverPay', '40')
            ->assertSet('assignDriverAnswer', LimoLeg::PAY_AMOUNT)
            // Whatever a changed page sends, none of this is the money.
            ->call('chooseWho', 'own')
            ->assertSet('assignWho', 'outside')
            ->call('releaseAssignedDriver')
            ->call('addOutsideCompany', 'Company Z')
            ->set('assignOutsideCompany', 'Company Z')
            ->set('assignOutsideCar', 'Another car')
            ->set('assignCar', '999')
            ->set('assignDriver', (string) $other->id)
            ->assertSet('assigningId', $leg->id);
        $this->assertSame($lists, LimoOutsideCompany::query()->count());

        // The money put where it belongs: to the company, nothing to the driver.
        $panel->set('assignOutsideCost', '40')
            ->set('assignDriverAnswer', LimoLeg::PAY_NOTHING)
            ->call('saveAssign')
            ->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame(40.0, $leg->outside_cost);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->outside_cost_answer);
        $this->assertNull($leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_NOTHING, $leg->driver_pay_answer);
        $this->assertSame($before, $this->allButTheMoney($leg));
        $this->assertSame('Company A', $leg->outside_company);
        $this->assertSame($driver->id, $leg->driver_id);

        $line = ActivityLog::query()->where('action', 'booking_corrected')->sole();
        $this->assertSame(
            'What we pay corrected on a locked trip by Accountant One: Company A: 40 BD (was: no answer); Driver Two: nothing to pay (was: no answer, 40 BD on the trip).',
            $line->description,
        );
        $this->assertSame('Accountant One', $line->user_name);
    }

    public function test_a_closed_trip_must_be_answered_too_and_an_unchanged_one_writes_nothing(): void
    {
        $leg = $this->closedTrip(['vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A']);
        $saved = $leg->getAttributes();
        $this->actingAs($this->owner());

        $panel = $this->panel($leg)->call('openAssign', $leg->id)
            ->call('saveAssign')
            ->assertHasErrors('assignOutsideCost')
            ->assertSet('assigningId', $leg->id);
        $this->assertSame($saved, $leg->fresh()?->getAttributes());
        $this->assertSame(0, ActivityLog::query()->where('action', 'booking_corrected')->count());

        $panel->set('assignOutsideAnswer', LimoLeg::PAY_NOT_AGREED)->call('saveAssign')->assertHasNoErrors();
        $this->assertSame(LimoLeg::PAY_NOT_AGREED, $leg->fresh()->outside_cost_answer);
        $this->assertSame(1, ActivityLog::query()->where('action', 'booking_corrected')->count());

        // Opened and saved again with the same answer: nothing to record.
        $this->panel($leg)->call('openAssign', $leg->id)
            ->assertSet('assignOutsideAnswer', LimoLeg::PAY_NOT_AGREED)
            ->call('saveAssign')
            ->assertHasNoErrors()
            ->assertSet('notice', 'Nothing was changed.');
        $this->assertSame(1, ActivityLog::query()->where('action', 'booking_corrected')->count());
    }

    /**
     * A closed trip opened and saved as it is shown is not a correction:
     * nothing is written, on the trip or in the activity log.
     */
    public function test_a_closed_trip_saved_as_it_was_shown_writes_no_correction(): void
    {
        // Our car, a driver on a salary, nothing recorded: shown as "Nothing to pay".
        $salaried = $this->salariedDriver();
        $own = $this->closedTrip(['car_id' => $this->car()->id, 'vehicle' => 'Car One', 'driver_id' => $salaried->id, 'driver' => 'Driver Two']);
        // An old trip in another company's car: both amounts typed, no answer on record.
        $perTrip = $this->perTripDriver(15.0);
        $old = $this->closedTrip([
            'vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A', 'outside_cost' => 35,
            'driver_id' => $perTrip->id, 'driver' => 'Driver One', 'driver_payment' => 12,
        ], '50002');
        $saved = [$own->getAttributes(), $old->getAttributes()];
        $this->actingAs($this->owner());

        $this->panel($own)->call('openAssign', $own->id)
            ->assertSet('assignPayOnly', true)
            ->assertSet('assignDriverAnswer', LimoLeg::PAY_NOTHING)
            ->call('saveAssign')
            ->assertHasNoErrors()
            ->assertSet('assigningId', null)
            ->assertSet('notice', 'Nothing was changed.');

        $this->panel($old)->call('openAssign', $old->id)
            ->assertSet('assignPayOnly', true)
            ->assertSet('assignOutsideAnswer', LimoLeg::PAY_AMOUNT)
            ->assertSet('assignOutsideCost', '35')
            ->assertSet('assignDriverAnswer', LimoLeg::PAY_AMOUNT)
            ->assertSet('assignDriverPay', '12')
            ->call('saveAssign')
            ->assertHasNoErrors()
            ->assertSet('assigningId', null)
            ->assertSet('notice', 'Nothing was changed.');

        $this->assertSame($saved, [$own->fresh()?->getAttributes(), $old->fresh()?->getAttributes()]);
        $this->assertSame(0, ActivityLog::query()->where('action', 'booking_corrected')->count());
        $this->assertSame(0, LimoOutsideCompany::query()->count());

        // Something really changed: that is a correction, and it says what was there.
        $this->panel($old)->call('openAssign', $old->id)
            ->set('assignDriverPay', '14')
            ->call('saveAssign')
            ->assertHasNoErrors()
            ->assertSet('notice', 'What we pay for this trip is saved. It is in the activity log with your name and the time.');
        $this->assertSame(
            'What we pay corrected on a locked trip by Owner One: Driver One: 14 BD (was: no answer, 12 BD on the trip).',
            ActivityLog::query()->where('action', 'booking_corrected')->sole()->description,
        );
        $old->refresh();
        $this->assertSame(14.0, $old->driver_payment);
        // The company's amount was not touched, and is on record now as the answer it was.
        $this->assertSame(35.0, $old->outside_cost);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $old->outside_cost_answer);
    }

    public function test_a_closed_trip_in_our_own_car_asks_about_its_driver(): void
    {
        $perTrip = $this->perTripDriver(15.0);
        $leg = $this->closedTrip(['car_id' => $this->car()->id, 'vehicle' => 'Car One', 'driver_id' => $perTrip->id, 'driver' => 'Driver One']);
        $this->actingAs($this->owner());

        $panel = $this->panel($leg)->call('openAssign', $leg->id)
            ->assertSet('assignPayOnly', true)
            // Never asked, and nothing is assumed for him: not even his usual amount.
            ->assertSet('assignDriverPay', '')
            ->assertSet('assignDriverAnswer', '');
        $html = $this->dialog($panel);
        $this->assertSame(1, substr_count($html, 'data-pay-question='));
        $this->assertStringContainsString('We pay Driver One for this trip (BD)', $html);

        $panel->call('saveAssign')->assertHasErrors('assignDriverPay');
        $panel->set('assignDriverPay', '20')->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame(20.0, $leg->driver_payment);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->driver_pay_answer);
        $this->assertSame(
            'What we pay corrected on a locked trip by Owner One: Driver One: 20 BD (was: no answer).',
            ActivityLog::query()->where('action', 'booking_corrected')->sole()->description,
        );
    }

    public function test_a_closed_trip_with_the_other_companys_own_driver_asks_for_the_company_alone(): void
    {
        $theirs = $this->salariedDriver('Driver Three');
        $leg = $this->putInAnotherCompanysCar($this->trip(), 'Company A', '40', $theirs, 'theirs');
        $leg->forceFill(['status' => LimoLeg::STATUS_COMPLETED, 'completed_at' => now()->subDays(3)])->saveQuietly();
        $this->actingAs($this->owner());

        $panel = $this->panel($leg)->call('openAssign', $leg->id)->assertSet('assignPayOnly', true);
        $html = $this->dialog($panel);
        $this->assertSame(1, substr_count($html, 'data-pay-question='));
        $this->assertStringContainsString('data-pay-question="company"', $html);
        $this->assertStringContainsString('data-their-driver-note', $html);

        $panel->set('assignOutsideCost', '45')->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame(45.0, $leg->outside_cost);
        $this->assertSame(LimoLeg::PAY_NOTHING, $leg->driver_pay_answer);
        $this->assertSame(
            'What we pay corrected on a locked trip by Owner One: Company A: 45 BD (was: 40 BD).',
            ActivityLog::query()->where('action', 'booking_corrected')->sole()->description,
        );
    }

    public function test_a_closed_trip_with_nobody_to_pay_does_not_open(): void
    {
        $leg = $this->closedTrip(['car_id' => $this->car()->id, 'vehicle' => 'Car One']);
        $this->actingAs($this->owner());

        $this->panel($leg)
            ->assertDontSeeHtml('data-crew-pay')
            ->call('openAssign', $leg->id)
            ->assertSet('assigningId', null)
            ->assertSet('notice', 'That trip is closed, and nobody on it is paid for it: no other company and no driver from the list.');
    }

    public function test_the_bookings_list_offers_it_to_the_owner_alone(): void
    {
        $leg = $this->closedTrip(['vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A']);

        $this->assertStringNotContainsString('data-correct-pay', Livewire::test(Bookings::class)->set('tab', 'completed')->html());

        $this->actingAs($this->owner());
        $list = Livewire::test(Bookings::class)->set('tab', 'completed');
        $this->assertStringContainsString('data-correct-pay', $list->html());
        $list->call('openAssign', $leg->id)->assertSet('assignPayOnly', true);
        $this->assertStringContainsString('data-assign-box="pay"', $list->html());
    }

    public function test_a_box_left_open_while_the_trip_closed_or_opened_again_saves_nothing(): void
    {
        // Operations has the full box open; the trip closes meanwhile.
        $leg = $this->trip();
        $car = $this->car();
        $panel = $this->panel($leg)->call('openAssign', $leg->id)->set('assignCar', (string) $car->id);
        $leg->forceFill(['status' => LimoLeg::STATUS_COMPLETED, 'completed_at' => now()->subDays(3)])->saveQuietly();

        $panel->call('saveAssign')
            ->assertSet('assigningId', null)
            ->assertSet('notice', 'That trip is closed — its car and driver can no longer be changed.');
        $this->assertNull($leg->fresh()?->car_id);

        // The owner has the money box open; the trip is opened again meanwhile.
        $closed = $this->closedTrip(['vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A'], '50002');
        $this->actingAs($this->owner());
        $panel = $this->panel($closed)->call('openAssign', $closed->id)
            ->assertSet('assignPayOnly', true)
            ->set('assignOutsideCost', '65');
        $closed->forceFill(['status' => LimoLeg::STATUS_ACTIVE, 'completed_at' => null])->saveQuietly();

        $panel->call('saveAssign')
            ->assertSet('assigningId', null)
            ->assertSet('notice', 'That trip is open again. Open it once more to change it.');
        $this->assertNull($closed->fresh()?->outside_cost);
    }

    public function test_the_browser_cannot_set_what_decides_the_boxs_rules(): void
    {
        $leg = $this->closedTrip(['vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A']);
        $other = $this->trip([], '50002');
        $this->actingAs($this->owner());

        $locked = [
            'assignPayOnly' => false,       // would turn the money box into the full one
            'assigningId' => $other->id,    // would point it at another trip
            'assignWho' => 'own',           // would skip the question before a company is taken off
            'assignClearConfirmed' => true, // would answer that question Yes
            'assignAskSwitch' => '',
        ];
        foreach ($locked as $property => $value) {
            $panel = $this->panel($leg)->call('openAssign', $leg->id);
            try {
                $panel->set($property, $value);
                $this->fail($property . ' can be set from the browser.');
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_every_action_checks_the_right_to_change_trips_again(): void
    {
        $leg = $this->putInAnotherCompanysCar($this->trip(), 'Company A', '40', $this->salariedDriver(), 'ours');
        $saved = $leg->getAttributes();

        // May open the screen, may not change trips.
        ModelAccess::query()->create([
            'name' => 'test:read-only', 'model' => 'limousine.booking', 'group_id' => null,
            'perm_read' => true, 'perm_write' => false, 'perm_create' => false, 'perm_unlink' => false,
        ]);
        $this->actingAs(User::factory()->create(['name' => 'Reader One']));

        foreach ([
            ['openAssign', $leg->id],
            ['chooseWho', 'own'],
            ['confirmSwitch'],
            ['cancelSwitch'],
            ['addOutsideCompany', 'Company Z'],
            ['releaseAssignedDriver'],
            ['saveAssign'],
        ] as $action) {
            $this->panel($leg)->call(...$action)->assertForbidden();
        }

        $this->assertSame($saved, $leg->fresh()?->getAttributes());
        $this->assertNull(LimoOutsideCompany::forName('Company Z'));
    }

    // ── One list of companies, from the names already typed ────────────

    public function test_the_list_is_built_from_the_names_already_typed_and_the_trips_are_left_as_they_were(): void
    {
        // Trips from before the list existed: the name as each person typed it.
        $typed = ['Company A', 'company a', 'company a', 'COMPANY  A.', 'Company B', 'Company B.', 'Co. B', '  ', null];
        $old = [];
        foreach ($typed as $i => $name) {
            $old[] = $this->trip([
                'vehicle' => 'Car, white, 1001', 'outside_company' => $name, 'outside_cost' => $name === 'Company A' ? 35 : null,
            ], (string) (51000 + $i));
        }
        $before = array_map(static fn (LimoLeg $leg): array => $leg->getAttributes(), $old);
        $this->assertSame(0, LimoOutsideCompany::query()->count());

        (require base_path(self::LIST_MIGRATION))->up();

        // One entry per name once capitals, spaces and dots are ignored, under
        // the spelling used most (the latest one when two are used equally).
        // "Co. B" is another name: nothing is merged further than that.
        $this->assertSame(
            ['Co. B' => 'cob', 'Company B.' => 'companyb', 'company a' => 'companya'],
            LimoOutsideCompany::query()->orderBy('name')->pluck('name_key', 'name')->all(),
        );

        // The trips are exactly as they were: the typed text, no link, no answer.
        foreach ($old as $i => $leg) {
            $now = $leg->fresh();
            $this->assertNotNull($now);
            $this->assertSame($before[$i], $now->getAttributes());
            $this->assertNull($now->outside_company_id);
            $this->assertNull($now->outside_cost_answer);
            $this->assertNull($now->driver_pay_answer);
            $this->assertNull($now->their_driver);
        }

        // Run again (a second deploy): nothing is added twice.
        (require base_path(self::LIST_MIGRATION))->up();
        $this->assertSame(3, LimoOutsideCompany::query()->count());
    }

    public function test_a_new_name_is_added_on_the_spot_and_one_already_there_is_chosen_not_doubled(): void
    {
        $leg = $this->trip();

        $panel = $this->panel($leg)->call('openAssign', $leg->id)->call('chooseWho', 'outside');
        $html = $this->dialog($panel);
        $this->assertStringContainsString('data-company-picker', $html);
        $this->assertStringContainsString('data-new-company', $html);
        $this->assertStringContainsString('Which company?', $html);

        $panel->call('addOutsideCompany', 'Company A')
            ->assertHasNoErrors()
            ->assertSet('assignOutsideCompany', 'Company A')
            ->assertSet('assignCompanyNote', 'Company A was added to the list and chosen.')
            ->assertViewHas('companyOptions', [['value' => 'Company A', 'label' => 'Company A']]);
        $this->assertSame(1, LimoOutsideCompany::query()->count());
        $this->assertSame(1, ActivityLog::query()->where('subject', 'Other company Company A')->count());

        // The same name with other capitals, spaces and dots.
        $panel->call('addOutsideCompany', '  company  a. ')
            ->assertSet('assignOutsideCompany', 'Company A')
            ->assertSet('assignCompanyNote', 'Company A is already on the list, so it was chosen.');
        $this->assertSame(1, LimoOutsideCompany::query()->count());

        // A person is added the same way; no name is not a name.
        $panel->call('addOutsideCompany', 'Person One')->assertSet('assignOutsideCompany', 'Person One');
        $panel->call('addOutsideCompany', '   ')->assertHasErrors('assignOutsideCompany');
        $this->assertSame(2, LimoOutsideCompany::query()->count());
    }

    public function test_an_old_trip_keeps_its_typed_name_when_it_is_saved_again(): void
    {
        $driver = $this->salariedDriver();
        // Typed before the list existed, with what we pay them.
        $leg = $this->trip([
            'vehicle' => 'Car, white, 1001', 'outside_company' => 'company a.', 'outside_cost' => 35,
            'driver_id' => $driver->id, 'driver' => 'Driver Two', 'status' => LimoLeg::STATUS_ACTIVE,
        ]);
        $entry = LimoOutsideCompany::resolve('Company A');
        $saved = $leg->getAttributes();

        $box = $this->box($leg)
            // The picker shows the name the list carries for it.
            ->assertSet('assignWho', 'outside')
            ->assertSet('assignOutsideCompany', 'Company A')
            // The amount on the trip is shown as the answer it was.
            ->assertSet('assignOutsideCost', '35')
            ->assertSet('assignOutsideAnswer', LimoLeg::PAY_AMOUNT)
            // Nobody ever said whose driver he is.
            ->assertSet('assignTheirDriver', '');

        // Looking changes nothing.
        $box->call('closeAssign');
        $this->assertSame($saved, $leg->fresh()?->getAttributes());

        $this->box($leg)->set('assignTheirDriver', 'ours')->call('saveAssign')->assertHasNoErrors();

        $leg->refresh();
        $this->assertSame('company a.', $leg->outside_company);
        $this->assertSame($entry->id, $leg->outside_company_id);
        $this->assertSame(35.0, $leg->outside_cost);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->outside_cost_answer);
        $this->assertFalse($leg->their_driver);
        $this->assertSame([], $this->tripLog($leg));
    }

    public function test_an_old_trip_with_no_cost_must_be_answered_before_it_is_saved_again(): void
    {
        $leg = $this->trip(['vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A']);

        $box = $this->box($leg)
            ->assertSet('assignOutsideCost', '')
            ->assertSet('assignOutsideAnswer', '')
            ->set('assignOutsideCar', 'Car, black, 1002')
            ->call('saveAssign')
            ->assertHasErrors('assignOutsideCost');
        $this->assertSame('Car, white, 1001', $leg->fresh()?->vehicle);

        $box->set('assignOutsideAnswer', LimoLeg::PAY_NOT_AGREED)->call('saveAssign')->assertHasNoErrors();
        $this->assertSame('Car, black, 1002', $leg->fresh()->vehicle);
        $this->assertSame(LimoLeg::PAY_NOT_AGREED, $leg->fresh()->outside_cost_answer);
    }

    /**
     * Which company it is, the list decides. A trip linked to an entry is in
     * that company's car however its own text is spelt (a database that
     * ignores accents finds one entry for two spellings): picking that entry
     * is not "another company". The text stays, and nothing is logged as
     * changed.
     */
    public function test_the_same_list_entry_under_another_spelling_is_the_same_company(): void
    {
        $entry = LimoOutsideCompany::resolve('Company A');
        $leg = $this->trip(['vehicle' => 'Car, white, 1001', 'outside_company' => 'Compañy A', 'outside_cost' => 35]);
        $leg->forceFill(['outside_company_id' => $entry->id, 'outside_cost_answer' => LimoLeg::PAY_AMOUNT])->saveQuietly();
        // To this code's own comparison the two spellings are two names.
        $this->assertNotSame(LimoOutsideCompany::keyFor('Compañy A'), LimoOutsideCompany::keyFor('Company A'));
        $asked = ['pay_driver' => false, 'company_answer' => LimoLeg::PAY_AMOUNT, 'their_driver' => null, 'driver_answer' => '', 'clear_confirmed' => false];

        $result = app(TripCrew::class)->assign(
            $leg, null, null, '', false,
            ['company' => 'Company A', 'car' => 'Car, black, 1002', 'cost' => '35'],
            $asked,
        );

        $this->assertSame([], $result['errors']);
        $leg->refresh();
        $this->assertSame('Compañy A', $leg->outside_company);
        $this->assertSame($entry->id, $leg->outside_company_id);
        $this->assertSame('Car, black, 1002', $leg->vehicle);
        $this->assertSame(35.0, $leg->outside_cost);
        $this->assertSame([], $this->tripLog($leg));
        $this->assertSame(1, LimoOutsideCompany::query()->count());

        // Another entry IS another company: said, and written down.
        $result = app(TripCrew::class)->assign(
            $leg, null, null, '', false,
            ['company' => 'Company B', 'car' => 'Car, black, 1002', 'cost' => '50'],
            $asked,
        );

        $this->assertSame([], $result['errors']);
        $leg->refresh();
        $this->assertSame('Company B', $leg->outside_company);
        $this->assertSame(LimoOutsideCompany::forName('Company B')?->id, $leg->outside_company_id);
        $this->assertSame(['Other company changed to Company B. Was: Compañy A, we pay them: 35 BD.'], $this->tripLog($leg));
    }

    public function test_the_list_takes_arabic_names_and_names_without_letters_and_an_empty_table_is_fine(): void
    {
        // No trips at all (a new database): nothing to do, and nothing breaks.
        $this->assertSame(0, LimoLeg::query()->count());
        (require base_path(self::LIST_MIGRATION))->up();
        $this->assertSame(0, LimoOutsideCompany::query()->count());

        $typed = ['شركة النور', 'شركة النور', 'شركة  النور.', 'شركة الأمل', '-', '-', '.', '123', ' 123 '];
        foreach ($typed as $i => $name) {
            $this->trip(['vehicle' => 'Car, white, 1001', 'outside_company' => $name], (string) (52000 + $i));
        }

        (require base_path(self::LIST_MIGRATION))->up();

        // Arabic names are compared like any other (spaces and dots aside). A
        // name with no letter or digit in it is still a name, one entry each;
        // one made of digits alone is kept as text.
        $this->assertSame(
            [
                ['شركة النور', 'شركةالنور'],
                ['شركة الأمل', 'شركةالأمل'],
                ['-', '-'],
                ['.', '.'],
                ['123', '123'],
            ],
            LimoOutsideCompany::query()->orderBy('id')->get()
                ->map(static fn (LimoOutsideCompany $entry): array => [$entry->name, $entry->name_key])->all(),
        );

        // Each is found again by the name as typed, and added once only.
        $this->assertSame('شركة النور', LimoOutsideCompany::forName(' شركة  النور ')?->name);
        $this->assertSame('-', LimoOutsideCompany::resolve('-')->name);
        (require base_path(self::LIST_MIGRATION))->up();
        $this->assertSame(5, LimoOutsideCompany::query()->count());
    }

    // ── "Commission" is for the person who brought the job ─────────────

    public function test_the_box_never_calls_what_we_pay_a_commission(): void
    {
        LimoOutsideCompany::resolve('Company A');
        $leg = $this->trip();
        $perTrip = $this->perTripDriver(15.0);

        $panel = $this->panel($leg)->call('openAssign', $leg->id)
            ->set('assignCar', (string) $this->car()->id)
            ->set('assignDriver', (string) $perTrip->id);
        $this->assertStringContainsString('data-driver-pay', $this->dialog($panel));
        $this->assertStringNotContainsStringIgnoringCase('commission', $this->dialog($panel));

        $panel->call('chooseWho', 'outside')->set('assignOutsideCompany', 'Company A')->set('assignTheirDriver', 'ours');
        $this->assertSame(2, substr_count($this->dialog($panel), 'data-pay-question='));
        $this->assertStringNotContainsStringIgnoringCase('commission', $this->dialog($panel));

        // The money box on a closed trip.
        $closed = $this->closedTrip([
            'vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A',
            'driver_id' => $this->salariedDriver()->id, 'driver' => 'Driver Two',
        ], '50002');
        $this->actingAs($this->owner());
        $panel = $this->panel($closed)->call('openAssign', $closed->id);
        $this->assertSame(2, substr_count($this->dialog($panel), 'data-pay-question='));
        $this->assertStringNotContainsStringIgnoringCase('commission', $this->dialog($panel));
    }

    public function test_the_booking_form_keeps_commission_for_the_person_who_brought_the_job(): void
    {
        Livewire::test(BookingForm::class)
            ->assertSeeHtml('data-trip-commission')
            ->assertSee('Commission for the person who brought this job')
            ->assertSee('What we pay a driver or another company for the trip is not typed here: it is asked in Assign car & driver.');
    }

    // ── What was added for the driver after the trip ───────────────────

    public function test_an_extra_added_for_the_driver_after_the_trip_keeps_the_answer_true(): void
    {
        $user = $this->desk;
        $extra = static fn (float $forDriver): array => [
            'kind' => 'other', 'description' => 'Waiting', 'quantity' => 1.0, 'amount' => 6.0,
            'driver_extra' => $forDriver, 'extra_id' => null, 'note' => null,
        ];
        $car = $this->car();

        // "Nothing to pay" was the answer; with an extra there is something to pay.
        $perTrip = $this->perTripDriver(15.0);
        $nothing = $this->trip([
            'status' => LimoLeg::STATUS_COMPLETED, 'start_at' => now()->subHours(6), 'car_id' => $car->id, 'vehicle' => 'Car One',
            'driver_id' => $perTrip->id, 'driver' => 'Driver One', 'driver_payment' => 0, 'driver_pay_answer' => LimoLeg::PAY_NOTHING,
        ], '50010');
        $nothing->forceFill(['completed_at' => now()->subHours(2)])->saveQuietly();
        app(TripAdditions::class)->addCharge($nothing, $extra(4.0), $user);
        $nothing->refresh();
        $this->assertSame(4.0, $nothing->driver_payment);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $nothing->driver_pay_answer);

        // "Not agreed yet" stays not agreed: the extra is kept beside it, the
        // box says so, and saving the box again does not wipe it.
        $open = $this->trip([
            'status' => LimoLeg::STATUS_COMPLETED, 'start_at' => now()->subHours(6), 'car_id' => $car->id, 'vehicle' => 'Car One',
            'driver_id' => $perTrip->id, 'driver' => 'Driver One', 'driver_pay_answer' => LimoLeg::PAY_NOT_AGREED,
        ], '50011');
        $open->forceFill(['completed_at' => now()->subHours(2)])->saveQuietly();
        app(TripAdditions::class)->addCharge($open, $extra(5.0), $user);
        $open->refresh();
        $this->assertSame(5.0, $open->driver_payment);
        $this->assertSame(LimoLeg::PAY_NOT_AGREED, $open->driver_pay_answer);

        $box = $this->box($open)
            ->assertSet('assignDriverAnswer', LimoLeg::PAY_NOT_AGREED)
            ->assertSet('assignDriverPay', '');
        $this->assertStringContainsString('5 BD was added for him after the trip.', $box->html());
        $box->call('saveAssign')->assertHasNoErrors();
        $open->refresh();
        $this->assertSame(5.0, $open->driver_payment);
        $this->assertSame(LimoLeg::PAY_NOT_AGREED, $open->driver_pay_answer);
    }
}
