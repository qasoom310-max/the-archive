<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Rental\Livewire\DeliveryPlaceForm;
use Modules\Rental\Livewire\ExtraForm;
use Modules\Rental\Livewire\FareCarForm;
use Modules\Rental\Livewire\SupplierForm;
use Modules\Rental\Livewire\Suppliers;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\FareCarImage;
use Modules\Rental\Models\RentalExtra;
use Modules\Rental\Models\RentalOrder;
use Modules\Rental\Models\RentalSupplier;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Services\FareCarImages;
use Modules\Rental\Support\OrderImporter;
use Tests\TestCase;

/**
 * Fixes from the independent review of Rent Car Fares (2026-12-06).
 */
final class RentalFareReviewFixesTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleManager::class)->install('rental');
    }

    private function car(): FareCar
    {
        return FareCar::query()->create(['name_en' => 'Ford Expedition', 'slug' => 'ford-expedition', 'rate_1d' => 45, 'rate_1d_enabled' => true]);
    }

    private function viewer(): User
    {
        return User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares']]);
    }

    private function png(int $w, int $h): string
    {
        $path = tempnam(sys_get_temp_dir(), 'car') . '.png';
        $img = imagecreatetruecolor($w, $h);
        imagepng($img, $path);
        imagedestroy($img);

        return $path;
    }

    // 1. Fleet plates are for the people who may change fares only.
    public function test_a_viewer_never_receives_the_fleet_plates(): void
    {
        $car = $this->car();
        $owned = Vehicle::query()->create(['name' => 'FORD EXPEDITION', 'plate_no' => '424242', 'daily_rate' => 40]);
        $car->vehicles()->attach($owned->id);
        $this->actingAs($this->viewer());

        $form = Livewire::test(FareCarForm::class, ['id' => $car->id]);
        $form->assertSet('vehicleIds', [])->assertDontSee('424242')->assertDontSee('Our cars');
        $form->call('setTab', 'fleet')->assertSet('tab', 'car');
        Livewire::withQueryParams(['tab' => 'fleet'])->test(FareCarForm::class, ['id' => $car->id])->assertSet('tab', 'car')->assertDontSee('424242');

        $this->actingAs(User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares_edit']]));
        Livewire::withQueryParams(['tab' => 'fleet'])->test(FareCarForm::class, ['id' => $car->id])->assertSee('424242');
    }

    // 2. The record pages check access before loading anything.
    public function test_record_pages_refuse_before_showing_anything(): void
    {
        $supplier = RentalSupplier::query()->create(['company' => 'Hidden Rent Co']);
        $extra = RentalExtra::query()->create(['name_en' => 'Child seat', 'price' => 3]);
        $place = \Modules\Rental\Models\DeliveryPlace::query()->create(['name_en' => 'Airport', 'fee' => 5]);

        $this->actingAs($this->viewer());
        Livewire::test(SupplierForm::class, ['id' => $supplier->id])->assertForbidden()->assertDontSee('Hidden Rent Co');
        Livewire::test(Suppliers::class)->assertForbidden();
        Livewire::test(ExtraForm::class, ['id' => $extra->id])->assertOk();
        Livewire::test(ExtraForm::class)->assertForbidden(); // a viewer cannot open "new"

        $this->actingAs(User::factory()->create(['is_admin' => false]));
        Livewire::test(ExtraForm::class, ['id' => $extra->id])->assertForbidden();
        Livewire::test(DeliveryPlaceForm::class, ['id' => $place->id])->assertForbidden();

        $this->actingAs(User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares_edit']]));
        Livewire::test(SupplierForm::class, ['id' => $supplier->id])->assertOk()->assertSee('Hidden Rent Co');
    }

    // 3. A huge picture is refused before GD tries to open it.
    public function test_a_picture_with_too_many_pixels_is_refused_politely(): void
    {
        Storage::fake('public');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('12 million pixels');

        app(FareCarImages::class)->store($this->png(6000, 4500)); // 27 million
    }

    // 4. A phone photo stored sideways is turned upright.
    public function test_exif_orientation_turns_the_picture_the_right_way(): void
    {
        $wide = fn (): \GdImage => imagecreatetruecolor(200, 100);

        foreach ([1 => [200, 100], 2 => [200, 100], 3 => [200, 100], 4 => [200, 100], 5 => [100, 200], 6 => [100, 200], 7 => [100, 200], 8 => [100, 200]] as $orientation => $size) {
            $out = FareCarImages::orient($wide(), $orientation);
            $this->assertSame($size, [imagesx($out), imagesy($out)], "orientation {$orientation}");
        }

        // A 2×1 strip with a red left pixel. Clockwise (6), the left end goes to
        // the top; anticlockwise (8), to the bottom.
        $strip = function (): \GdImage {
            $img = imagecreatetruecolor(2, 1);
            imagesetpixel($img, 0, 0, 0xFF0000);

            return $img;
        };
        $clockwise = FareCarImages::orient($strip(), 6);
        $this->assertSame([0xFF0000, 0], [imagecolorat($clockwise, 0, 0), imagecolorat($clockwise, 0, 1)]);
        $anticlockwise = FareCarImages::orient($strip(), 8);
        $this->assertSame([0, 0xFF0000], [imagecolorat($anticlockwise, 0, 0), imagecolorat($anticlockwise, 0, 1)]);
    }

    // 5. The extras migration is safe to run twice, and does not roll back over data.
    public function test_the_extras_migration_can_run_twice_and_refuses_to_lose_data_on_rollback(): void
    {
        $car = $this->car();
        $migration = require base_path('Modules/Rental/database/migrations/2026_12_06_900076_shared_rental_extras.php');
        $oldTable = function () use ($car): void {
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
            DB::table('rental_fare_extras')->insert(['fare_car_id' => $car->id, 'name_en' => 'Child seat', 'price' => 3, 'per' => 'day', 'enabled' => true]);
        };

        $oldTable();
        $migration->up();
        $oldTable(); // the old table is back with the same rows (a retried deploy)
        $migration->up();

        $this->assertSame(1, RentalExtra::query()->count());
        $this->assertSame(1, DB::table('rental_fare_car_extra')->count());

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    // 6. An admin scoped to another app does not see Rent Car Fares.
    public function test_an_admin_scoped_to_another_app_cannot_read_rent_car_fares(): void
    {
        $posAdmin = User::factory()->create(['is_admin' => true, 'admin_apps' => ['pos']]);
        $rentalAdmin = User::factory()->create(['is_admin' => true, 'admin_apps' => ['rental']]);
        $access = app(AccessControl::class);

        $this->assertFalse($posAdmin->seesReportPage('rent_fares'));
        $this->assertFalse($access->allows($posAdmin, 'rental.fare_car', Permission::Read));
        $this->assertTrue($access->allows($rentalAdmin, 'rental.fare_car', Permission::Write));
    }

    // 7. An order brought in from the old system keeps its delivery untaxed.
    public function test_an_imported_legacy_order_keeps_delivery_untaxed(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $path = tempnam(sys_get_temp_dir(), 'ord') . '.csv';
        file_put_contents($path, "Reference,Customer,Car,Pick-up,Return,Total,Received,Status,Payment\nRO/00104,Qassim,,2026-06-10,2026-06-12,60,10,Active,Partial\n");

        app(OrderImporter::class)->import($path);

        $this->assertFalse(RentalOrder::query()->sole()->delivery_taxed);
    }

    // 8. Deleting a card removes its picture files; removing a picture keeps exactly one main.
    public function test_pictures_leave_no_files_behind_and_one_main_stays(): void
    {
        Storage::fake('public');
        $car = $this->car();
        $service = app(FareCarImages::class);
        $a = $service->add($car, $this->png(400, 300));
        $b = $service->add($car, $this->png(400, 300));
        $service->makeMain($b);
        $this->assertSame([$b->id], FareCarImage::query()->where('is_main', true)->pluck('id')->all());

        $service->remove($b);
        $this->assertSame([$a->id], FareCarImage::query()->where('is_main', true)->pluck('id')->all());
        Storage::disk('public')->assertMissing($b->path);

        $paths = [$a->path, $a->sizePath(600), $a->sizePath(300)];
        $car->delete();
        foreach ($paths as $path) {
            Storage::disk('public')->assertMissing($path);
        }
        $this->assertSame(0, FareCarImage::query()->count());
    }

    // Nit: a tampered FAQ value (an array) does not crash the save.
    public function test_a_tampered_faq_value_does_not_crash_the_save(): void
    {
        $car = $this->car();
        $this->actingAs(User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares_edit']]));

        // Non-text answers are refused by validation…
        Livewire::test(FareCarForm::class, ['id' => $car->id])
            ->set('faq', [['q_en' => ['x'], 'a_en' => 5, 'q_ar' => 'سؤال', 'a_ar' => 'جواب']])
            ->call('save')
            ->assertHasErrors(['faq.0.q_en', 'faq.0.a_en']);

        // …and a whole row sent as plain text (which validation never sees) no
        // longer crashes the save: it is simply dropped.
        Livewire::test(FareCarForm::class, ['id' => $car->id])
            ->set('faq', ['just text', ['q_en' => 'Saudi?', 'a_en' => 'Yes', 'q_ar' => '', 'a_ar' => '']])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([['q_en' => 'Saudi?', 'a_en' => 'Yes', 'q_ar' => '', 'a_ar' => '']], $car->refresh()->faq);
    }
}
