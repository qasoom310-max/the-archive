<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Rental\Livewire\DeliveryPlaces;
use Modules\Rental\Livewire\FareCarForm;
use Modules\Rental\Livewire\FareCars;
use Modules\Rental\Livewire\Suppliers;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\FareCarImage;
use Modules\Rental\Models\RentalSupplier;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Services\FareCarImages;
use Tests\TestCase;

/**
 * Rent Car Fares (owner, 2026-12-06): the cars the website sells, run from the
 * ERP only — specs, per-day prices for 1/3/7/14 days plus a month, pictures in
 * the website's 4:3 sizes, SEO / GEO text, the company's own cars behind a
 * card, and the staff-only supplier list that must never reach the website.
 */
final class RentalFareCarTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    public function test_a_user_without_access_cannot_open_the_fares_screens(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        Livewire::test(FareCars::class)->assertForbidden();
        Livewire::test(FareCarForm::class)->assertForbidden();
    }

    public function test_a_granted_user_can_open_and_read_only_cannot_switch_a_car(): void
    {
        $car = FareCar::query()->create(['name_en' => 'Toyota Camry', 'slug' => 'toyota-camry']);
        $this->grantEveryone('rental.fare_car');
        \App\Models\Auth\ModelAccess::query()->where('model', 'rental.fare_car')->whereNull('group_id')
            ->update(['perm_write' => false, 'perm_create' => false]);
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $list = Livewire::test(FareCars::class);
        $list->assertSee('Toyota Camry');
        $list->call('toggleActive', $car->id)->assertForbidden();
        $this->assertFalse($car->refresh()->active);
    }

    public function test_a_car_is_created_with_its_prices_and_an_address_made_from_its_name(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(FareCarForm::class)
            ->set('name_en', 'Toyota Camry 2024')
            ->set('name_ar', 'تويوتا كامري')
            ->set('category', 'sedan')
            ->set('seats', '5')
            ->set('rate_1d', '18')
            ->set('rate_3d_enabled', true)->set('rate_3d', '16')
            ->set('rate_7d_enabled', true)->set('rate_7d', '14.5')
            ->set('monthly_amount_enabled', true)->set('monthly_amount', '380')
            ->set('deposit', '100')
            ->set('seo_title_en', 'Rent a Toyota Camry in Bahrain | Wanaan')
            ->set('areas', "Airport\nJuffair")
            ->call('addFaq')->set('faq.0.q_en', 'Can I drive it to Saudi?')->set('faq.0.a_en', 'Yes, with notice.')
            ->call('addExtra')->set('extras.0.name_en', 'Child seat')->set('extras.0.price', '3')->set('extras.0.per', 'day')
            ->call('save')
            ->assertHasNoErrors();

        $car = FareCar::query()->with('extras')->sole();
        $this->assertSame('toyota-camry-2024', $car->slug);
        $this->assertSame(18.0, $car->rate_1d);
        $this->assertTrue($car->rate_1d_enabled);
        $this->assertSame(14.5, $car->rate_7d);
        $this->assertFalse($car->rate_14d_enabled);
        $this->assertSame(380.0, $car->monthly_amount);
        $this->assertSame(['Airport', 'Juffair'], $car->areas_served);
        $this->assertSame('Can I drive it to Saudi?', $car->faq[0]['q_en']);
        $this->assertSame('day', $car->extras->first()?->per);
        // Cheapest switched-on per-day price: the month is 380 / 30 = 12.667.
        $this->assertSame(12.667, $car->fromPricePerDay());
        $this->assertFalse($car->active, 'A new card stays off the website until switched on.');
    }

    public function test_a_switched_on_tier_needs_a_price(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(FareCarForm::class)
            ->set('name_en', 'Nissan Sunny')
            ->set('rate_1d', '')
            ->set('rate_14d_enabled', true)
            ->call('save')
            ->assertHasErrors(['rate_1d', 'rate_14d']);
        $this->assertSame(0, FareCar::query()->count());
    }

    public function test_only_the_companys_own_cars_can_be_linked(): void
    {
        $this->actingAs($this->admin());
        $owned = Vehicle::query()->create(['name' => 'FORD EXPEDITION', 'plate_no' => '111111', 'daily_rate' => 40]);
        $outside = Vehicle::query()->create(['name' => 'FORD EXPEDITION', 'plate_no' => '222222', 'daily_rate' => 40, 'is_outside' => true]);

        Livewire::test(FareCarForm::class)
            ->set('name_en', 'Ford Expedition')
            ->set('rate_1d', '45')
            ->set('vehicleIds', [(string) $owned->id, (string) $outside->id])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([$owned->id], FareCar::query()->sole()->vehicles()->pluck('rental_vehicles.id')->all());
    }

    public function test_the_address_is_unique_and_fixed_once_the_car_was_on_the_website(): void
    {
        $this->actingAs($this->admin());
        FareCar::query()->create(['name_en' => 'Toyota Camry', 'slug' => 'toyota-camry']);
        $this->assertSame('toyota-camry-2', FareCar::slugFor('Toyota Camry'));

        $car = FareCar::query()->create(['name_en' => 'Lexus ES', 'slug' => 'lexus-es', 'rate_1d' => 40, 'rate_1d_enabled' => true]);
        $car->active = true;
        $car->save();
        $this->assertNotNull($car->refresh()->published_at);

        Livewire::test(FareCarForm::class, ['id' => $car->id])
            ->assertSet('slug', 'lexus-es')
            ->set('slug', 'lexus-es-new')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('lexus-es', $car->refresh()->slug);

        // Before publishing it can still change; a taken one is refused.
        $draft = FareCar::query()->create(['name_en' => 'Kia', 'slug' => 'kia']);
        Livewire::test(FareCarForm::class, ['id' => $draft->id])->set('rate_1d', '10')->set('slug', 'toyota-camry')->call('save')->assertHasErrors(['slug']);
        Livewire::test(FareCarForm::class, ['id' => $draft->id])->set('rate_1d', '10')->set('slug', 'kia-pegas')->call('save')->assertHasNoErrors();
        $this->assertSame('kia-pegas', $draft->refresh()->slug);
    }

    public function test_pictures_are_cut_to_four_by_three_in_the_websites_three_sizes(): void
    {
        Storage::fake('public');
        $car = FareCar::query()->create(['name_en' => 'Toyota Camry', 'slug' => 'toyota-camry']);

        // A wide 2000×800 picture: the sides are trimmed, never stretched.
        $png = tempnam(sys_get_temp_dir(), 'car') . '.png';
        $img = imagecreatetruecolor(2000, 800);
        imagepng($img, $png);
        imagedestroy($img);

        $service = app(FareCarImages::class);
        $first = $service->add($car, $png);
        $second = $service->add($car, $png);

        $this->assertTrue($first->is_main);
        $this->assertFalse($second->is_main);
        $this->assertStringStartsWith('rental_fare_cars/', $first->path);
        $this->assertSame(40, strlen(basename($first->path, '.jpg')), 'unguessable file name');
        foreach ([[$first->path, 1600, 1200], [$first->sizePath(600), 600, 450], [$first->sizePath(300), 300, 225]] as [$path, $w, $h]) {
            Storage::disk('public')->assertExists($path);
            $size = getimagesizefromstring((string) Storage::disk('public')->get($path));
            $this->assertSame([$w, $h], [$size[0], $size[1]], $path);
        }
        $this->assertSame([467, 0, 1066, 800], FareCarImages::cropBox(2000, 800));
        $this->assertSame([0, 175, 600, 450], FareCarImages::cropBox(600, 800));

        // Removing the main picture makes the next one main and deletes its files.
        $service->remove($first);
        $this->assertTrue($second->refresh()->is_main);
        Storage::disk('public')->assertMissing($first->path);
        Storage::disk('public')->assertMissing($first->sizePath(300));

        // One main picture and 8 more at most.
        foreach (range(1, FareCar::MAX_GALLERY) as $ignored) {
            $service->add($car, $png);
        }
        $this->assertSame(FareCar::MAX_GALLERY + 1, FareCarImage::query()->where('fare_car_id', $car->id)->count());
        $this->expectException(\InvalidArgumentException::class);
        $service->add($car, $png);
    }

    public function test_suppliers_and_their_prices_never_reach_the_website_payload(): void
    {
        $car = FareCar::query()->create(['name_en' => 'GMC Yukon', 'slug' => 'gmc-yukon', 'sourcing' => FareCar::SOURCING_ON_REQUEST, 'rate_1d' => 60, 'rate_1d_enabled' => true]);
        $supplier = RentalSupplier::query()->create(['company' => 'Secret Rent Co', 'phone' => '39990000']);
        $car->sources()->create(['supplier_id' => $supplier->id, 'their_price_per_day' => 41.25]);
        $owned = Vehicle::query()->create(['name' => 'GMC', 'plate_no' => '777777', 'daily_rate' => 1]);
        $car->vehicles()->attach($owned->id);

        $json = (string) json_encode($car->refresh()->publicPayload());

        $this->assertStringNotContainsString('Secret Rent Co', $json);
        $this->assertStringNotContainsString('41.25', $json);
        $this->assertStringNotContainsString('39990000', $json);
        $this->assertStringNotContainsString('777777', $json);
        $this->assertTrue($car->publicPayload()['on_request']);
        $this->assertSame([['from_days' => 1, 'per_day' => 60.0]], $car->publicPayload()['prices']['tiers']);
    }

    public function test_the_sources_tab_shows_the_profit_per_day_and_a_whatsapp_link(): void
    {
        $this->actingAs($this->admin());
        $car = FareCar::query()->create(['name_en' => 'GMC Yukon', 'slug' => 'gmc-yukon', 'rate_1d' => 60, 'rate_1d_enabled' => true]);
        $supplier = RentalSupplier::query()->create(['company' => 'Al Noor Rent', 'whatsapp' => '3999 0000']);
        $this->assertSame('https://wa.me/97339990000', $supplier->whatsappUrl());

        Livewire::test(FareCarForm::class, ['id' => $car->id])
            ->call('setTab', 'sources')
            ->call('addSource')
            ->set('sources.0.supplier_id', (string) $supplier->id)
            ->set('sources.0.their_price_per_day', '45')
            ->assertSee('https://wa.me/97339990000')
            ->assertSee('Profit per day')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(45.0, $car->sources()->sole()->their_price_per_day);
    }

    public function test_the_list_switches_a_car_on_and_the_shared_lists_open(): void
    {
        $this->actingAs($this->admin());
        $car = FareCar::query()->create(['name_en' => 'Mercedes Vito', 'slug' => 'mercedes-vito', 'rate_1d' => 50, 'rate_1d_enabled' => true]);

        Livewire::test(FareCars::class)->assertSee('Mercedes Vito')->call('toggleActive', $car->id);
        $this->assertTrue($car->refresh()->active);

        Livewire::test(Suppliers::class)->assertOk();
        Livewire::test(DeliveryPlaces::class)->assertOk();
        Livewire::test(FareCarForm::class, ['id' => $car->id])->assertSet('name_en', 'Mercedes Vito');
        Livewire::test(\Modules\Rental\Livewire\SupplierForm::class)->assertOk();
        Livewire::test(\Modules\Rental\Livewire\DeliveryPlaceForm::class)->assertOk();    }
}
