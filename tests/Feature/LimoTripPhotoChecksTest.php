<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Team\DutyCatalog;
use App\Models\AbdullahMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Limousine\Livewire\TripPhotoChecks;
use Modules\Limousine\Livewire\TripRecord;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoTripRun;
use Modules\Limousine\Support\DashboardReader;
use Modules\Limousine\Support\DriverTripLink;
use Modules\Rental\Models\Vehicle;
use Modules\WhatsApp\Models\AssistantConfiguration;
use Tests\TestCase;

/**
 * Dashboard photos come only from the trip page's live camera, and every
 * ended trip waits for the office's check: approve, correct a number (the
 * driver's own value kept) or reject (reason required, owner told).
 */
final class LimoTripPhotoChecksTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private LimoDriver $driver;

    private Vehicle $car;

    private LimoLeg $leg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutDefer();
        Mail::fake();
        $this->owner = User::factory()->create(['name' => 'Owner', 'is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($this->owner);
        app(ModuleManager::class)->install('rental');
        app(ModuleManager::class)->install('limousine');
        app(ModuleManager::class)->install('whatsapp');
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
        AssistantConfiguration::query()->create(['ai_api_key' => 'sk-test', 'enabled' => false]);
        Storage::fake(LimoTripRun::DISK);
        app()->instance(DashboardReader::class, new class implements DashboardReader
        {
            public function read(string $apiKey, string $model, string $image, string $mime): array
            {
                return ['readable' => true, 'km' => 52340, 'fuel_eighths' => 6, 'fuel_readable' => true];
            }
        });

        $this->car = Vehicle::query()->create(['name' => 'GMC Yukon', 'plate_no' => '363899', 'active' => true, 'odometer' => 52000]);
        $this->driver = LimoDriver::query()->create(['name' => 'Sam Driver', 'phone' => '+973 3000 0000']);
        $customer = LimoCustomer::query()->create(['name' => 'Demo Co', 'email' => 'ops@demo.test']);
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'fare' => 30, 'pax_name' => 'Mr Demo']);
        $this->leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_CONFIRMED,
            'from_location' => 'Demo Hotel', 'from_country' => 'BH', 'to_location' => 'Airport', 'start_at' => now()->addHours(3), 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'driver_id' => $this->driver->id, 'driver' => 'Sam Driver',
            'car_id' => $this->car->id,
        ]);
    }

    private function link(): string
    {
        return (string) DriverTripLink::for($this->leg);
    }

    /** The driver starts and ends the trip from his link with camera photos. */
    private function driveTrip(int $startKm = 52340, int $endKm = 52400): LimoTripRun
    {
        $link = $this->link();
        $this->post($link, ['action' => 'photo', 'source' => 'camera', 'file' => UploadedFile::fake()->image('d.jpg', 800, 600)])->assertOk();
        $this->post($link, ['action' => 'start', 'km' => $startKm, 'fuel' => 6])->assertOk();
        $this->post($link, ['action' => 'photo', 'source' => 'camera', 'file' => UploadedFile::fake()->image('d.jpg', 800, 600)])->assertOk();
        $this->post($link, ['action' => 'end', 'km' => $endKm, 'fuel' => 5])->assertOk();

        return LimoTripRun::query()->where('leg_id', $this->leg->id)->sole();
    }

    public function test_the_driver_page_has_a_live_camera_and_no_file_picker(): void
    {
        $this->get($this->link())->assertOk()
            ->assertSee('data-camera', false)
            ->assertSee('getUserMedia', false)
            ->assertDontSee('type="file"', false)
            ->assertSee('call the office', false)
            // The main lens at 1x, and a sideways 4:3 frame (resources/js/driver-camera.js).
            ->assertSee('driver-camera', false)
            ->assertSee('data-camera-frame', false)
            ->assertSee('driverCamera.open', false)
            ->assertSee('driverCamera.capture', false);
    }

    public function test_a_photo_not_from_the_live_camera_is_refused(): void
    {
        $this->post($this->link(), ['action' => 'photo', 'file' => UploadedFile::fake()->image('gallery.jpg', 800, 600)])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Refresh the page and take the photo with the camera. / حدّث الصفحة والتقط الصورة بالكاميرا.']);
        $this->assertNull(LimoTripRun::query()->first()?->start_photo);

        $this->post($this->link(), ['action' => 'photo', 'source' => 'camera', 'file' => UploadedFile::fake()->image('d.jpg', 800, 600)])->assertOk();
        $this->assertSame(LimoTripRun::SOURCE_CAMERA, LimoTripRun::query()->sole()->start_photo_source);
    }

    /**
     * The check list hands its dashboard photos to the queue (a few at a
     * time), and the browser may keep one it got by its versioned address.
     * A retake is another file, so another address: never the old photo.
     */
    public function test_the_check_list_queues_its_photos_and_a_retake_is_a_new_address(): void
    {
        $run = $this->driveTrip();

        $html = Livewire::test(TripPhotoChecks::class)->html();
        foreach (['start', 'end'] as $stage) {
            $this->assertStringContainsString('data-photo-src="' . e($run->photoUrl($stage)) . '"', $html);
        }
        $this->assertDoesNotMatchRegularExpression('/<img[^>]*\ssrc="[^"]*trip-run/', $html);

        $kept = (string) $this->get($run->photoUrl('end'))->assertOk()->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $kept);
        $this->assertStringContainsString('max-age=28800', $kept);
        $bare = (string) $this->get(route('limousine.trip_run.photo', ['run' => $run->id, 'stage' => 'end']))->assertOk()->headers->get('Cache-Control');
        $this->assertStringNotContainsString('max-age', $bare);

        $before = $run->photoUrl('end');
        $run->forceFill(['end_photo' => 'another/file.jpg']);
        $this->assertNotSame($before, $run->photoUrl('end'));
    }

    public function test_an_ended_trip_waits_for_the_check_and_is_a_duty_until_approved(): void
    {
        $run = $this->driveTrip();
        $this->assertTrue($run->awaitsReview());

        $items = (new DutyCatalog())->items('limo.trip_photos', Carbon::now());
        $this->assertCount(1, $items);
        $this->assertStringContainsString('/app/limousine/trip-photo-checks?run=' . $run->id, $items[0]->url);

        Livewire::test(TripPhotoChecks::class)
            ->assertSee('Sam Driver')->assertSee('363899')->assertSee('52,340')
            ->call('approve', $run->id)->assertHasNoErrors();

        $run->refresh();
        $this->assertSame(LimoTripRun::REVIEW_APPROVED, $run->review_state);
        $this->assertSame('Owner', $run->reviewed_by);
        $this->assertSame([], (new DutyCatalog())->items('limo.trip_photos', Carbon::now()));

        // A decision is final: a second press is refused, not overwritten.
        Livewire::test(TripPhotoChecks::class)->call('reject', $run->id)->assertHasErrors();
        Livewire::test(TripPhotoChecks::class)->set("reason.{$run->id}", 'late')->call('reject', $run->id)->assertHasErrors("card.{$run->id}");
        $this->assertSame(LimoTripRun::REVIEW_APPROVED, $run->refresh()->review_state);
    }

    public function test_a_correction_keeps_the_drivers_values_and_brings_the_cars_km_down(): void
    {
        $run = $this->driveTrip(52340, 59999); // misread end KM
        $this->assertSame(59999, $this->car->refresh()->odometer);

        Livewire::test(TripPhotoChecks::class)
            ->call('openForm', 'fix', $run->id)
            ->set("fix.{$run->id}.end_km", '52399')
            ->call('correct', $run->id)->assertHasErrors("fix.{$run->id}.note")
            ->set("fix.{$run->id}.note", 'AI read the trip meter')
            ->call('correct', $run->id)->assertHasNoErrors();

        $run->refresh();
        $this->assertSame(LimoTripRun::REVIEW_CORRECTED, $run->review_state);
        $this->assertSame(52399, $run->end_km);
        $this->assertSame(['end_km' => 59999], $run->review_original);
        $this->assertSame(52399, $this->car->refresh()->odometer);
    }

    public function test_a_rejection_needs_a_reason_and_tells_the_owner(): void
    {
        $run = $this->driveTrip();

        Livewire::test(TripPhotoChecks::class)
            ->call('reject', $run->id)->assertHasErrors("reason.{$run->id}")
            ->set("reason.{$run->id}", 'Photo of another car')
            ->call('reject', $run->id)->assertHasNoErrors();

        $this->assertSame(LimoTripRun::REVIEW_REJECTED, $run->refresh()->review_state);
        $message = AbdullahMessage::query()->where('kind', 'trip_photo_rejected')->sole();
        $this->assertSame($this->owner->id, $message->user_id);
        $this->assertStringContainsString('Photo of another car', (string) $message->body);

        Livewire::test(TripPhotoChecks::class)->set('tab', 'rejected')->assertSee('Photo of another car');
    }

    public function test_someone_without_write_access_cannot_decide(): void
    {
        $run = $this->driveTrip();
        $viewer = User::factory()->create(['is_admin' => false]);

        Livewire::actingAs($viewer)->test(TripPhotoChecks::class)->assertForbidden();
        $this->assertNull($run->refresh()->review_state);
    }

    public function test_a_photo_with_camera_data_is_flagged_as_maybe_from_the_gallery(): void
    {
        // A real phone JPEG starts with an EXIF block; a canvas JPEG never does.
        $exifJpeg = "\xFF\xD8\xFF\xE1\x00\x10Exif\x00\x00" . str_repeat("\x00", 64) . "\xFF\xD9";
        $this->assertTrue(\Modules\Limousine\Services\DriverTrip::hasExif($exifJpeg));
        $this->assertFalse(\Modules\Limousine\Services\DriverTrip::hasExif((string) UploadedFile::fake()->image('d.jpg')->get()));

        $this->post($this->link(), ['action' => 'photo', 'source' => 'camera', 'file' => UploadedFile::fake()->createWithContent('g.jpg', $exifJpeg)])->assertOk();
        $this->assertStringContainsString('may be from the gallery', implode(' ', LimoTripRun::query()->sole()->flags ?? []));
    }

    public function test_only_jpeg_photos_are_taken(): void
    {
        $this->withHeaders(['Accept' => 'application/json'])->post($this->link(), ['action' => 'photo', 'source' => 'camera', 'file' => UploadedFile::fake()->image('d.png', 800, 600)])
            ->assertStatus(422);
    }

    public function test_a_rejection_puts_the_cars_km_back(): void
    {
        $this->driveTrip(52340, 52400);
        LimoTripRun::query()->update(['review_state' => LimoTripRun::REVIEW_APPROVED]);
        // A second trip from a different car's photo: KM far beyond the car.
        $customer = LimoCustomer::query()->first();
        $booking = LimoBooking::query()->create(['customer_id' => $customer->id, 'fare' => 30]);
        $this->leg = $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_CONFIRMED,
            'from_location' => 'A', 'from_country' => 'BH', 'to_location' => 'B', 'start_at' => now()->addHours(5), 'days' => 1,
            'rate' => 30, 'rate_basis' => 'trip', 'net_amount' => 30, 'driver_id' => $this->driver->id, 'driver' => 'Sam Driver', 'car_id' => $this->car->id,
        ]);
        $forged = $this->driveTrip(88000, 88100);
        $this->assertSame(88100, $this->car->refresh()->odometer);

        Livewire::test(TripPhotoChecks::class)->set("reason.{$forged->id}", 'Another car')->call('reject', $forged->id)->assertHasNoErrors();

        $this->assertSame(52400, $this->car->refresh()->odometer);
        $this->assertSame(['car_km' => 88100], $forged->refresh()->review_original);
    }

    public function test_the_office_cannot_start_a_finished_trip_or_start_twice(): void
    {
        $this->leg->update(['status' => LimoLeg::STATUS_CANCELLED]);
        Livewire::test(TripRecord::class, ['leg' => $this->leg->id])->assertDontSee('Start trip for the driver');
        $this->assertSame('This trip is finished or cancelled.', app(\Modules\Limousine\Services\DriverTrip::class)
            ->startByOffice($this->leg->refresh(), $this->driver->id, 52350, 6, 'Office', 'x'));

        // The status button set it active with no record: the form still shows.
        $this->leg->update(['status' => LimoLeg::STATUS_ACTIVE]);
        Livewire::test(TripRecord::class, ['leg' => $this->leg->id])->assertSee('Start trip for the driver');
        $trips = app(\Modules\Limousine\Services\DriverTrip::class);
        $this->assertNull($trips->startByOffice($this->leg->refresh(), $this->driver->id, 52350, 6, 'Office', 'camera'));
        $this->assertSame('The driver has already started this trip.', $trips->startByOffice($this->leg->refresh(), $this->driver->id, 52350, 6, 'Office', 'camera'));
    }

    public function test_the_office_starts_the_trip_when_the_camera_will_not_open(): void
    {
        Livewire::test(TripRecord::class, ['leg' => $this->leg->id])
            ->assertSee('Start trip for the driver')
            ->set('startKm', '52350')->set('startFuel', '6')
            ->call('startForDriver')->assertHasErrors('startNote')
            ->set('startNote', 'Camera does not open on his phone')
            ->call('startForDriver')->assertHasNoErrors();

        $run = LimoTripRun::query()->sole();
        $this->assertTrue($run->isStarted());
        $this->assertSame(LimoTripRun::SOURCE_OFFICE, $run->start_photo_source);
        $this->assertSame(LimoLeg::STATUS_ACTIVE, $this->leg->refresh()->status);
        $this->assertStringContainsString('Started by the office', implode(' ', $run->flags ?? []));
    }
}
