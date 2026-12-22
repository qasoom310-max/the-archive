<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Pricing\FareCalculator;
use App\Erp\Pricing\PricingPayload;
use App\Erp\Pricing\PricingVersion;
use App\Erp\Pricing\WebsitePluginGate;
use App\Livewire\Pages\PricingManager;
use App\Models\Pricing\PricingOffer;
use App\Models\Pricing\PricingOption;
use App\Models\Pricing\PricingRate;
use App\Models\Pricing\PricingService;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Limousine\Models\LimoPortalConfiguration;
use Modules\Limousine\Support\PortalSignature;
use Tests\TestCase;

/**
 * Owner, 2026-12-22: a place on the Website fares page for the Qatar and the
 * Kuwait pages of the website. Added empty and switched off; nothing reaches a
 * customer until he prices it, and never through a website plugin too old to
 * show it properly.
 */
final class GulfWebsiteFaresTest extends TestCase
{
    use DatabaseMigrations;

    private const SECRET = 'gulf-fares-test-secret';

    private const MIGRATION = 'migrations/2026_12_22_100001_add_qatar_and_kuwait_website_fares.php';

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        app(\App\Erp\Modules\ModuleManager::class)->install('limousine');
        $main = app(\App\Erp\Tenancy\WorkspaceManager::class)->ensureMain();
        $this->path = '/api/v1/workspaces/' . $main->getKey() . '/pricing';

        $this->artisan('pricing:seed')->assertSuccessful();
        (require database_path(self::MIGRATION))->up();

