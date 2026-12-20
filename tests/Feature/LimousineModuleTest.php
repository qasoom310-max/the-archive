<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Business\Features;
use App\Erp\Enums\ModuleState;
use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Erp\Settings\SettingManager;
use App\Models\Ir\IrModel;
use App\Models\Ir\IrModule;
use App\Models\User;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\Limousine\Http\Controllers\LimoReportExportController;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\Bookings;
use Modules\Limousine\Livewire\LimoHome;
use Modules\Limousine\Livewire\QuotationForm;
use Modules\Limousine\Livewire\Reports;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoInvoice;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoLocation;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Models\LimoReceipt;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

final class LimousineModuleTest extends TestCase
{
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        app(SettingManager::class)->flush();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    private function install(): void
    {
        app(ModuleManager::class)->install('limousine');
    }

    /** An available car in the shared Rent A Car fleet (valid papers). */
    private function availableCar(string $name = 'Sedan A', bool $outside = false): Vehicle
    {
        return Vehicle::query()->create([
            'name' => $name, 'daily_rate' => 10, 'active' => true, 'is_outside' => $outside,
            'status' => Vehicle::STATUS_AVAILABLE,
            'registration_expiry' => now()->addYear(),
            'insurance_expiry' => now()->addYear(),
        ]);
    }

    public function test_install_creates_schema_and_registers_models(): void
    {
        $this->install();

        $this->assertSame(ModuleState::Installed, IrModule::query()->where('name', 'limousine')->sole()->state);

        foreach (['limo_locations', 'limo_bookings'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing {$table}");
        }
        // Customers are now shared with Rent A Car: the per-app table is merged
        // into the shared store and removed.
        $this->assertTrue(Schema::hasTable('rental_customers'));
        $this->assertFalse(Schema::hasTable('limo_customers'));

        $this->assertEqualsCanonicalizing(
            ['limousine.customer', 'limousine.driver', 'limousine.location', 'limousine.extra', 'limousine.agent', 'limousine.booking', 'limousine.quotation', 'limousine.invoice', 'limousine.receipt', 'limousine.expense', 'limousine.petty_cash', 'limousine.money_to_pay', 'limousine.coupon'],
            IrModel::query()->where('module', 'limousine')->pluck('model')->all(),
        );
        foreach (['limo_quotations', 'limo_invoices', 'limo_receipts', 'limo_expenses'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing {$table}");
        }
    }

    public function test_reports_net_collected_against_expenses_and_export(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Zain']);
        LimoBooking::query()->create([
            'customer_id' => $customer->id, 'status' => LimoBooking::STATUS_COMPLETED,
            'pickup_at' => '2026-06-10 09:00:00', 'fare' => 30,
        ]);
        $invoice = LimoInvoice::query()->create(['customer_id' => $customer->id, 'issue_date' => '2026-06-10', 'total' => 30]);
        LimoReceipt::query()->create(['invoice_id' => $invoice->id, 'customer_id' => $customer->id, 'date' => '2026-06-10', 'amount' => 30, 'method' => 'cash']);
        LimoExpense::query()->create(['date' => '2026-06-11', 'category' => 'fuel', 'amount' => 12]);

        // Summary nets collected (30) minus expenses (12) = 18.
        Livewire::test(Reports::class)
            ->set('from', '2026-06-01')
            ->set('to', '2026-06-30')
            ->assertOk()
            ->assertSee('Net')
            ->set('tab', 'customers')->assertSee('Zain');

        // CSV export streams the in-range booking (routes aren't mounted in the
        // test harness — invoke the controller directly).
        $response = (new LimoReportExportController())(
            Request::create('/x', 'GET', ['from' => '2026-06-01', 'to' => '2026-06-30']),
        );
        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();
        $this->assertStringContainsString('Zain', $csv);
    }

    public function test_quotation_converts_then_booking_invoices_and_settles(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Noor']);

        // Quotation → booking.
        $quote = LimoQuotation::query()->create([
            'customer_id' => $customer->id, 'pickup_at' => now()->addDay(), 'fare' => 25,
        ]);
        $booking = $quote->convertToBooking();
        $this->assertSame(LimoQuotation::STATUS_CONVERTED, $quote->fresh()->status);
        $this->assertSame($booking->id, $quote->fresh()->booking_id);
        $this->assertEqualsWithDelta(25.0, $booking->fare, 0.001);

        // Booking → invoice (idempotent).
        $invoice = $booking->createInvoice();
        $this->assertEqualsWithDelta(25.0, $invoice->total, 0.001);
        $this->assertSame($invoice->id, $booking->createInvoice()->id);
        $this->assertSame(LimoInvoice::STATUS_UNPAID, $invoice->status);

        // Receipt settles it and flags the booking paid.
        LimoReceipt::query()->create([
            'invoice_id' => $invoice->id, 'customer_id' => $customer->id,
            'date' => now(), 'amount' => 25, 'method' => 'cash',
        ]);
        $this->assertSame(LimoInvoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->fresh()->payment_status);
    }

    public function test_quotation_saves_transfer_and_chauffeur_legs_with_a_grand_total(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'LineCo']);
        $carA = $this->availableCar('Sedan A');
        $carB = $this->availableCar('SUV B', outside: true);

        Livewire::test(QuotationForm::class)
            ->set('customer_id', $customer->id)
            ->set('requested_by', 'Sara')
            // prepared_by is stamped from the signed-in user, not typed.
            // Leg 1 (seeded) — transfer, flat 45.
            ->set('legs.0.service_type', 'transfer')
            ->set('legs.0.from_location', 'Bahrain Airport')
            ->set('legs.0.to_location', 'Manama')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', '2026-07-05T09:00')
            ->set('legs.0.car_id', $carA->id)
            ->set('legs.0.rate', 45)
            ->set('legs.0.car_details', 'Sedan')
            ->set('legs.0.rate_basis', 'trip')
            // Leg 2 — chauffeur 8h/day × 4 days at 10/hr = 320.
            ->call('addLeg')
            ->set('legs.1.service_type', 'chauffeur')
            ->set('legs.1.from_location', 'Manama')
            ->set('legs.1.estimated_hours', '2')
            ->set('legs.1.start_at', '2026-07-06T09:00')
            ->set('legs.1.hours', 8)
            ->set('legs.1.days', 4)
            ->set('legs.1.car_id', $carB->id)
            ->set('legs.1.rate', 10)
            ->set('legs.1.car_details', 'Sedan')
            ->set('legs.1.rate_basis', 'hour')
            ->call('save')
            ->assertHasNoErrors();

        $quote = LimoQuotation::query()->with('legs')->latest('id')->first();
        $this->assertNotNull($quote);
        $this->assertCount(2, $quote->legs);
        $this->assertEqualsWithDelta(45.0, $quote->legs[0]->net_amount, 0.001);   // flat transfer
        $this->assertSame($carA->id, $quote->legs[0]->car_id);
        $this->assertStringContainsString('Sedan A', (string) $quote->legs[0]->vehicle); // label snapshot
        $this->assertEqualsWithDelta(320.0, $quote->legs[1]->net_amount, 0.001);  // 10 × 8 × 4
        $this->assertSame(4, $quote->legs[1]->days);
        $this->assertEqualsWithDelta(365.0, $quote->fare, 0.001);                 // grand total
        $this->assertNotNull($quote->reference);
    }

    public function test_only_available_cars_are_offered_on_a_leg(): void
    {
        $this->install();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $available = $this->availableCar('Free Car');
        $rented = $this->availableCar('Busy Car');
        $rented->update(['status' => Vehicle::STATUS_RENTED]); // in use in Rent A Car

        // A car with no paper dates entered is still offered (papers aren't required).
        $noPapers = Vehicle::query()->create([
            'name' => 'Papersless', 'daily_rate' => 10, 'active' => true,
            'status' => Vehicle::STATUS_AVAILABLE,
        ]);

        Livewire::test(QuotationForm::class)
            ->assertViewHas('carOptions', function (array $opts) use ($available, $rented, $noPapers): bool {
                $ids = array_column($opts, 'value');

                return in_array($available->id, $ids, true)
                    && in_array($noPapers->id, $ids, true)
                    && ! in_array($rented->id, $ids, true);
            });
    }

