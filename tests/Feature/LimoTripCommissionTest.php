<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Admin\StaffRole;
use App\Erp\Admin\UserProvisioner;
use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Limousine\Livewire\BookingForm;
use Modules\Limousine\Livewire\Commissions;
use Modules\Limousine\Models\LimoAgent;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoExpense;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoQuotation;
use Modules\Limousine\Support\TripCommissions;
use Tests\TestCase;

/**
 * Commission for whoever brought a job: kept on each trip, never part of the
 * customer's price, added up per person on the Commissions page, and marked
 * paid there by the owner or the Accountant.
 */
final class LimoTripCommissionTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        app(ModuleManager::class)->install('limousine');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function form(): Testable
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Guest', 'phone' => '39000000']);

        return Livewire::test(BookingForm::class)
            ->set('customer_id', $customer->id)
            ->set('pax_name', 'Demo Guest')
            ->set('requested_by', 'Office')
            ->set('legs.0.from_location', 'Airport')
            ->set('legs.0.to_location', 'Manama')
            ->set('legs.0.start_at', now()->addDay()->format('Y-m-d\TH:i'))
            ->set('legs.0.estimated_hours', '1')
            ->set('legs.0.car_details', 'Sedan')
            ->set('legs.0.rate', '40');
    }

    private function agent(string $name): LimoAgent
    {
        return LimoAgent::query()->create(['name' => $name]);
    }

    private function trip(?LimoAgent $agent, string $at, ?float $commission, string $status = LimoLeg::STATUS_COMPLETED, string $parent = LimoBooking::class): LimoLeg
    {
        $owner = $parent === LimoBooking::class
            ? LimoBooking::query()->create(['customer_id' => LimoCustomer::query()->create(['name' => 'Salem'])->id, 'status' => LimoBooking::STATUS_QUEUE])
            : LimoQuotation::query()->create(['customer_id' => LimoCustomer::query()->create(['name' => 'Salem'])->id]);

        return LimoLeg::query()->create([
            'legable_type' => $parent, 'legable_id' => $owner->id, 'sequence' => 0,
            'status' => $parent === LimoBooking::class ? $status : null, 'start_at' => $at, 'service_type' => LimoLeg::TYPE_TRANSFER,
            'from_location' => 'Four Seasons', 'to_location' => 'Airport', 'vehicle_details' => 'Sedan',
            'rate' => 40, 'net_amount' => 40,
            'agent_id' => $agent?->id, 'agent_commission' => $commission,
        ]);
    }

    private function report(): array
    {
        return (new TripCommissions(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')))->report();
    }

    public function test_the_commission_is_kept_on_the_trip_and_never_touches_the_price(): void
    {
        $hotel = $this->agent('Gulf Hotel desk');

        $this->form()
            ->assertSeeHtml('data-trip-commission')
            ->set('legs.0.agent_id', (string) $hotel->id)
            ->set('legs.0.agent_commission', '5')
            ->call('save')->assertHasNoErrors();

        $leg = LimoLeg::query()->sole();
        $this->assertSame($hotel->id, $leg->agent_id);
        $this->assertSame(5.0, $leg->agent_commission);
        $this->assertSame(40.0, $leg->net_amount);
        $this->assertSame(40.0, (float) LimoBooking::query()->sole()->fare);

        // Opening the booking again shows who brought it.
        Livewire::test(BookingForm::class, ['id' => $leg->legable_id])
            ->assertSet('legs.0.agent_id', (string) $hotel->id)
            ->assertSet('legs.0.agent_commission', '5');
    }

    public function test_an_amount_with_nobody_to_pay_is_refused(): void
    {
        $this->form()
            ->set('legs.0.agent_commission', '5')
            ->call('save')
            ->assertHasErrors(['legs.0.agent_commission']);

        $this->assertSame(0, LimoLeg::query()->count());
    }

    public function test_a_new_person_is_added_from_the_trip_and_never_doubled(): void
    {
        $existing = $this->agent('Ahmed Travel');

        $component = $this->form()->call('addAgent', 0, '  ahmed   travel ', '');
        $component->assertSet('legs.0.agent_id', (string) $existing->id);
        $this->assertSame(1, LimoAgent::query()->count());

        $component->call('addAgent', 0, 'Sara Concierge', '33445566');
        $sara = LimoAgent::query()->where('name', 'Sara Concierge')->sole();
        $component->assertSet('legs.0.agent_id', (string) $sara->id);
        $this->assertSame('33445566', $sara->phone);
    }

    public function test_only_trips_that_have_run_are_owed(): void
    {
        $ahmed = $this->agent('Ahmed Travel');
        $this->trip($ahmed, '2026-12-01 09:00', 5);                                   // owed
        $this->trip($ahmed, '2026-12-02 09:00', 7.5);                                 // owed
        $this->trip($ahmed, '2026-12-20 09:00', 4, LimoLeg::STATUS_QUEUE);            // still ahead
        $this->trip($ahmed, '2026-12-02 12:00', 9, LimoLeg::STATUS_CANCELLED);        // earns nothing
        $this->trip($ahmed, '2026-12-02 13:00', null);                                // no amount yet
        $this->trip($ahmed, '2026-12-02 14:00', 50, LimoLeg::STATUS_COMPLETED, LimoQuotation::class); // not a job
        $this->trip($ahmed, '2026-11-15 09:00', 3);                                   // last month, still owed

        $row = $this->report()['agents'][0];

        $this->assertSame('Ahmed Travel', $row['name']);
        $this->assertCount(4, $row['trips']);
        $this->assertSame(12.5, $row['due']);
        $this->assertSame(4.0, $row['upcoming']);
        $this->assertSame(1, $row['missing']);
        $this->assertSame(15.5, $row['owed_now']);
        $this->assertSame(3, $row['owed_trips']);
    }

    public function test_marking_paid_settles_what_is_owed_now_only(): void
    {
        $ahmed = $this->agent('Ahmed Travel');
        $ran = $this->trip($ahmed, '2026-12-01 09:00', 5);
        $ahead = $this->trip($ahmed, '2026-12-20 09:00', 4, LimoLeg::STATUS_QUEUE);

        Livewire::test(Commissions::class)
            ->assertSee('Ahmed Travel')
            ->call('markPaid', $ahmed->id)
            ->assertSee('recorded as paid to Ahmed Travel');

        $this->assertNotNull($ran->refresh()->agent_paid_at);
        $this->assertNull($ahead->refresh()->agent_paid_at);

        $row = $this->report()['agents'][0];
        $this->assertSame(0.0, $row['owed_now']);
        $this->assertSame(5.0, $row['paid']);

        // A mistake can be undone.
        Livewire::test(Commissions::class)->call('undoPaid', $ran->id);
        $this->assertNull($ran->refresh()->agent_paid_at);
    }

    public function test_paying_writes_one_commission_expense_and_undo_lowers_it(): void
    {
        $ahmed = $this->agent('Ahmed Travel');
        $first = $this->trip($ahmed, '2026-12-01 09:00', 5);
        $second = $this->trip($ahmed, '2026-12-02 09:00', 3);

        Livewire::test(Commissions::class)->call('markPaid', $ahmed->id)->assertSee('added under Commission');

        // One expense for what was paid: outside the customers' totals, in Expenses.
        $expense = LimoExpense::query()->sole();
        $this->assertSame(LimoExpense::CATEGORY_COMMISSION, $expense->category);
        $this->assertSame(8.0, (float) $expense->amount);
        $this->assertSame('Ahmed Travel', $expense->payee);
        $this->assertSame($expense->id, $first->refresh()->agent_expense_id);
        $this->assertSame(40.0, (float) $first->net_amount, 'The trip price is never touched.');

        // Undoing one trip takes its share off; undoing the last removes it.
        Livewire::test(Commissions::class)->call('undoPaid', $first->id);
        $this->assertSame(3.0, (float) $expense->refresh()->amount);
        Livewire::test(Commissions::class)->call('undoPaid', $second->id);
        $this->assertSame(0, LimoExpense::query()->count());
    }

    public function test_already_in_expenses_pays_without_a_second_expense(): void
    {
        $ahmed = $this->agent('Ahmed Travel');
        $trip = $this->trip($ahmed, '2026-12-01 09:00', 5);

        Livewire::test(Commissions::class)->call('markPaid', $ahmed->id, true)->assertSee('No expense added');

        $this->assertNotNull($trip->refresh()->agent_paid_at);
        $this->assertSame(0, LimoExpense::query()->count());
    }

    public function test_only_accounts_may_file_a_commission_expense(): void
    {
        $supervisor = User::factory()->create(['is_admin' => false]);
        app(UserProvisioner::class)->grantApps($supervisor, ['limousine'], StaffRole::Supervisor);
        $this->actingAs($supervisor);

        $this->expectException(ValidationException::class);
        LimoExpense::query()->create(['date' => '2026-12-03', 'category' => LimoExpense::CATEGORY_COMMISSION, 'amount' => 5, 'net_amount' => 5]);
    }

    public function test_a_paid_commission_cannot_be_changed_on_the_booking(): void
    {
        $ahmed = $this->agent('Ahmed Travel');
        $this->form()->set('legs.0.agent_id', (string) $ahmed->id)->set('legs.0.agent_commission', '5')->call('save')->assertHasNoErrors();
        $leg = LimoLeg::query()->sole();
        $leg->forceFill(['agent_paid_at' => now(), 'agent_paid_by' => 'Owner'])->save();

        Livewire::test(BookingForm::class, ['id' => $leg->legable_id])
            ->assertSeeHtml('data-commission-paid')
            ->set('legs.0.agent_commission', '50')
            ->call('save')->assertHasNoErrors();

        $this->assertSame(5.0, $leg->refresh()->agent_commission);
    }

    public function test_only_the_owner_and_the_accountant_may_mark_paid(): void
    {
        $ahmed = $this->agent('Ahmed Travel');
        $this->trip($ahmed, '2026-12-01 09:00', 5);

        $supervisor = User::factory()->create(['is_admin' => false]);
        app(UserProvisioner::class)->grantApps($supervisor, ['limousine'], StaffRole::Supervisor);
        $this->actingAs($supervisor);

        Livewire::test(Commissions::class)
            ->assertOk()
            ->assertDontSeeHtml('data-mark-paid')
            ->call('markPaid', $ahmed->id)
            ->assertForbidden();
    }

    public function test_staff_may_not_open_the_page(): void
    {
        $staff = User::factory()->create(['is_admin' => false]);
        app(UserProvisioner::class)->grantApps($staff, ['limousine'], StaffRole::Staff);
        $this->actingAs($staff);

        Livewire::test(Commissions::class)->assertForbidden();
    }

    public function test_the_pages_load(): void
    {
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        app('router')->getRoutes()->refreshNameLookups();
        $this->trip($this->agent('Ahmed Travel'), '2026-12-01 09:00', 5);

        $this->get('/app/limousine/commissions')->assertOk()->assertSee('Ahmed Travel');
        $this->get('/app/limousine/agent')->assertOk();
        $this->get('/app/limousine/agent/new')->assertOk();
    }
}
