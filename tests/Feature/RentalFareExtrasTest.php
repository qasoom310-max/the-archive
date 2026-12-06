<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Navigation\ModuleMenu;
use App\Models\Ir\IrModule;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\Rental\Livewire\ExtraForm;
use Modules\Rental\Livewire\Extras;
use Modules\Rental\Livewire\FareCarForm;
use Modules\Rental\Livewire\FareCars;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\RentalExtra;
use Tests\TestCase;

/**
 * Rent Car Fares follow-up (owner, 2026-12-06):
 *  - extras are ONE shared list; each car switches one off, and sets its own
 *    price where the extra allows it (option B);
 *  - Rent Car Fares lives beside Website fares, not inside Rent A Car.
 */
final class RentalFareExtrasTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
    }

    private function car(string $name = 'GMC Yukon'): FareCar
    {
        return FareCar::query()->create(['name_en' => $name, 'slug' => FareCar::slugFor($name), 'rate_1d' => 60, 'rate_1d_enabled' => true]);
    }

    public function test_every_active_shared_extra_is_offered_unless_the_car_switches_it_off(): void
    {
        $seat = RentalExtra::query()->create(['name_en' => 'Child seat', 'name_ar' => 'مقعد أطفال', 'price' => 3, 'per' => 'day', 'sort' => 1]);
        $insurance = RentalExtra::query()->create(['name_en' => 'Full insurance', 'price' => 5, 'per' => 'day', 'price_per_car' => true, 'sort' => 2]);
        $cleaning = RentalExtra::query()->create(['name_en' => 'Cleaning', 'price' => 10, 'per' => 'booking', 'sort' => 3]);
        RentalExtra::query()->create(['name_en' => 'Old GPS', 'price' => 2, 'active' => false, 'sort' => 4]);
        $car = $this->car();
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(FareCarForm::class, ['id' => $car->id])
            ->assertSet('extras.' . $seat->id . '.on', true)
            ->set('extras.' . $cleaning->id . '.on', false)
            ->set('extras.' . $insurance->id . '.price', '12.5')
            // A price on an extra that does not allow one is ignored.
            ->set('extras.' . $seat->id . '.price', '99')
            ->call('save')
            ->assertHasNoErrors();

        $offered = collect($car->refresh()->offeredExtras())->mapWithKeys(fn (array $o): array => [$o['extra']->name_en => $o['price']])->all();
        $this->assertSame(['Child seat' => 3.0, 'Full insurance' => 12.5], $offered);
        // Only what differs from the shared list is stored.
        $this->assertSame(2, DB::table('rental_fare_car_extra')->where('fare_car_id', $car->id)->count());

        $public = $car->publicPayload()['extras'];
        $this->assertSame(['en' => 'Child seat', 'ar' => 'مقعد أطفال'], $public[0]['name']);
        $this->assertSame(['price' => 12.5, 'per' => 'day'], ['price' => $public[1]['price'], 'per' => $public[1]['per']]);
        $this->assertCount(2, $public);

        // The shared price changes for every car that has no price of its own.
        $seat->update(['price' => 4]);
        $insurance->update(['price_per_car' => false]);
        $prices = collect($car->refresh()->offeredExtras())->map(fn (array $o): float => $o['price'])->all();
        $this->assertSame([4.0, 5.0], $prices, 'An override only counts while the extra allows per-car prices.');
    }

    public function test_old_per_car_extras_move_into_the_shared_list(): void
    {
        $a = $this->car('Toyota Camry');
        $b = $this->car('Lexus ES');
        $c = $this->car('Nissan Sunny');
        // Put the step-1 table back as it was, with rows in it.
        Schema::create('rental_fare_extras', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('fare_car_id');
            $table->string('name_en');
            $table->string('name_ar')->nullable();
            $table->decimal('price', 10, 3)->default(0);
            $table->string('per', 10)->default('booking');
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });
        DB::table('rental_fare_extras')->insert([
            ['fare_car_id' => $a->id, 'name_en' => 'Child seat', 'name_ar' => 'مقعد', 'price' => 3, 'per' => 'day', 'enabled' => true, 'sort' => 0],
            ['fare_car_id' => $b->id, 'name_en' => 'child seat ', 'name_ar' => null, 'price' => 3, 'per' => 'day', 'enabled' => false, 'sort' => 0],
            ['fare_car_id' => $a->id, 'name_en' => 'Full insurance', 'name_ar' => null, 'price' => 5, 'per' => 'day', 'enabled' => true, 'sort' => 1],
            ['fare_car_id' => $b->id, 'name_en' => 'Full insurance', 'name_ar' => null, 'price' => 5, 'per' => 'day', 'enabled' => true, 'sort' => 1],
            ['fare_car_id' => $c->id, 'name_en' => 'Full insurance', 'name_ar' => null, 'price' => 9, 'per' => 'day', 'enabled' => true, 'sort' => 1],
        ]);

        (require base_path('Modules/Rental/database/migrations/2026_12_06_900076_shared_rental_extras.php'))->up();

        $this->assertFalse(Schema::hasTable('rental_fare_extras'));
        $seat = RentalExtra::query()->where('name_en', 'Child seat')->sole();
        $this->assertSame([3.0, 'day', false, 'مقعد'], [$seat->price, $seat->per, $seat->price_per_car, $seat->name_ar]);
        $insurance = RentalExtra::query()->where('name_en', 'Full insurance')->sole();
        $this->assertSame(5.0, $insurance->price, 'The price most cars charge becomes the shared one.');
        $this->assertTrue($insurance->price_per_car, 'A car charged differently, so cars may set their own price.');
        $this->assertSame(2, RentalExtra::query()->count());

        $this->assertFalse((bool) DB::table('rental_fare_car_extra')->where(['fare_car_id' => $b->id, 'extra_id' => $seat->id])->value('enabled'));
        $this->assertSame(9.0, (float) DB::table('rental_fare_car_extra')->where(['fare_car_id' => $c->id, 'extra_id' => $insurance->id])->value('price_override'));
        $this->assertNull(DB::table('rental_fare_car_extra')->where(['fare_car_id' => $a->id, 'extra_id' => $insurance->id])->value('price_override'));
        $this->assertSame([9.0], array_map(fn (array $o): float => $o['price'], $c->refresh()->offeredExtras()));
    }

    public function test_rent_car_fares_is_not_in_the_rent_a_car_menu_any_more(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $module = IrModule::query()->where('name', 'rental')->sole();

        $models = array_column(app(ModuleMenu::class)->items($module, $admin), 'model');

        $this->assertContains('rental.order', $models);
        foreach (['rental.fare_car', 'rental.supplier', 'rental.delivery_place', 'rental.extra'] as $hidden) {
            $this->assertNotContains($hidden, $models);
        }
    }

    public function test_people_who_see_website_fares_see_rent_car_fares(): void
    {
        $car = $this->car();
        $named = User::factory()->create(['is_admin' => false, 'report_pages' => ['fares']]);
        $ownKey = User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares']]);
        $nobody = User::factory()->create(['is_admin' => false]);

        $this->assertTrue($named->seesReportPage('rent_fares'), 'Given Website fares by name: sees Rent Car Fares too.');
        $this->assertTrue($ownKey->seesReportPage('rent_fares'));
        $this->assertFalse($ownKey->seesReportPage('fares'), 'Its own key does not open Website fares.');
        $this->assertFalse($nobody->seesReportPage('rent_fares'));
        $this->assertArrayHasKey('rent_fares', User::REPORT_PAGES);

        $this->actingAs($ownKey);
        Livewire::test(FareCars::class)->assertSee('GMC Yukon');
        Livewire::test(FareCarForm::class, ['id' => $car->id])->assertSet('name_en', 'GMC Yukon');

        $this->actingAs($nobody);
        Livewire::test(FareCars::class)->assertForbidden();
    }

    // ── Only the people ticked "Can change Rent Car Fares" (and admins) change anything (owner, 2026-12-06) ──

    public function test_a_viewer_can_open_everything_but_every_change_is_refused(): void
    {
        $car = $this->car();
        $car->forceFill(['rate_3d' => 50, 'rate_3d_enabled' => true])->save();
        $extra = RentalExtra::query()->create(['name_en' => 'Child seat', 'price' => 3]);
        $place = \Modules\Rental\Models\DeliveryPlace::query()->create(['name_en' => 'Airport', 'fee' => 5]);
        $viewer = User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares']]);
        $this->actingAs($viewer);

        $this->assertFalse($viewer->canEditRentFares());
        $list = Livewire::test(FareCars::class);
        $list->assertDontSee('/app/rental/fare_car/new')->assertDontSee('role="switch"', false);
        $list->call('toggleActive', $car->id)->assertForbidden();

        $form = Livewire::test(FareCarForm::class, ['id' => $car->id]);
        $form->assertSee('disabled', false)->assertDontSee('wire:target="save"', false);
        $form->set('rate_1d', '1')->call('save')->assertForbidden();
        Livewire::test(FareCarForm::class, ['id' => $car->id])->call('addFaq')->assertForbidden();
        Livewire::test(FareCarForm::class, ['id' => $car->id])->call('removeImage', 1)->assertForbidden();
        Livewire::test(FareCarForm::class)->assertForbidden();
        $this->assertSame(60.0, $car->refresh()->rate_1d);
        $this->assertFalse($car->active);

        // The shared lists open read-only, with no New.
        Livewire::test(Extras::class)->assertOk()->assertDontSee('/app/rental/extra/new');
        Livewire::test(\Modules\Rental\Livewire\DeliveryPlaces::class)->assertOk()->assertDontSee('/app/rental/delivery_place/new');
        $access = app(\App\Erp\Security\AccessControl::class);
        foreach (['rental.extra', 'rental.delivery_place', 'rental.fare_car'] as $model) {
            $this->assertTrue($access->allows($viewer, $model, \App\Erp\Security\Permission::Read), $model);
            foreach ([\App\Erp\Security\Permission::Write, \App\Erp\Security\Permission::Create, \App\Erp\Security\Permission::Unlink] as $perm) {
                $this->assertFalse($access->allows($viewer, $model, $perm), $model . ' ' . $perm->name);
            }
        }
        // The engine's form shows no Save and refuses one sent anyway.
        $props = ['model' => RentalExtra::class, 'modelKey' => 'rental.extra', 'recordId' => $extra->id, 'title' => 'Extra'];
        Livewire::test(\App\Livewire\Views\FormView::class, $props)->assertSee('<fieldset class="contents" disabled', false);
        // Changing a box (it saves by itself) and pressing Save are both refused.
        Livewire::test(\App\Livewire\Views\FormView::class, $props)->set('form.price', 99)->assertForbidden();
        Livewire::test(\App\Livewire\Views\FormView::class, $props)->call('save')->assertForbidden();
        $newProps = ['model' => RentalExtra::class, 'modelKey' => 'rental.extra', 'title' => 'Extra'];
        Livewire::test(\App\Livewire\Views\FormView::class, $newProps)->assertDontSee('wire:target="save"', false);
        $this->assertSame(3.0, $extra->refresh()->price);
        $this->assertSame(5.0, $place->refresh()->fee);
    }

    public function test_a_viewer_never_sees_suppliers_or_their_prices(): void
    {
        $car = $this->car();
        $supplier = \Modules\Rental\Models\RentalSupplier::query()->create(['company' => 'Secret Rent Co', 'phone' => '39990000']);
        $car->sources()->create(['supplier_id' => $supplier->id, 'their_price_per_day' => 41.25]);
        $viewer = User::factory()->create(['is_admin' => false, 'report_pages' => ['fares']]);
        $this->actingAs($viewer);

        $form = Livewire::test(FareCarForm::class, ['id' => $car->id]);
        $form->assertSet('sources', [])->assertDontSee('Secret Rent Co')->assertDontSee('41.25')->assertDontSee('Sources');
        $form->call('setTab', 'sources')->assertSet('tab', 'car');
        Livewire::withQueryParams(['tab' => 'sources'])->test(FareCarForm::class, ['id' => $car->id])->assertSet('tab', 'car')->assertDontSee('Secret Rent Co');
        Livewire::test(FareCars::class)->assertDontSee('/app/rental/supplier');
        Livewire::test('views.list-view', ['model' => \Modules\Rental\Models\RentalSupplier::class, 'modelKey' => 'rental.supplier', 'title' => 'Car Suppliers'])->assertDontSee('Secret Rent Co');
        $this->assertFalse(app(\App\Erp\Security\AccessControl::class)->allows($viewer, 'rental.supplier', \App\Erp\Security\Permission::Read));
    }

    public function test_someone_ticked_can_change_and_sees_sources(): void
    {
        $car = $this->car();
        $supplier = \Modules\Rental\Models\RentalSupplier::query()->create(['company' => 'Al Noor Rent']);
        $editor = User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares_edit']]);
        $this->assertTrue($editor->canEditRentFares());
        $this->assertTrue($editor->seesReportPage('rent_fares'), 'The edit tick also opens the page.');
        $this->assertArrayHasKey('rent_fares_edit', User::REPORT_PAGES);
        $this->actingAs($editor);

        Livewire::test(FareCars::class)->assertSee('/app/rental/supplier')->call('toggleActive', $car->id);
        $this->assertTrue($car->refresh()->active);
        Livewire::test(FareCarForm::class, ['id' => $car->id])
            ->assertSee('Sources')
            ->call('addSource')->set('sources.0.supplier_id', (string) $supplier->id)->set('sources.0.their_price_per_day', '40')
            ->set('rate_1d', '65')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(65.0, $car->refresh()->rate_1d);
        $this->assertSame(40.0, $car->sources()->sole()->their_price_per_day);
        Livewire::test(FareCarForm::class)->set('name_en', 'Kia Pegas')->set('rate_1d', '9')->call('save')->assertHasNoErrors();
        $this->assertSame(2, FareCar::query()->count());

        // A Rent A Car admin keeps the right too.
        $this->assertTrue(User::factory()->create(['is_admin' => true])->canEditRentFares());
    }

    public function test_the_extras_list_opens_and_the_page_links_to_it(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(Extras::class)->assertOk();
        Livewire::test(ExtraForm::class)->assertOk();
        Livewire::test(FareCars::class)->assertSee('/app/rental/extra')->assertSee('/app/rental/delivery_place')->assertSee('/app/rental/supplier');
    }
}
