<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Modules\Limousine\Http\Controllers\DriverPapersController;
use Modules\Limousine\Livewire\Drivers;
use Modules\Limousine\Livewire\WelcomePaper;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoDriverAuthorization;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\DriverPapers;
use Modules\Limousine\Support\DriverTripLink;
use Tests\TestCase;

/**
 * The driver's papers on his trip link: the welcome paper (passenger name and
 * flight number from the trip) and his authorization letter, which he can
 * take once per period until the office issues another.
 */
final class LimoDriverPapersTest extends TestCase
{
    use DatabaseMigrations;

    private LimoDriver $driver;

    private LimoLeg $leg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'name' => 'Office Boss']));
        app(ModuleManager::class)->install('rental');
        app(ModuleManager::class)->install('limousine');
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();

        $this->driver = LimoDriver::query()->create(['name' => 'Sam Driver', 'phone' => '+973 3000 0000', 'cpr' => '900112345']);
        $customer = LimoCustomer::query()->create(['name' => 'Demo Co']);
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'fare' => 30, 'pax_name' => 'Mr Demo Guest', 'flight_number' => 'gf 213']);
        $this->leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_CONFIRMED,
            'from_location' => 'Airport', 'from_country' => 'BH', 'to_location' => 'Demo Hotel', 'start_at' => now()->addHours(3), 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'driver_id' => $this->driver->id, 'driver' => 'Sam Driver',
        ]);
    }

    /** @return array{welcome: string, authorization: string} */
    private function links(): array
    {
        return DriverPapersController::links($this->leg, request());
    }

    public function test_the_trip_page_offers_both_papers(): void
    {
        $this->get((string) DriverTripLink::for($this->leg))->assertOk()
            ->assertSee('data-trip-papers', false)
            // No meet & greet on this trip: no welcome paper (the owner, 2026-12-29).
            ->assertDontSee('data-welcome-paper', false)
            ->assertSee('data-authorization-get', false)
            ->assertDontSee('data-authorization-taken', false);
    }

    public function test_a_welcome_paper_the_customer_asked_for_blinks_with_print_me(): void
    {
        // No meet & greet on this trip: no welcome paper at all.
        $this->get((string) DriverTripLink::for($this->leg))->assertOk()
            ->assertDontSee('data-welcome-paper', false);

        // Ticked on the BOOKING only (old data) is not this trip's.
        $this->leg->legable->forceFill(['meet_greet' => true])->save();
        $this->get((string) DriverTripLink::for($this->leg->refresh()))->assertOk()
            ->assertDontSee('data-welcome-paper', false);

        $this->leg->forceFill(['meet_greet' => true, 'meet_greet_name' => 'Mr Demo Guest'])->save();

        $this->get((string) DriverTripLink::for($this->leg->refresh()))->assertOk()
            ->assertSee('data-welcome-paper', false)
            ->assertSee('data-welcome-print-me', false)
            ->assertSee('print-me tap', false)
            ->assertSee('bg-chrome-900', false)
            ->assertSee('Print me')
            ->assertSee('اطبعني');
    }

    public function test_the_welcome_paper_is_a_pdf_of_the_trip_and_needs_the_signed_link(): void
    {
        $this->assertSame(['pax' => 'Mr Demo Guest', 'flight' => 'gf 213'], app(DriverPapers::class)->welcomeFor($this->leg));

        $response = $this->get($this->links()['welcome'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());

        $this->get('/driver-trip/' . $this->leg->id . '/' . $this->driver->id . '/welcome')->assertStatus(410);

        // Given to another driver: the old link is dead.
        $this->leg->forceFill(['driver_id' => LimoDriver::query()->create(['name' => 'Other'])->id])->save();
        $this->get($this->links()['welcome'])->assertOk();
        $this->leg->forceFill(['status' => LimoLeg::STATUS_CANCELLED])->save();
        $this->get($this->links()['welcome'])->assertStatus(410);
    }

    public function test_a_driver_takes_his_authorization_once_per_period(): void
    {
        Setting::set(DriverPapers::DAYS_SETTING, 30);
        $link = $this->links()['authorization'];

        $first = $this->post($link)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $first->getContent());

        $row = LimoDriverAuthorization::query()->sole();
        $this->assertSame($this->driver->id, $row->driver_id);
        $this->assertNotNull($row->downloaded_at);
        $this->assertNull($row->issued_by);
        $this->assertTrue($row->valid_from->isToday());
        $this->assertSame(Carbon::today()->addDays(29)->toDateString(), $row->valid_until->toDateString());

        // A retry straight away still gets the same letter, not a second one.
        $this->post($link)->assertOk();
        $this->assertSame(1, LimoDriverAuthorization::query()->count());

        // Later: he already has it.
        $this->travel(DriverPapers::RETRY_MINUTES + 1)->minutes();
        $this->post($link)->assertStatus(422)->assertSee('already downloaded');
        $this->assertSame(1, LimoDriverAuthorization::query()->count());
        $this->get((string) DriverTripLink::for($this->leg))->assertOk()
            ->assertSee('data-authorization-taken', false)
            ->assertDontSee('data-authorization-get', false);

        // The period is over: a new letter, a new period.
        $this->travel(31)->days();
        $this->post($link)->assertOk();
        $this->assertSame(2, LimoDriverAuthorization::query()->count());
    }

    public function test_the_office_issues_a_new_one_and_sees_who_holds_what(): void
    {
        $link = $this->links()['authorization'];
        $this->post($link)->assertOk();
        $this->travel(2)->hours();
        $this->post($link)->assertStatus(422);

        Livewire::test(Drivers::class)
            ->assertSee('Sam Driver')
            ->assertSeeHtml('data-state="valid"')
            ->call('issue', $this->driver->id)
            ->assertSeeHtml('data-state="waiting"');

        $new = LimoDriverAuthorization::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame('Office Boss', $new->issued_by);
        $this->assertNull($new->downloaded_at);

        // He can take the new one, once.
        $this->post($link)->assertOk();
        $this->assertNotNull($new->fresh()?->downloaded_at);
        $this->travel(2)->hours();
        $this->post($link)->assertStatus(422);

        // Close to the end it warns; after it, expired.
        $this->travel(26)->days();
        Livewire::test(Drivers::class)->assertSeeHtml('data-state="ending"');
        $this->travel(10)->days();
        Livewire::test(Drivers::class)->assertSeeHtml('data-state="expired"');
    }

    public function test_only_a_manager_issues_or_changes_the_period(): void
    {
        Livewire::test(Drivers::class)->set('days', 90)->call('saveDays');
        $this->assertSame(90, app(DriverPapers::class)->days());

        $this->actingAs(User::factory()->create(['is_admin' => false]));
        Livewire::test(Drivers::class)->call('issue', $this->driver->id)->assertForbidden();
        $this->assertSame(0, LimoDriverAuthorization::query()->count());
    }

    public function test_the_office_makes_a_welcome_paper_with_typed_details(): void
    {
        Livewire::test(WelcomePaper::class, ['leg' => $this->leg->id])
            ->assertSet('pax', 'Mr Demo Guest')
            ->assertSet('flight', 'gf 213');

        $response = $this->get('/app/limousine/welcome-paper/pdf?pax=' . urlencode('Ms Typed Name') . '&flight=EK837')
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());

        $this->get('/app/limousine/welcome-paper/pdf?flight=EK837')->assertStatus(302);
    }
}
