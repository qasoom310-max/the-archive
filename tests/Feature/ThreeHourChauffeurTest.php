<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Pages\PricingManager;
use App\Models\Pricing\PricingCar;
use App\Models\Pricing\PricingOption;
use App\Models\Pricing\PricingRate;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Owner, 2026-12-02: a 3-hour chauffeur package (added switched off, priced on the Fares page)
 * and 6 large bags in both the Expedition and the Vito.
 */
final class ThreeHourChauffeurTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        app(\App\Erp\Modules\ModuleManager::class)->install('limousine');
        $this->artisan('pricing:seed')->assertSuccessful();
        (require database_path('migrations/2026_12_03_100001_add_three_hour_chauffeur_and_bags.php'))->up();
    }

    public function test_the_three_hour_package_is_added_off_and_first(): void
    {
        $h3 = PricingOption::query()->where('service_id', 'chauffeur')->where('code', 'h3')->sole();

        $this->assertSame(3, (int) $h3->hours);
        $this->assertFalse((bool) $h3->active);
        $this->assertSame('h3', PricingOption::query()->where('service_id', 'chauffeur')->orderBy('sort')->orderBy('id')->value('code'));
        $this->assertSame(0, PricingRate::query()->where('option_id', $h3->id)->count());

        // Running it again adds nothing.
        (require database_path('migrations/2026_12_03_100001_add_three_hour_chauffeur_and_bags.php'))->up();
        $this->assertSame(1, PricingOption::query()->where('service_id', 'chauffeur')->where('hours', 3)->count());
    }

    public function test_extra_hours_become_the_owners_prices_logged_as_one_save(): void
    {
        $amounts = \App\Models\Pricing\PricingExtraHour::query()->where('service_id', 'chauffeur')->pluck('amount', 'car_id')->map(fn ($a): float => round((float) $a, 3))->all();
        ksort($amounts);
        $this->assertSame(['lsuv' => 20.0, 'luxury' => 30.0, 'sedan' => 10.0, 'suv' => 15.0], $amounts);

        $log = \App\Models\ActivityLog::query()->where('action', 'pricing_updated')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('extra hour/sedan', (string) $log->description);
        $this->assertStringContainsString('option "3 hours" added', (string) $log->description);
    }

    public function test_a_price_someone_already_changed_is_left_alone(): void
    {
        \App\Models\Pricing\PricingExtraHour::query()->where('service_id', 'chauffeur')->where('car_id', 'sedan')->update(['amount' => 11]);
        (require database_path('migrations/2026_12_03_100001_add_three_hour_chauffeur_and_bags.php'))->up();

        $this->assertEqualsWithDelta(11.0, (float) \App\Models\Pricing\PricingExtraHour::query()->where('service_id', 'chauffeur')->where('car_id', 'sedan')->value('amount'), 0.001);
    }

    public function test_the_expedition_and_the_vito_take_six_bags_but_a_hand_set_number_stays(): void
    {
        $this->assertSame([6, 6], [(int) PricingCar::query()->find('suv')->bags, (int) PricingCar::query()->find('lsuv')->bags]);

        PricingCar::query()->whereKey('suv')->update(['bags' => 7]);
        (require database_path('migrations/2026_12_03_100001_add_three_hour_chauffeur_and_bags.php'))->up();
        $this->assertSame(7, (int) PricingCar::query()->find('suv')->bags);
    }

    public function test_it_cannot_go_live_without_a_price_for_every_car(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $h3 = PricingOption::query()->where('service_id', 'chauffeur')->where('code', 'h3')->sole();

        // Off and empty: the grid still saves.
        Livewire::test(PricingManager::class)->set('service', 'chauffeur')->call('save')->assertHasNoErrors();

        // Switched on without prices: refused.
        Livewire::test(PricingManager::class)->set('service', 'chauffeur')
            ->set("optionActive.{$h3->id}", true)->call('save')->assertHasErrors("rates.{$h3->id}.sedan");

        // Priced and on: saved.
        Livewire::test(PricingManager::class)->set('service', 'chauffeur')
            ->set("optionActive.{$h3->id}", true)
            ->set("rates.{$h3->id}.sedan", '35')->set("rates.{$h3->id}.suv", '50')->set("rates.{$h3->id}.lsuv", '60')->set("rates.{$h3->id}.luxury", '140')
            ->call('save')->assertHasNoErrors();
        $this->assertTrue((bool) $h3->fresh()->active);
        $this->assertSame(4, PricingRate::query()->where('option_id', $h3->id)->count());
    }
}