    public function test_quotation_requires_sign_off_and_a_complete_leg(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'X']);

        Livewire::test(QuotationForm::class)
            ->set('customer_id', $customer->id)
            // requested_by blank; leg left empty (transfer needs from/to/start).
            // prepared_by is NOT among them: it is stamped from the signed-in
            // user, so it can never be the thing that is missing.
            // The car is deliberately NOT required: you quote a job before any
            // vehicle is assigned to it.
            ->call('save')
            ->assertHasErrors(['requested_by', 'legs.0.from_location', 'legs.0.to_location', 'legs.0.start_at'])
            ->assertHasNoErrors('prepared_by')
            ->assertHasNoErrors(['legs.0.car_id']);

        $this->assertSame(0, LimoQuotation::query()->count());
    }

    public function test_a_chauffeur_leg_requires_hours_and_days(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Y']);

        Livewire::test(QuotationForm::class)
            ->set('customer_id', $customer->id)
            ->set('requested_by', 'A')
            ->set('legs.0.service_type', 'chauffeur')
            ->set('legs.0.from_location', 'Manama')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', '2026-07-05T09:00')
            ->set('legs.0.car_id', $this->availableCar()->id)
            ->set('legs.0.rate', 10)
            ->set('legs.0.car_details', 'Sedan')
            // hours left blank
            ->call('save')
            ->assertHasErrors(['legs.0.hours']);
    }

    /**
     * The car itself is picked at dispatch, so on a booking the car details
     * line is what says which car the customer asked for — the queue has
     * nothing to send out without it. A quotation prices a service, not a
     * named car, so it stays optional there.
     */
    public function test_a_booking_must_say_which_car_was_asked_for(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Z']);

        $booking = fn (): \Livewire\Features\SupportTesting\Testable => Livewire::test(BookingForm::class)
            ->set('customer_id', $customer->id)
            ->set('pax_name', 'Guest')
            ->set('requested_by', 'Office')
            ->set('legs.0.service_type', 'transfer')
            ->set('legs.0.from_location', 'Airport')
            ->set('legs.0.to_location', 'Manama')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', '2026-07-05T09:00')
            ->set('legs.0.rate', 20)
            ->set('legs.0.rate_basis', 'trip');

        $booking()->call('save')->assertHasErrors(['legs.0.car_details']);
        $booking()->set('legs.0.car_details', 'Black GMC')->call('save')->assertHasNoErrors();

        $this->assertSame('Black GMC', LimoLeg::query()->latest('id')->sole()->vehicle_details);

        Livewire::test(QuotationForm::class)
            ->set('customer_id', $customer->id)
            ->set('requested_by', 'Office')
            ->set('legs.0.service_type', 'transfer')
            ->set('legs.0.from_location', 'Airport')
            ->set('legs.0.to_location', 'Manama')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', '2026-07-05T09:00')
            ->set('legs.0.rate', 20)
            ->set('legs.0.rate_basis', 'trip')
            ->call('save')
            ->assertHasNoErrors();
    }

    /** An imported trip recorded its car in `vehicle`, so editing it asks for nothing new. */
    public function test_an_imported_bookings_car_is_read_from_the_leg_it_was_stored_on(): void
    {
        $this->install();
        $booking = LimoBooking::query()->create([
            'customer_id' => LimoCustomer::query()->create(['name' => 'Old'])->id,
            'pickup_at' => '2026-07-05 09:00:00',
            'pax_name' => 'Guest', 'requested_by' => 'Office', 'prepared_by' => 'Office',
        ]);
        LimoLeg::query()->create([
            'legable_type' => LimoBooking::class, 'legable_id' => $booking->id,
            'sequence' => 1, 'status' => LimoLeg::STATUS_QUEUE,
            'estimated_hours' => 2,
            'start_at' => '2026-07-05 09:00:00',
            'from_location' => 'Airport', 'to_location' => 'Manama',
            'vehicle' => 'Sedan', 'rate' => 20, 'net_amount' => 20,
        ]);

        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->assertSet('legs.0.car_details', 'Sedan')
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_removing_a_leg_keeps_at_least_one(): void
    {
        $this->install();

        Livewire::test(QuotationForm::class)
            ->call('addLeg')
            ->assertCount('legs', 2)
            ->call('removeLeg', 1)
            ->assertCount('legs', 1)
            ->call('removeLeg', 0)
            ->assertCount('legs', 1); // never drops below one
    }

    public function test_booking_form_creates_from_legs_and_transitions_status(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $car = $this->availableCar('Lexus ES');

        Livewire::test(BookingForm::class)
            ->set('customer_id', $customer->id)
            ->set('pax_name', 'John Traveller')
            ->set('requested_by', 'Sara')
            // prepared_by is not set here on purpose: it is stamped from the
            // signed-in user and is #[Locked], so a client-side set is refused.
            ->set('payment_method', 'cash')
            ->set('advance', 5)
            ->set('legs.0.service_type', 'transfer')
            ->set('legs.0.from_location', 'Airport')
            ->set('legs.0.to_location', 'City Centre')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', '2026-07-01T14:30')
            ->set('legs.0.car_id', $car->id)
            ->set('legs.0.rate', 18.5)
            ->set('legs.0.car_details', 'Sedan')
            ->set('legs.0.rate_basis', 'trip')
            ->call('save')
            ->assertHasNoErrors();

        $booking = LimoBooking::query()->with('legs')->sole();
        $this->assertSame(LimoBooking::STATUS_QUEUE, $booking->status);
        $this->assertCount(1, $booking->legs);
        $this->assertEqualsWithDelta(18.5, $booking->fare, 0.001);       // grand total from legs
        $this->assertEqualsWithDelta(13.5, $booking->balanceDue(), 0.001); // 18.5 − 5 advance
        $this->assertSame('John Traveller', $booking->pax_name);
        $this->assertNotNull($booking->reference);

        // Status machine: confirm → start → complete; mark paid.
        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->call('confirm')->assertSet('status', LimoBooking::STATUS_CONFIRMED)
            ->call('start')->assertSet('status', LimoBooking::STATUS_ACTIVE)
            ->call('complete')->assertSet('status', LimoBooking::STATUS_COMPLETED)
            ->call('markPaid')->assertSet('payment_status', LimoBooking::PAYMENT_PAID);
    }

    public function test_a_booking_saves_without_a_car_and_the_car_is_required_only_to_start(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $car = $this->availableCar('Lexus ES');

        // Taken over the phone: no car assigned yet.
        Livewire::test(BookingForm::class)
            ->set('customer_id', $customer->id)
            ->set('requested_by', 'Sara')
            ->set('payment_method', 'cash')
            ->set('legs.0.service_type', 'transfer')
            ->set('legs.0.from_location', 'Airport')
            ->set('legs.0.to_location', 'City Centre')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', '2026-07-01T14:30')
            ->set('legs.0.rate', 18.5)
            ->set('legs.0.car_details', 'Sedan')
            ->set('legs.0.rate_basis', 'trip')
            ->call('save')
            ->assertHasNoErrors();

        $booking = LimoBooking::query()->with('legs')->sole();
        $this->assertNull($booking->legs->first()?->car_id);

        // Dispatching without a car is refused...
        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->call('start')
            ->assertHasErrors(['legs.0.car_id']);
        $this->assertSame(LimoBooking::STATUS_QUEUE, $booking->fresh()?->status);

        // ...and allowed once one is chosen.
        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->set('legs.0.car_id', $car->id)
            ->call('save')
            ->call('start')
            ->assertHasNoErrors();
        $this->assertSame(LimoBooking::STATUS_ACTIVE, $booking->fresh()?->status);
    }

    public function test_taking_the_full_fare_as_advance_marks_the_booking_paid(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $car = $this->availableCar('Lexus ES');

        // Enter a 25 BHD job and take 25 BHD at the counter. Nothing is owed,
        // so it must not still read "unpaid".
        Livewire::test(BookingForm::class)
            ->set('customer_id', $customer->id)
            ->set('requested_by', 'Sara')
            ->set('payment_method', 'cash')
            ->set('advance', 25)
            ->set('legs.0.service_type', 'transfer')
            ->set('legs.0.from_location', 'Airport')
            ->set('legs.0.to_location', 'City')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', '2026-08-27T17:00')
            ->set('legs.0.rate', 25)
            ->set('legs.0.car_details', 'Sedan')
            ->set('legs.0.rate_basis', 'trip')
            ->call('save')
            ->assertHasNoErrors();

        $booking = LimoBooking::query()->sole();
        $this->assertEqualsWithDelta(0.0, $booking->balanceDue(), 0.001);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);
        unset($car);
    }

    public function test_a_two_leg_round_trip_paid_in_full_is_marked_paid(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Qassim']);

        // The reported case: airport → home (13) and home → airport (12), with
        // 25 taken up front. The fare is the SUM of the legs, so the advance
        // has to be compared against the recalculated total, not a leg.
        Livewire::test(BookingForm::class)
            ->set('customer_id', $customer->id)
            ->set('requested_by', 'Sara')
            ->set('payment_method', 'cash')
            ->set('advance', 25)
            ->set('legs.0.service_type', 'transfer')
            ->set('legs.0.from_location', 'Bahrain Airport')
            ->set('legs.0.to_location', 'Home')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', '2026-08-27T17:00')
            ->set('legs.0.rate', 13)
            ->set('legs.0.car_details', 'Sedan')
            ->set('legs.0.rate_basis', 'trip')
            ->call('addLeg')
            ->set('legs.1.service_type', 'transfer')
            ->set('legs.1.from_location', 'Home')
            ->set('legs.1.to_location', 'Bahrain Airport')
            ->set('legs.1.estimated_hours', '2')
            ->set('legs.1.start_at', '2026-08-27T18:00')
            ->set('legs.1.rate', 12)
            ->set('legs.1.car_details', 'Sedan')
            ->set('legs.1.rate_basis', 'trip')
            ->call('save')
            ->assertHasNoErrors();

        $booking = LimoBooking::query()->sole();
        $this->assertEqualsWithDelta(25.0, $booking->fare, 0.001);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->payment_status);
    }

    public function test_existing_bookings_already_settled_are_backfilled_as_paid(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);

        // Rows as they sit on file today: written before the advance meant
        // anything, so they read "unpaid" despite nothing being owed.
        $settled = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'fare' => 25, 'advance' => 25,
            'payment_status' => LimoBooking::PAYMENT_UNPAID,
        ]);
        $deposit = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'fare' => 25, 'advance' => 10,
            'payment_status' => LimoBooking::PAYMENT_UNPAID,
        ]);
        $unpriced = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'fare' => 0, 'advance' => 0,
            'payment_status' => LimoBooking::PAYMENT_UNPAID,
        ]);

        // The migration file returns its (anonymous) migration instance.
        $migration = require __DIR__ . '/../../Modules/Limousine/database/migrations/2026_08_27_950014_backfill_paid_bookings_from_advance.php';
        $migration->up();

        $this->assertSame(LimoBooking::PAYMENT_PAID, $settled->fresh()?->payment_status);
        // A deposit is not settlement, and an unpriced booking isn't "paid".
        $this->assertSame(LimoBooking::PAYMENT_UNPAID, $deposit->fresh()?->payment_status);
        $this->assertSame(LimoBooking::PAYMENT_UNPAID, $unpriced->fresh()?->payment_status);
    }

    public function test_a_part_payment_is_still_unpaid(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);

        // A deposit is not settlement.
        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'fare' => 25, 'advance' => 10,
        ]);
        $booking->syncPaymentFromAdvance();

        $this->assertSame(LimoBooking::PAYMENT_UNPAID, $booking->fresh()?->payment_status);
    }

    public function test_lowering_the_advance_makes_the_booking_owe_again(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'fare' => 25, 'advance' => 25,
        ]);
        $booking->syncPaymentFromAdvance();
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->fresh()?->payment_status);

        // Correcting a mistyped advance must put the balance back.
        $booking->advance = 5;
        $booking->save();
        $booking->syncPaymentFromAdvance();

        $this->assertSame(LimoBooking::PAYMENT_UNPAID, $booking->fresh()?->payment_status);
    }

    public function test_a_booking_settled_by_a_receipt_is_not_unmarked_by_the_advance(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'fare' => 25, 'advance' => 0,
        ]);
        $invoice = $booking->createInvoice();
        LimoReceipt::query()->create([
            'invoice_id' => $invoice->id, 'customer_id' => $customer->id,
            'date' => now(), 'amount' => 25, 'method' => 'cash',
        ]);
        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->fresh()?->payment_status);

        // That money never came through the advance field, so editing the
        // booking must not undo it.
        $booking->fresh()?->syncPaymentFromAdvance();

        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->fresh()?->payment_status);
    }

    /** A queued booking with one priced, car-assigned leg. */
    private function queueRow(): LimoBooking
    {
        $customer = LimoCustomer::query()->create(['name' => 'Sarah Almutairi']);
        $car = $this->availableCar('Suv');

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'qassim', 'notes' => 'Meet at gate 3',
            'fare' => 60, 'advance' => 40, 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => LimoLeg::TYPE_CHAUFFEUR,
            'from_location' => 'Bahrain Airport', 'to_location' => 'Bahrain',
            'start_at' => '2026-08-29 09:42:00', 'days' => 3, 'hours' => 8,
            'rate' => 60, 'rate_basis' => 'trip', 'net_amount' => 60,
            'car_id' => $car->id, 'vehicle' => 'Suv', 'status' => LimoLeg::STATUS_QUEUE,
        ]);

        return $booking;
    }

    public function test_the_queue_row_carries_every_column_the_office_needs(): void
    {
        $this->install();
        $this->queueRow();

        $row = app(\Modules\Limousine\Services\LimoQueueRows::class)->all('all', '', '')[0];

        $this->assertSame('Sarah Almutairi', $row['customer']);
        $this->assertSame('Bahrain Airport', $row['pickup']);
        $this->assertSame('Bahrain', $row['dropoff']);
        $this->assertSame('Suv', $row['vehicle']);
        $this->assertSame('qassim', $row['added_by']);
        $this->assertSame('Meet at gate 3', $row['comments']);
        $this->assertSame(__('Chauffeur'), $row['type']);

        // Amount is the LEG's; received and balance are the booking's, because
        // the customer settles the whole job rather than a leg of it.
        $this->assertEqualsWithDelta(60.0, $row['amount'], 0.001);
        $this->assertEqualsWithDelta(40.0, $row['received'], 0.001);
        $this->assertEqualsWithDelta(20.0, $row['balance'], 0.001);

        // A chauffeur booking holds the car for `days`, so it ends later than
        // it starts — a transfer would show the same instant for both.
        $this->assertStringContainsString('29-Aug-26', $row['from_date']);
        $this->assertStringContainsString('31-Aug-26', $row['to_date']);
    }

    public function test_the_queue_exports_render_in_every_format(): void
    {
        $this->install();
        $this->queueRow();

        // Module routes only mount on the boot AFTER install, so the controller
        // is invoked directly — the same workaround the report-export test uses.
        $controller = app(\Modules\Limousine\Http\Controllers\LimoQueueExportController::class);
        $request = Request::create('/x', 'GET', ['tab' => 'all']);

        // CSV — streamed, so the body has to be captured.
        ob_start();
        $controller->csv($request)->sendContent();
        $body = (string) ob_get_clean();
        $this->assertStringContainsString('Sarah Almutairi', $body);
        $this->assertStringContainsString('Bahrain Airport', $body);
        $this->assertStringContainsString("\xEF\xBB\xBF", $body, 'needs a BOM so Excel reads Arabic correctly');

        // Excel is a real xlsx: check the zip signature rather than the bytes.
        ob_start();
        $controller->excel($request)->sendContent();
        $xlsx = (string) ob_get_clean();
        $this->assertStringStartsWith('PK', $xlsx);

        // PDF likewise.
        $this->assertStringStartsWith('%PDF', $controller->pdf($request)->getContent() ?: '');

        // Print is an ordinary HTML page.
        $html = $controller->print($request)->render();
        $this->assertStringContainsString('Sarah Almutairi', $html);
        $this->assertStringContainsString('Suv', $html);
    }

    public function test_the_queue_search_matches_reference_customer_and_route(): void
    {
        $this->install();
        $this->queueRow(); // Sarah Almutairi · Bahrain Airport → Bahrain · Suv

        $other = LimoCustomer::query()->create(['name' => 'Someone Else']);
        $booking = LimoBooking::query()->create([
            'customer_id' => $other->id, 'pax_name' => 'Zed', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Riffa',
            'to_location' => 'Muharraq', 'start_at' => now(), 'days' => 1,
            'rate' => 5, 'rate_basis' => 'trip', 'status' => LimoLeg::STATUS_QUEUE,
        ]);

        $rows = app(\Modules\Limousine\Services\LimoQueueRows::class);

        $this->assertCount(2, $rows->all('all', '', '', ''));
        // Customer name, route and passenger all reach the same row.
        $this->assertCount(1, $rows->all('all', '', '', 'Sarah'));
        $this->assertCount(1, $rows->all('all', '', '', 'Riffa'));
        $this->assertCount(1, $rows->all('all', '', '', 'Zed'));
        $this->assertSame('Sarah Almutairi', $rows->all('all', '', '', 'Airport')[0]['customer']);
        $this->assertCount(0, $rows->all('all', '', '', 'nothing-matches-this'));
    }

    /**
     * A number typed with its country code and spaces matched nothing: the
     * search compared it letter for letter with "0796781946". Phones match
     * on their digits now — the customer's own number as well as the
     * passenger's.
     */
    public function test_the_queue_search_finds_a_phone_however_it_is_typed(): void
    {
        $this->install();
        $jordan = LimoCustomer::query()->create(['name' => 'Rami Haddad', 'phone' => '0796781946']);
        $kuwait = LimoCustomer::query()->create(['name' => 'Fahad Al Mutairi', 'phone' => '+96594033227']);
        foreach ([[$jordan, null], [$kuwait, '+965 9403 3227']] as [$customer, $pax]) {
            $booking = LimoBooking::query()->create([
                'customer_id' => $customer->id, 'pax_name' => 'X', 'pax_contact' => $pax,
                'requested_by' => 'S', 'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
            ]);
            $booking->legs()->create([
                'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'A',
                'to_location' => 'B', 'start_at' => now(), 'days' => 1,
                'rate' => 5, 'rate_basis' => 'trip', 'status' => LimoLeg::STATUS_QUEUE,
            ]);
        }

        $rows = app(\Modules\Limousine\Services\LimoQueueRows::class);

        $this->assertSame(['Rami Haddad'], array_column($rows->all('all', '', '', '+962 7 9678 1946'), 'customer'));
        $this->assertSame(['Fahad Al Mutairi'], array_column($rows->all('all', '', '', '+965 9403 3227'), 'customer'));
        $this->assertSame(['Fahad Al Mutairi'], array_column($rows->all('all', '', '', '94033227'), 'customer'));
        // A short number is not a phone: no digits-only widening.
        $this->assertCount(0, $rows->all('all', '', '', '1946x'));
    }

    /** The customers list finds the same numbers. */
    public function test_the_customer_list_finds_a_phone_however_it_is_typed(): void
    {
        $this->install();
        LimoCustomer::query()->create(['name' => 'Rami Haddad', 'phone' => '0796781946']);
        LimoCustomer::query()->create(['name' => 'Someone Else', 'phone' => '33445566']);

        \Livewire\Livewire::test(\App\Livewire\Views\ListView::class, ['model' => LimoCustomer::class, 'modelKey' => 'limousine.customer'])
            ->set('search', '+962 7 9678 1946')
            ->assertSee('Rami Haddad')
            ->assertDontSee('Someone Else');
    }

    /** The advance is blank with a 0 placeholder, so typing never lands after a zero. */
    public function test_the_advance_starts_blank(): void
    {
        $this->install();

        \Livewire\Livewire::test(\Modules\Limousine\Livewire\BookingForm::class)
            ->assertSet('advance', '')
            ->assertSeeHtml('placeholder="0" wire:model.live="advance"');
    }

    public function test_the_queue_search_does_not_widen_the_status_filter(): void
    {
        // The sample trip is dated June 2026; Queue lists only trips still to come.
        \Illuminate\Support\Carbon::setTestNow('2026-06-01 08:00:00');
        $this->install();
        $this->queueRow(); // queued

        $rows = app(\Modules\Limousine\Services\LimoQueueRows::class);

        // The ORs are grouped, so a search cannot leak a queued row into the
        // Completed tab.
        $this->assertCount(1, $rows->all('queue', '', '', 'Sarah'));
        $this->assertCount(0, $rows->all('completed', '', '', 'Sarah'));
    }

    public function test_the_queue_exports_respect_the_current_filter(): void
    {
        // The sample trip is dated June 2026; Queue lists only trips still to come.
        \Illuminate\Support\Carbon::setTestNow('2026-06-01 08:00:00');
        $this->install();
        $this->queueRow();

        // The row is queued, so a Completed filter must return nothing —
        // an export is of what the user is looking at, not the whole table.
        $rows = app(\Modules\Limousine\Services\LimoQueueRows::class);
        $this->assertCount(1, $rows->all('queue', '', ''));
        $this->assertCount(0, $rows->all('completed', '', ''));
    }

    public function test_the_queue_exports_are_read_gated(): void
    {
        $this->install();
        $this->queueRow();

        // An export is a copy of the data, so it must not be a way around the
        // permission on the screen. A staff account with no limousine grant is
        // refused, exactly as it would be on the list itself.
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $controller = app(\Modules\Limousine\Http\Controllers\LimoQueueExportController::class);
        $request = Request::create('/x', 'GET', ['tab' => 'all']);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $controller->csv($request);
    }

    /** A booking brought over by the historical import, for the "live entry data" tests. */
    private function legacyImportedBooking(): LimoBooking
    {
        $customer = LimoCustomer::query()->create(['name' => 'Old System Co']);
        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'Legacy Pax',
            'fare' => 30, 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $booking->imported_at = now();
        $booking->save();
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Manama',
            'to_location' => 'Seef', 'start_at' => now(), 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'status' => LimoLeg::STATUS_QUEUE,
        ]);

        return $booking;
    }

    public function test_live_entry_data_excludes_bookings_brought_over_by_the_historical_import(): void
    {
        $this->install();
        $this->queueRow(); // live — Sarah Almutairi
        $this->legacyImportedBooking();

        $rows = app(\Modules\Limousine\Services\LimoQueueRows::class);

        $this->assertCount(2, $rows->all('', '', '', '', '', 'desc', false));
        $live = $rows->all('', '', '', '', '', 'desc', true);
        $this->assertCount(1, $live);
        $this->assertSame('Sarah Almutairi', $live[0]['customer']);
    }

    /**
     * The first historical import ran before `imported_at` existed, so its
     * rows carry no marker at all. Only the date tells them apart: a booking
     * created before 15 Sep is not live entry data.
     */
    public function test_live_entry_data_excludes_unmarked_bookings_from_before_the_cutover(): void
    {
        $this->install();
        $this->queueRow(); // live — Sarah Almutairi, created today
        $old = $this->legacyImportedBooking();
        $old->imported_at = null;
        $old->created_at = \Illuminate\Support\Carbon::parse('2026-09-14 23:00:00');
        $old->save();

        $live = app(\Modules\Limousine\Services\LimoQueueRows::class)->all('', '', '', '', '', 'desc', true);

        $this->assertCount(1, $live);
        $this->assertSame('Sarah Almutairi', $live[0]['customer']);
    }

    public function test_the_live_entry_data_button_downloads_only_live_bookings(): void
    {
        $this->install();
        $this->queueRow(); // live — Sarah Almutairi
        $this->legacyImportedBooking();

        $controller = app(\Modules\Limousine\Http\Controllers\LimoQueueExportController::class);
        $request = Request::create('/x', 'GET', ['live' => '1']);

        ob_start();
        $controller->csv($request)->sendContent();
        $body = (string) ob_get_clean();

        $this->assertStringContainsString('Sarah Almutairi', $body);
        $this->assertStringNotContainsString('Old System Co', $body);
    }

    /**
     * The live backup has to survive a delete-and-reimport: every detail the
     * printed columns don't carry (trip + receipt numbers, comments, who
     * entered it, when, a round trip's second leg, the linked car) comes back.
     */
    public function test_a_live_backup_restores_every_booking_detail_after_a_delete(): void
    {
        $this->install();
        $booking = $this->queueRow();
        $booking->legs()->create([
            'sequence' => 1, 'service_type' => LimoLeg::TYPE_TRANSFER,
            'from_location' => 'Bahrain', 'to_location' => 'Bahrain Airport',
            'start_at' => '2026-09-01 18:00:00', 'rate' => 20, 'rate_basis' => 'trip',
            'net_amount' => 20, 'status' => LimoLeg::STATUS_COMPLETED,
        ]);
        $booking->syncInvoice();
        app(\Modules\Limousine\Services\BookingPayments::class)->receive($booking->fresh(), 40, 'cash');
        $booking = $booking->fresh();

        $before = [
            'booking' => $booking->getAttributes(),
            'legs' => $booking->legs()->orderBy('sequence')->get()->map->getAttributes()->all(),
            'receipts' => LimoReceipt::query()->where('booking_id', $booking->id)->get()->map->getAttributes()->all(),
            'invoice' => LimoInvoice::query()->where('booking_id', $booking->id)->first()?->getAttributes(),
        ];
        $this->assertNotEmpty($before['receipts']);

        $controller = app(\Modules\Limousine\Http\Controllers\LimoQueueExportController::class);
        ob_start();
        $controller->csv(Request::create('/x', 'GET', ['live' => '1']))->sendContent();
        $csv = (string) ob_get_clean();
        $this->assertStringContainsString(\Modules\Limousine\Support\BookingSnapshot::HEADING, $csv);

        // "Delete everything".
        LimoReceipt::query()->delete();
        LimoInvoice::query()->delete();
        LimoLeg::query()->delete();
        LimoBooking::query()->delete();

        $path = tempnam(sys_get_temp_dir(), 'limo');
        file_put_contents((string) $path, $csv);
        $result = app(\Modules\Limousine\Support\BookingImporter::class)->import((string) $path);
        $this->assertSame(['imported' => 2, 'skipped' => 0], $result);

        $restored = LimoBooking::query()->sole();
        $this->assertSame($before['booking'], $restored->getAttributes());
        $this->assertSame($before['legs'], $restored->legs()->orderBy('sequence')->get()->map->getAttributes()->all());
        $this->assertSame($before['receipts'], LimoReceipt::query()->where('booking_id', $restored->id)->get()->map->getAttributes()->all());
        $this->assertSame($before['invoice'], LimoInvoice::query()->where('booking_id', $restored->id)->first()?->getAttributes());

        // Importing the same backup again changes nothing.
        $again = app(\Modules\Limousine\Support\BookingImporter::class)->import((string) $path);
        $this->assertSame(['imported' => 0, 'skipped' => 2], $again);
        $this->assertSame(1, LimoBooking::query()->count());
        @unlink((string) $path);
    }

    public function test_each_leg_gets_its_own_running_reference(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);

        $refs = [];
        foreach ([0, 1, 2] as $i) {
            $refs[] = $booking->legs()->create([
                'sequence' => $i, 'service_type' => 'transfer', 'from_location' => 'A',
                'to_location' => 'B', 'start_at' => now(), 'days' => 1, 'rate' => 1, 'rate_basis' => 'trip',
            ])->fresh()?->reference;
        }

        // Plain running numbers from 10000, unique, and ascending across legs.
        $this->assertCount(3, array_unique($refs));
        foreach ($refs as $ref) {
            $this->assertMatchesRegularExpression('/^\d+$/', (string) $ref);
            $this->assertGreaterThanOrEqual(LimoLeg::REFERENCE_START, (int) $ref);
        }
        $this->assertSame($refs, collect($refs)->sort()->values()->all());
    }

    public function test_editing_a_booking_keeps_each_legs_reference_and_status(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $car = $this->availableCar('Lexus ES');

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Airport',
            'to_location' => 'City', 'start_at' => now(), 'days' => 1, 'rate' => 10,
            'rate_basis' => 'trip', 'car_id' => $car->id, 'vehicle' => 'Lexus ES',
            'status' => LimoLeg::STATUS_CONFIRMED,
            'estimated_hours' => 2,
        ]);
        $ref = $leg->fresh()?->reference;

        // Re-saving the booking used to delete and recreate every leg, which
        // would issue a new reference and reset the leg's progress.
        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->set('legs.0.rate', 25)
            ->set('legs.0.car_details', 'Sedan')
            ->call('save')
            ->assertHasNoErrors();

        $after = $leg->fresh();
        $this->assertNotNull($after, 'the leg row must survive an edit');
        $this->assertSame($ref, $after->reference);
        $this->assertSame(LimoLeg::STATUS_CONFIRMED, $after->status);
        $this->assertSame($car->id, $after->car_id);       // assigned from the queue, not wiped
        $this->assertEqualsWithDelta(25.0, $after->rate, 0.001);
    }

    public function test_legs_move_through_the_queue_independently(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $car = $this->availableCar('Lexus ES');

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $one = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'A', 'to_location' => 'B',
            'start_at' => now(), 'days' => 1, 'rate' => 1, 'rate_basis' => 'trip',
            'car_id' => $car->id, 'status' => LimoLeg::STATUS_QUEUE,
        ]);
        $two = $booking->legs()->create([
            'sequence' => 1, 'service_type' => 'transfer', 'from_location' => 'B', 'to_location' => 'C',
            'start_at' => now(), 'days' => 1, 'rate' => 1, 'rate_basis' => 'trip',
            'status' => LimoLeg::STATUS_QUEUE,
        ]);

        // Leg 1 runs and finishes; leg 2 has not been touched.
        Livewire::test(Bookings::class)
            ->call('advanceLeg', $one->id, LimoLeg::STATUS_CONFIRMED)
            ->call('advanceLeg', $one->id, LimoLeg::STATUS_ACTIVE)
            ->call('advanceLeg', $one->id, LimoLeg::STATUS_COMPLETED);

        $this->assertSame(LimoLeg::STATUS_COMPLETED, $one->fresh()?->status);
        $this->assertSame(LimoLeg::STATUS_QUEUE, $two->fresh()?->status);

        // The booking summarises its legs, so it is still queued: one leg waiting
        // means the job as a whole is not finished.
        $this->assertSame(LimoBooking::STATUS_QUEUE, $booking->fresh()?->status);

        // Finish the second and the booking completes with it.
        Livewire::test(Bookings::class)
            ->call('advanceLeg', $two->id, LimoLeg::STATUS_COMPLETED);
        $this->assertSame(LimoBooking::STATUS_COMPLETED, $booking->fresh()?->status);
    }

    public function test_a_leg_cannot_start_without_a_car(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'A', 'to_location' => 'B',
            'start_at' => now(), 'days' => 1, 'rate' => 1, 'rate_basis' => 'trip',
            'car_id' => null, 'status' => LimoLeg::STATUS_CONFIRMED,
        ]);

        Livewire::test(Bookings::class)->call('advanceLeg', $leg->id, LimoLeg::STATUS_ACTIVE);

        $this->assertSame(LimoLeg::STATUS_CONFIRMED, $leg->fresh()?->status);
    }

    public function test_payment_stays_on_the_booking_and_covers_every_leg(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE, 'fare' => 40,
        ]);
        foreach ([0, 1] as $i) {
            $booking->legs()->create([
                'sequence' => $i, 'service_type' => 'transfer', 'from_location' => 'A', 'to_location' => 'B',
                'start_at' => now(), 'days' => 1, 'rate' => 20, 'rate_basis' => 'trip',
                'status' => LimoLeg::STATUS_QUEUE,
            ]);
        }

        // The customer settles the job, not a leg of it: one payment, and the
        // queue shows every leg of that booking as paid.
        Livewire::test(BookingForm::class, ['id' => $booking->id])->call('markPaid');

        $this->assertSame(LimoBooking::PAYMENT_PAID, $booking->fresh()?->payment_status);
        Livewire::test(Bookings::class)->assertSee(__('Paid'));
    }

    public function test_the_booking_form_never_offers_a_car(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $this->availableCar('Lexus ES');

        // Asserted on the binding, not the word "Car", which "Car details" shares.
        Livewire::test(BookingForm::class)->assertDontSeeHtml('legs.0.car_id');

        // ...and still absent once the booking exists, at every status.
        foreach ([LimoBooking::STATUS_QUEUE, LimoBooking::STATUS_CONFIRMED, LimoBooking::STATUS_ACTIVE] as $status) {
            $b = LimoBooking::query()->create([
                'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
                'prepared_by' => 'P', 'status' => $status,
            ]);
            Livewire::test(BookingForm::class, ['id' => $b->id])->assertDontSeeHtml('legs.0.car_id');
        }
    }

    public function test_a_car_is_assigned_from_the_bookings_queue(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $car = $this->availableCar('Lexus ES');

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'car_id' => null,
            'from_location' => 'Airport', 'to_location' => 'City', 'start_at' => now(),
            'days' => 1, 'rate' => 18.5, 'rate_basis' => 'trip',
        ]);

        // Assignment is per LEG, not per booking: legs run at different times
        // and are dispatched on their own.
        Livewire::test(Bookings::class)
            ->set('tab', 'queue')
            ->call('openAssign', $leg->id)
            ->assertSet('assigningId', $leg->id)
            ->set('assignCar', (string) $car->id)
            ->call('saveAssign')
            ->assertSet('assigningId', null);

        $saved = $leg->fresh();
        $this->assertSame($car->id, $saved?->car_id);
        // The label snapshot travels with it, so the leg still names its car
        // even if the fleet entry is renamed later.
        $this->assertNotNull($saved?->vehicle);
    }

    public function test_the_driver_list_is_shared_with_rent_a_car(): void
    {
        $this->install();

        // One store, two doors: a driver added in Rent A Car is dispatchable
        // from Limousine, and a correction in either is a correction in both.
        $fromRental = \Modules\Rental\Models\Driver::query()->create([
            'name' => 'Ali Hassan', 'phone' => '39001122', 'license_no' => 'L-1',
        ]);
        $this->assertSame('Ali Hassan', LimoDriver::query()->find($fromRental->id)?->name);

        $fromLimo = LimoDriver::query()->create(['name' => 'Yusuf Khan', 'phone' => '39003344']);
        $this->assertSame('Yusuf Khan', \Modules\Rental\Models\Driver::query()->find($fromLimo->id)?->name);

        // Same physical table, so a phone corrected once is corrected everywhere.
        $fromLimo->update(['phone' => '39009999']);
        $this->assertSame('39009999', \Modules\Rental\Models\Driver::query()->find($fromLimo->id)?->phone);
    }

    public function test_a_driver_is_assigned_per_leg_and_snapshotted(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $car = $this->availableCar('Lexus ES');
        $driver = LimoDriver::query()->create(['name' => 'Ali Hassan', 'phone' => '39001122']);

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $out = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Airport',
            'to_location' => 'Home', 'start_at' => now(), 'days' => 1, 'rate' => 13, 'rate_basis' => 'trip',
        ]);
        $back = $booking->legs()->create([
            'sequence' => 1, 'service_type' => 'transfer', 'from_location' => 'Home',
            'to_location' => 'Airport', 'start_at' => now()->addDay(), 'days' => 1, 'rate' => 12, 'rate_basis' => 'trip',
        ]);

        Livewire::test(Bookings::class)
            ->call('openAssign', $out->id)
            ->set('assignCar', (string) $car->id)
            ->set('assignDriver', (string) $driver->id)
            ->call('saveAssign');

        $saved = $out->fresh();
        $this->assertSame($driver->id, $saved?->driver_id);
        // Snapshotted like the vehicle, so the leg still says who drove it
        // after the driver leaves and their record is deactivated.
        $this->assertStringContainsString('Ali Hassan', (string) $saved?->driver);

        // The return leg runs another day and is dispatched separately.
        $this->assertNull($back->fresh()?->driver_id);
    }

    /** A queued leg with a car already on it, ready to be given a driver. */
    private function legAwaitingDriver(string $status = LimoLeg::STATUS_QUEUE): LimoLeg
    {
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $car = $this->availableCar('Lexus ES ' . uniqid());

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);

        return $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'A', 'to_location' => 'B',
            'start_at' => now(), 'days' => 1, 'rate' => 10, 'rate_basis' => 'trip',
            'car_id' => $car->id, 'vehicle' => 'Lexus ES', 'status' => $status,
        ]);
    }

    public function test_legs_crewed_before_the_rule_are_backfilled_to_active(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $car = $this->availableCar('Lexus ES');
        $driver = LimoDriver::query()->create(['name' => 'Ali Hassan']);

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);

        $leg = fn (int $i, ?int $carId, ?int $driverId, string $status) => $booking->legs()->create([
            'sequence' => $i, 'service_type' => 'transfer', 'from_location' => 'A', 'to_location' => 'B',
            'start_at' => now(), 'days' => 1, 'rate' => 1, 'rate_basis' => 'trip',
            'car_id' => $carId, 'driver_id' => $driverId, 'status' => $status,
        ]);

        // Crewed before the rule existed — should start.
        $crewed = $leg(0, $car->id, $driver->id, LimoLeg::STATUS_QUEUE);
        // Half-assigned — genuinely not dispatched.
        $carOnly = $leg(1, $car->id, null, LimoLeg::STATUS_QUEUE);
        $driverOnly = $leg(2, null, $driver->id, LimoLeg::STATUS_QUEUE);
        // Already finished — must not be dragged back onto the road.
        $done = $leg(3, $car->id, $driver->id, LimoLeg::STATUS_COMPLETED);

        $migration = require __DIR__ . '/../../Modules/Limousine/database/migrations/2026_08_28_950016_backfill_assigned_legs_to_active.php';
        $migration->up();

        $this->assertSame(LimoLeg::STATUS_ACTIVE, $crewed->fresh()?->status);
        $this->assertSame(LimoLeg::STATUS_QUEUE, $carOnly->fresh()?->status);
        $this->assertSame(LimoLeg::STATUS_QUEUE, $driverOnly->fresh()?->status);
        $this->assertSame(LimoLeg::STATUS_COMPLETED, $done->fresh()?->status);

        // The booking follows its legs: two are still waiting, so the job as a
        // whole is not active yet.
        $this->assertSame(LimoBooking::STATUS_QUEUE, $booking->fresh()?->status);
    }

    public function test_the_backfill_leaves_quotation_legs_alone(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $car = $this->availableCar('Lexus ES');
        $driver = LimoDriver::query()->create(['name' => 'Ali Hassan']);

        // A quotation is never dispatched, so its legs carry no status and the
        // backfill must not invent one.
        $quote = LimoQuotation::query()->create(['customer_id' => $customer->id, 'fare' => 10]);
        $leg = $quote->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'A', 'to_location' => 'B',
            'start_at' => now(), 'days' => 1, 'rate' => 10, 'rate_basis' => 'trip',
            'car_id' => $car->id, 'driver_id' => $driver->id, 'status' => null,
        ]);

        $migration = require __DIR__ . '/../../Modules/Limousine/database/migrations/2026_08_28_950016_backfill_assigned_legs_to_active.php';
        $migration->up();

        $this->assertNull($leg->fresh()?->status);
    }

    public function test_assigning_a_driver_starts_the_trip(): void
    {
        $this->install();
        $leg = $this->legAwaitingDriver();
        $driver = LimoDriver::query()->create(['name' => 'Ali Hassan']);

        // Naming a driver is the dispatch: the leg leaves the queue by itself.
        Livewire::test(Bookings::class)
            ->call('openAssign', $leg->id)
            ->set('assignDriver', (string) $driver->id)
            ->call('saveAssign');

        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg->fresh()?->status);
        // The booking summarises its legs, so it follows the leg up.
        $this->assertSame(LimoBooking::STATUS_ACTIVE, $leg->legable?->fresh()?->status);
    }

    public function test_assigning_a_driver_without_a_car_does_not_start_the_trip(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $driver = LimoDriver::query()->create(['name' => 'Ali Hassan']);

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'A', 'to_location' => 'B',
            'start_at' => now(), 'days' => 1, 'rate' => 10, 'rate_basis' => 'trip',
            'car_id' => null, 'status' => LimoLeg::STATUS_QUEUE,
        ]);

        Livewire::test(Bookings::class)
            ->call('openAssign', $leg->id)
            ->set('assignDriver', (string) $driver->id)
            ->call('saveAssign')
            // Said in the box, which stays open with the driver still picked.
            ->assertHasErrors('assignCar')
            ->assertSet('assigningId', $leg->id)
            ->assertSet('assignDriver', (string) $driver->id);

        // The driver is recorded, but no car means no trip.
        $fresh = $leg->fresh();
        $this->assertSame($driver->id, $fresh?->driver_id);
        $this->assertSame(LimoLeg::STATUS_QUEUE, $fresh?->status);
    }

    public function test_assigning_only_a_car_leaves_the_leg_in_the_queue(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $car = $this->availableCar('Lexus ES');

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'A', 'to_location' => 'B',
            'start_at' => now(), 'days' => 1, 'rate' => 10, 'rate_basis' => 'trip',
            'status' => LimoLeg::STATUS_QUEUE,
        ]);

        // A car alone isn't a dispatch — nobody is driving it yet.
        Livewire::test(Bookings::class)
            ->call('openAssign', $leg->id)
            ->set('assignCar', (string) $car->id)
            ->call('saveAssign');

        $this->assertSame($car->id, $leg->fresh()?->car_id);
        $this->assertSame(LimoLeg::STATUS_QUEUE, $leg->fresh()?->status);
    }

    /**
     * A finished trip is closed to changes: it can be read, printed and signed
     * for, but its crew is now the record of who actually drove. The assign
     * dialog refuses to open, so it cannot be rewritten after the fact — and
     * certainly cannot be put back on the road.
     */
    public function test_a_finished_leg_is_closed_to_reassignment(): void
    {
        $this->install();
        $leg = $this->legAwaitingDriver(LimoLeg::STATUS_COMPLETED);
        $driver = LimoDriver::query()->create(['name' => 'Ali Hassan']);

        Livewire::test(Bookings::class)
            ->call('openAssign', $leg->id)
            ->assertSet('assigningId', null)
            ->set('assignDriver', (string) $driver->id)
            ->call('saveAssign');

        $this->assertSame(LimoLeg::STATUS_COMPLETED, $leg->fresh()?->status);
        $this->assertNull($leg->fresh()?->driver_id);
    }

    public function test_the_driver_reaches_the_queue_rows_and_search(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $driver = LimoDriver::query()->create(['name' => 'Ali Hassan', 'phone' => '39001122']);

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'A', 'to_location' => 'B',
            'start_at' => now(), 'days' => 1, 'rate' => 1, 'rate_basis' => 'trip',
            'driver_id' => $driver->id, 'driver' => 'Ali Hassan · 39001122',
            'status' => LimoLeg::STATUS_QUEUE,
        ]);

        $rows = app(\Modules\Limousine\Services\LimoQueueRows::class);

        // The column the exports print, and a driver name is searchable — the
        // office often looks a trip up by who is driving it.
        $this->assertStringContainsString('Ali Hassan', $rows->all('all', '', '', '')[0]['driver']);
        $this->assertArrayHasKey('driver', $rows->headings());
        $this->assertCount(1, $rows->all('all', '', '', 'Ali Hassan'));
    }

    public function test_each_leg_of_a_booking_is_assigned_a_car_on_its_own(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $carA = $this->availableCar('Lexus ES');
        $carB = $this->availableCar('GMC Yukon');

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $out = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'Airport',
            'to_location' => 'Home', 'start_at' => now(), 'days' => 1, 'rate' => 13, 'rate_basis' => 'trip',
        ]);
        $back = $booking->legs()->create([
            'sequence' => 1, 'service_type' => 'transfer', 'from_location' => 'Home',
            'to_location' => 'Airport', 'start_at' => now()->addDay(), 'days' => 1, 'rate' => 12, 'rate_basis' => 'trip',
        ]);

        // Sending the outbound leg must leave the return leg alone — it runs on
        // another day and hasn't been dispatched yet.
        Livewire::test(Bookings::class)
            ->call('openAssign', $out->id)
            ->set('assignCar', (string) $carA->id)
            ->call('saveAssign');

        $this->assertSame($carA->id, $out->fresh()?->car_id);
        $this->assertNull($back->fresh()?->car_id);

        // The return leg then takes a different car of its own.
        Livewire::test(Bookings::class)
            ->call('openAssign', $back->id)
            ->set('assignCar', (string) $carB->id)
            ->call('saveAssign');

        $this->assertSame($carB->id, $back->fresh()?->car_id);
        $this->assertSame($carA->id, $out->fresh()?->car_id);
    }

    public function test_assigning_an_unknown_car_stores_nothing(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);

        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id, 'pax_name' => 'A', 'requested_by' => 'S',
            'prepared_by' => 'P', 'status' => LimoBooking::STATUS_QUEUE,
        ]);
        $leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'from_location' => 'A',
            'to_location' => 'B', 'start_at' => now(), 'days' => 1, 'rate' => 1, 'rate_basis' => 'trip',
        ]);

        // The car id comes off the browser, so a made-up one must not be stored
        // as a dangling reference.
        Livewire::test(Bookings::class)
            ->call('openAssign', $leg->id)
            ->set('assignCar', '999999')
            ->call('saveAssign');

        $this->assertNull($leg->fresh()?->car_id);
    }

    public function test_prepared_by_is_stamped_from_the_signed_in_user_and_cannot_be_typed(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);
        $car = $this->availableCar('Lexus ES');
        $me = (string) auth()->user()?->name;

        Livewire::test(BookingForm::class)
            ->assertSet('prepared_by', $me)
            ->set('customer_id', $customer->id)
            ->set('requested_by', 'Sara')
            ->set('payment_method', 'cash')
            ->set('legs.0.service_type', 'transfer')
            ->set('legs.0.from_location', 'Airport')
            ->set('legs.0.to_location', 'City Centre')
            ->set('legs.0.estimated_hours', '2')
            ->set('legs.0.start_at', '2026-07-01T14:30')
            ->set('legs.0.car_id', $car->id)
            ->set('legs.0.rate', 18.5)
            ->set('legs.0.car_details', 'Sedan')
            ->set('legs.0.rate_basis', 'trip')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($me, LimoBooking::query()->sole()->prepared_by);
    }

    public function test_editing_a_booking_keeps_the_original_preparer(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Hamad']);

        // A booking raised by someone else entirely.
        $booking = LimoBooking::query()->create([
            'customer_id' => $customer->id,
            'pax_name' => 'John Traveller',
            'requested_by' => 'Sara',
            'prepared_by' => 'Original Preparer',
            'status' => LimoBooking::STATUS_QUEUE,
        ]);

        // Opening it as a different user must NOT reassign the sign-off —
        // otherwise the audit trail rewrites itself on every visit.
        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->assertSet('prepared_by', 'Original Preparer');
    }

    public function test_picking_a_customer_fills_the_passenger_block(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create([
            'name' => 'Gulf Air', 'phone' => '39000111', 'email' => 'ops@gulfair.test',
        ]);
        $other = LimoCustomer::query()->create([
            'name' => 'Batelco', 'phone' => '39000222', 'email' => 'travel@batelco.test',
        ]);

        $form = Livewire::test(BookingForm::class)
            ->set('customer_id', $customer->id)
            ->assertSet('pax_name', 'Gulf Air')
            ->assertSet('pax_contact', '39000111')
            ->assertSet('email', 'ops@gulfair.test');

        // The passenger is often NOT the customer (a company books for a guest),
        // so the filled values must stay editable rather than locked.
        $form->set('pax_name', 'Visiting Director')
            ->assertSet('pax_name', 'Visiting Director');

        // Switching customer overwrites the block so the sheet always agrees
        // with the customer that is actually selected.
        $form->set('customer_id', $other->id)
            ->assertSet('pax_name', 'Batelco')
            ->assertSet('pax_contact', '39000222')
            ->assertSet('email', 'travel@batelco.test');
    }

    /**
     * A company is not who rides: its name and office number in the PAX
     * fields read as the passenger's. They stay empty for the real guest,
     * while the confirmation email still goes to the company.
     */
    /**
     * "Requested by" is the customer — the company for a company, the person
     * for a person — never our own staff member, who is "Prepared by". An
     * existing booking keeps what it was saved with.
     */
    public function test_requested_by_is_the_customers_name_not_the_preparers(): void
    {
        $this->install();
        $this->actingAs(User::factory()->create(['name' => 'Hasan Makhlooq', 'is_admin' => true]));
        $person = LimoCustomer::query()->create(['name' => 'Ali Hasan', 'phone' => '36000111']);
        $company = LimoCustomer::query()->create([
            'name' => 'Braxtone Plus W.L.L', 'type' => LimoCustomer::TYPE_COMPANY,
        ]);

        Livewire::test(BookingForm::class)
            ->assertSet('requested_by', '')
            ->assertSet('prepared_by', 'Hasan Makhlooq')
            ->set('customer_id', $company->id)
            ->assertSet('requested_by', 'Braxtone Plus W.L.L')
            ->set('customer_id', $person->id)
            ->assertSet('requested_by', 'Ali Hasan')
            ->assertSet('prepared_by', 'Hasan Makhlooq')
            // Still editable.
            ->set('requested_by', 'Front desk')
            ->assertSet('requested_by', 'Front desk');

        $booking = LimoBooking::query()->create([
            'customer_id' => $person->id,
            'pax_name' => 'A', 'requested_by' => 'Sara', 'prepared_by' => 'Sara',
        ]);
        Livewire::test(BookingForm::class, ['id' => $booking->id])
            ->assertSet('requested_by', 'Sara');
    }

    public function test_picking_a_company_leaves_the_passenger_fields_for_the_real_guest(): void
    {
        $this->install();
        $person = LimoCustomer::query()->create(['name' => 'Ali Hasan', 'phone' => '36000111']);
        $company = LimoCustomer::query()->create([
            'name' => 'Turbo Engineering', 'type' => LimoCustomer::TYPE_COMPANY,
            'phone' => '+971569702000', 'email' => 'ops@turbo.test',
        ]);

        Livewire::test(BookingForm::class)
            ->set('customer_id', $person->id)
            ->assertSet('pax_name', 'Ali Hasan')
            // Switching to a company clears the person's details too.
            ->set('customer_id', $company->id)
            ->assertSet('pax_name', '')
            ->assertSet('pax_contact', '')
            ->assertSet('email', 'ops@turbo.test');
    }

    public function test_a_customer_created_inline_also_fills_the_passenger_block(): void
    {
        $this->install();

        Livewire::test(BookingForm::class)
            ->call('openCustomerModal')
            ->set('newCustomer.name', 'Ahmed Salman')
            ->set('newCustomer.phone', '36555777')
            ->set('newCustomer.email', 'ahmed@example.test')
            ->set('newCustomer.type', 'individual')
            ->call('saveCustomer')
            ->assertHasNoErrors()
            ->assertSet('pax_name', 'Ahmed Salman')
            ->assertSet('pax_contact', '36555777')
            ->assertSet('email', 'ahmed@example.test');
    }

    public function test_the_booking_form_requires_pax_sign_off_and_a_leg(): void
    {
        $this->install();
        $customer = LimoCustomer::query()->create(['name' => 'Nasser']);

        Livewire::test(BookingForm::class)
            ->set('customer_id', $customer->id)
            // Picking the customer auto-fills the PAX name, so clear it again to
            // prove the field is still required when nothing stands in it.
            ->set('pax_name', '')
            // Requested by fills with the customer's name; clear it too.
            ->set('requested_by', '')
            // pax_name / requested_by blank; leg incomplete. Two fields are NOT
            // expected here: prepared_by is stamped from the signed-in user, and
            // car_id is only required when the trip is dispatched (see start()).
            ->call('save')
            ->assertHasErrors(['pax_name', 'requested_by', 'legs.0.from_location'])
            ->assertHasNoErrors(['legs.0.car_id']);
    }

    public function test_dashboard_renders_booking_kpis(): void
    {
        $this->install();
        LimoBooking::query()->create(['status' => LimoBooking::STATUS_QUEUE, 'pickup_at' => now(), 'fare' => 10]);
        LimoBooking::query()->create(['status' => LimoBooking::STATUS_COMPLETED, 'payment_status' => LimoBooking::PAYMENT_PAID, 'pickup_at' => now(), 'fare' => 20]);

        Livewire::test(LimoHome::class)
            ->assertOk()
            ->assertSee('Bookings Queue')
            ->assertSee('Completed Trips')
            ->assertSee("Today's Bookings");
    }

    public function test_app_is_gated_by_the_limousine_feature(): void
    {
        $this->seed(SettingSeeder::class);

        // A car-rental business shows Rent A Car, not Limousine…
        Setting::set('company.business_type', 'rental');
        $this->assertTrue(Features::moduleAllowed('rental'));
        $this->assertFalse(Features::moduleAllowed('limousine'));

        // …and a limousine business shows Limousine, not Rent A Car.
        Setting::set('company.business_type', 'limousine');
        $this->assertTrue(Features::moduleAllowed('limousine'));
        $this->assertFalse(Features::moduleAllowed('rental'));
    }
}