        LimoPortalConfiguration::query()->create([
            'portal_url' => 'https://example.test',
            'shared_secret' => self::SECRET,
            'enabled' => true,
        ]);
    }

    /**
     * A signed read, as the website plugin of this version sends it.
     *
     * @param  array<string, string>  $extra
     */
    private function read(?string $pluginVersion, array $extra = []): \Illuminate\Testing\TestResponse
    {
        // Each read stands alone: no header left over from the one before.
        $this->flushHeaders();

        $ts = (string) time();
        $headers = [
            PortalSignature::TIMESTAMP_HEADER => $ts,
            PortalSignature::SIGNATURE_HEADER => PortalSignature::signRequest('GET', $this->path, '', $ts, self::SECRET),
        ] + $extra;

        if ($pluginVersion !== null) {
            $headers['User-Agent'] = 'WanaanFareFinder/' . $pluginVersion;
        }

        return $this->withHeaders($headers)->get($this->path);
    }

    /** Price one row for every car and switch it on, as the Fares page does. */
    private function price(string $service, string $code, float $sedan): PricingOption
    {
        $option = PricingOption::query()->where('service_id', $service)->where('code', $code)->sole();
        foreach (['sedan' => 0, 'suv' => 20, 'lsuv' => 60, 'luxury' => 200] as $car => $more) {
            PricingRate::query()->updateOrCreate(['option_id' => $option->id, 'car_id' => $car], ['amount' => $sedan + $more]);
        }
        $option->update(['active' => true]);
        PricingVersion::bump();

        return $option;
    }

    /**
     * @param  \Illuminate\Testing\TestResponse  $response
     * @return list<string>
     */
    private function serviceIds($response): array
    {
        /** @var list<array<string, mixed>> $services */
        $services = $response->json('services');

        return array_values(array_map(static fn (array $s): string => (string) $s['id'], $services));
    }

    // --- the place itself --------------------------------------------------

    public function test_both_services_are_added_empty_and_switched_off(): void
    {
        $qatar = PricingService::query()->with('options', 'vehicles', 'offer')->findOrFail('qatar');
        $kuwait = PricingService::query()->with('options', 'vehicles', 'offer')->findOrFail('kuwait');

        $this->assertSame('Transfers to and from Qatar', $qatar->name_en);
        $this->assertSame('التوصيل من وإلى الكويت', $kuwait->name_ar);

        // Every Saudi city on both; Kuwait ↔ Qatar lives once, on the Qatar tab.
        $saudi = ['riyadh', 'dammam', 'khobar', 'dhahran', 'qatif', 'jubail', 'ahsa'];
        $this->assertSame([...$saudi, 'kuwait'], $qatar->options->pluck('code')->all());
        $this->assertSame($saudi, $kuwait->options->pluck('code')->all());

        // Bahrain is priced on the Saudi tab and must not get a second price here.
        $this->assertSame(0, PricingOption::query()->whereIn('service_id', ['qatar', 'kuwait'])->where('code', 'bahrain')->count());

        foreach ([$qatar, $kuwait] as $service) {
            $this->assertTrue($service->options->every(static fn (PricingOption $o): bool => ! $o->active));
            $this->assertSame(0, PricingRate::query()->whereIn('option_id', $service->options->pluck('id'))->count());
            $this->assertSame(['sedan', 'suv', 'lsuv', 'luxury'], $service->vehicles->pluck('id')->all());
            $this->assertEqualsWithDelta(2.0, (float) $service->return_factor, 0.001);
            $this->assertFalse((bool) $service->estimated);
            $this->assertInstanceOf(PricingOffer::class, $service->offer);
            $this->assertFalse((bool) $service->offer->active);
        }

        // After every tab that was there before, Qatar first.
        $this->assertSame(['ksa_bus', 'qatar', 'kuwait'], PricingService::query()->orderBy('sort')->orderBy('id')->pluck('id')->slice(-3)->values()->all());
    }

    public function test_running_it_again_adds_nothing_and_keeps_typed_prices(): void
    {
        $this->price('qatar', 'riyadh', 111);
        (require database_path(self::MIGRATION))->up();

        $this->assertSame(1, PricingService::query()->where('id', 'qatar')->count());
        $this->assertSame(8, PricingOption::query()->where('service_id', 'qatar')->count());
        $this->assertSame(4, PricingRate::query()->where('option_id', PricingOption::query()->where('service_id', 'qatar')->where('code', 'riyadh')->value('id'))->count());
    }

    public function test_a_database_without_the_saudi_service_gets_neither(): void
    {
        PricingService::query()->whereIn('id', ['qatar', 'kuwait', 'ksa'])->get()->each->delete();
        (require database_path(self::MIGRATION))->up();

        $this->assertSame(0, PricingService::query()->whereIn('id', ['qatar', 'kuwait'])->count());
    }

    public function test_rolling_back_removes_only_a_service_nobody_priced(): void
    {
        $this->price('qatar', 'riyadh', 111);
        (require database_path(self::MIGRATION))->down();

        $this->assertTrue(PricingService::query()->whereKey('qatar')->exists());
        $this->assertFalse(PricingService::query()->whereKey('kuwait')->exists());
        $this->assertSame(0, DB::table('pricing_options')->where('service_id', 'kuwait')->count());
        $this->assertSame(0, DB::table('pricing_service_vehicles')->where('service_id', 'kuwait')->count());
        $this->assertSame(0, DB::table('pricing_offers')->where('service_id', 'kuwait')->count());
    }

    // --- what the website is sent ------------------------------------------

    public function test_nothing_reaches_the_website_until_a_row_is_priced(): void
    {
        $ids = $this->serviceIds($this->read('3.0.0')->assertOk());

        $this->assertSame(['airport', 'city', 'chauffeur', 'ksa', 'bus', 'ksa_bus'], $ids);
    }

    public function test_a_priced_row_is_sent_to_a_plugin_that_can_show_it(): void
    {
        $this->price('qatar', 'riyadh', 111);

        $response = $this->read('3.0.0')->assertOk();
        $this->assertContains('qatar', $this->serviceIds($response));
        // Kuwait has no priced row yet, so it still stays away.
        $this->assertNotContains('kuwait', $this->serviceIds($response));

        $qatar = collect($response->json('services'))->firstWhere('id', 'qatar');
        // Only the row that is priced and on; the seven empty ones are not sent.
        $this->assertSame(['riyadh'], array_column($qatar['options'], 'code'));
        $this->assertSame(111, $qatar['options'][0]['prices']['sedan']);
        $this->assertSame(311, $qatar['options'][0]['prices']['luxury']);
        $this->assertSame(2, $qatar['return_factor']);
        $this->assertSame('BHD', $response->json('currency'));
    }

    public function test_an_older_plugin_is_never_sent_a_service_it_cannot_show(): void
    {
        $this->price('qatar', 'riyadh', 111);
        $this->price('kuwait', 'dammam', 99);

        // The plugin on the website today, one that does not say what it is,
        // and something that is not the plugin at all.
        foreach (['2.9.1', null] as $version) {
            $ids = $this->serviceIds($this->read($version)->assertOk());
            $this->assertNotContains('qatar', $ids);
            $this->assertNotContains('kuwait', $ids);
            $this->assertContains('ksa', $ids);
        }

        $ids = $this->serviceIds($this->read('3.0.0')->assertOk());
        $this->assertContains('qatar', $ids);
        $this->assertContains('kuwait', $ids);
    }

    public function test_updating_the_plugin_brings_the_held_back_services_without_a_new_save(): void
    {
        $this->price('qatar', 'riyadh', 111);

        // The old plugin keeps the answer it got, marked as a shorter list.
        $old = $this->read('2.9.1')->assertOk();
        $heldTag = (string) $old->headers->get('ETag');
        $this->assertSame('"' . PricingVersion::current() . '-held"', $heldTag);
        $this->read('2.9.1', ['If-None-Match' => $heldTag])->assertStatus(304);

        // The same website, plugin updated, still holding the old tag: it must
        // get the full list now, not "nothing changed".
        $new = $this->read('3.0.0', ['If-None-Match' => $heldTag])->assertOk();
        $this->assertContains('qatar', $this->serviceIds($new));

        $fullTag = (string) $new->headers->get('ETag');
        $this->assertSame('"' . PricingVersion::current() . '"', $fullTag);
        $this->read('3.0.0', ['If-None-Match' => $fullTag])->assertStatus(304);
    }

    public function test_the_gate_reads_the_plugin_version(): void
    {
        $this->assertSame([], WebsitePluginGate::withheld('WanaanFareFinder/3.0.0'));
        $this->assertSame([], WebsitePluginGate::withheld('WanaanFareFinder/3.1; https://example.test'));
        $this->assertSame([], WebsitePluginGate::withheld('WanaanFareFinder/10.0.0'));
        $this->assertSame(['qatar', 'kuwait'], WebsitePluginGate::withheld('WanaanFareFinder/2.9.1'));
        $this->assertSame(['qatar', 'kuwait'], WebsitePluginGate::withheld('WordPress/6.7; https://example.test'));
        $this->assertSame(['qatar', 'kuwait'], WebsitePluginGate::withheld(null));
        $this->assertSame('3.0.0', WebsitePluginGate::needs('qatar'));
        $this->assertNull(WebsitePluginGate::needs('airport'));
    }

    public function test_the_fares_read_is_unchanged_where_these_services_do_not_exist(): void
    {
        PricingService::query()->whereIn('id', ['qatar', 'kuwait'])->get()->each->delete();

        // No "-held" mark and nothing missing for the plugin that is live today.
        $response = $this->read('2.9.1')->assertOk();
        $this->assertSame('"' . PricingVersion::current() . '"', $response->headers->get('ETag'));
        $this->assertCount(6, $this->serviceIds($response));
    }

    // --- the page ----------------------------------------------------------

    public function test_a_row_cannot_go_live_without_a_price_for_every_car(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $riyadh = PricingOption::query()->where('service_id', 'qatar')->where('code', 'riyadh')->sole();

        // Empty and off: the tab opens and saves as it is.
        Livewire::test(PricingManager::class)->set('service', 'qatar')->call('save')->assertHasNoErrors();
        $this->assertNotContains('qatar', array_column(app(PricingPayload::class)->build()['services'], 'id'));

        // Switched on with a car missing: refused.
        Livewire::test(PricingManager::class)->set('service', 'qatar')
            ->set("optionActive.{$riyadh->id}", true)
            ->set("rates.{$riyadh->id}.sedan", '111')
            ->call('save')->assertHasErrors("rates.{$riyadh->id}.suv");
        $this->assertFalse((bool) $riyadh->fresh()->active);

        // Priced for every car and on: saved and published.
        Livewire::test(PricingManager::class)->set('service', 'qatar')
            ->set("optionActive.{$riyadh->id}", true)
            ->set("rates.{$riyadh->id}.sedan", '111')->set("rates.{$riyadh->id}.suv", '131')
            ->set("rates.{$riyadh->id}.lsuv", '171')->set("rates.{$riyadh->id}.luxury", '311')
            ->call('save')->assertHasNoErrors();

        $this->assertTrue((bool) $riyadh->fresh()->active);
        $this->assertContains('qatar', array_column(app(PricingPayload::class)->build()['services'], 'id'));
    }

    public function test_the_page_says_where_the_other_trips_are_priced(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(PricingManager::class)->set('service', 'qatar')
            ->assertSee('Before you type these fares')
            ->assertSee('A trip between Bahrain and Qatar uses the price in the')
            // Named as the row and the tab are named on the page.
            ->assertSee('Riyadh / Qatar / Kuwait')
            ->assertSee('The Kuwait row here is also the price of a trip between Kuwait and Qatar')
            ->assertSee('version 3.0.0 or newer');

        Livewire::test(PricingManager::class)->set('service', 'kuwait')
            ->assertSee('A trip between Bahrain and Kuwait uses the price in the')
            ->assertSee('Qatar is not in this list.');

        // A tab whose trips are all its own says nothing extra.
        Livewire::test(PricingManager::class)->set('service', 'airport')
            ->assertDontSee('Before you type these fares');
    }

    // --- the assistants ----------------------------------------------------

    public function test_an_assistant_is_not_offered_a_service_with_no_price(): void
    {
        $fares = app(FareCalculator::class);

        $before = array_column($fares->catalogue(), 'service');
        $this->assertNotContains('qatar', $before);
        $this->assertNotContains('kuwait', $before);
        $this->assertContains('ksa', $before);
        $this->assertFalse($fares->quote('qatar', 'sedan', 'riyadh')->found);

        $this->price('qatar', 'riyadh', 111);

        $qatar = collect($fares->catalogue())->firstWhere('service', 'qatar');
        $this->assertNotNull($qatar);
        $this->assertSame(['riyadh'], array_column($qatar['options'], 'code'));
        $this->assertTrue($qatar['round_trip_available']);
        $this->assertNotContains('kuwait', array_column($fares->catalogue(), 'service'));

        // One way as typed; a return is two one-ways until a discount is set.
        $this->assertEqualsWithDelta(111.0, $fares->quote('qatar', 'sedan', 'riyadh')->total, 0.001);
        $this->assertEqualsWithDelta(222.0, $fares->quote('qatar', 'sedan', 'riyadh', roundTrip: true)->total, 0.001);
    }
}
