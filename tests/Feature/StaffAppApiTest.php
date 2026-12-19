<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Erp\Tenancy\WorkspaceManager;
use App\Jobs\SendExpoPush;
use App\Livewire\Settings\AppDeletionRequests;
use App\Models\AppDeletionRequest;
use App\Models\AppDevice;
use App\Models\ActivityLog;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\AppCrewReminders;
use Modules\Limousine\Services\AppReviewDemo;
use Modules\Limousine\Services\TripCrew;
use Modules\Rental\Models\Vehicle;
use Tests\TestCase;

/**
 * The staff app's API (/api/app/…): signing in with the ERP account, the trips
 * operations work from, putting a car and a driver on one, and the phone
 * notifications about trips still without both inside the 12 hours.
 */
final class StaffAppApiTest extends TestCase
{
    use DatabaseMigrations;

    private const ADDRESS = 'Secret Tower, Road 1234, Seef';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-01 08:00:00');
        app(ModuleManager::class)->install('limousine');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        foreach (glob(storage_path('app/workspaces') . '/*.sqlite') ?: [] as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /** @param array<string, mixed> $attributes */
    private function staff(array $attributes = [], bool $locked = false, bool $reminders = false): User
    {
        $user = User::factory()->create(array_merge(['is_admin' => true, 'password' => Hash::make('right-password')], $attributes));
        if ($locked || $reminders) {
            $user->forceFill(['trip_details_locked' => $locked, 'trip_reminders' => $reminders])->save();
        }

        return $user->fresh() ?? $user;
    }

    private function signIn(User $user): void
    {
        // A real token, as the app holds one: the request goes the whole way
        // through the token check on Main and into the right database.
        $this->app["auth"]->forgetGuards();
        $this->withToken($user->createToken("test")->plainTextToken);
    }

    private function trip(string $startAt = '2026-11-01 18:00:00'): LimoLeg
    {
        $customer = LimoCustomer::query()->create(['name' => 'Ministry Travel Desk']);
        $booking = LimoBooking::query()->create([
            'reference' => 'BK/' . random_int(10000, 99999),
            'customer_id' => $customer->id,
            'pickup_at' => $startAt,
            'status' => LimoBooking::STATUS_CONFIRMED,
        ]);
        $booking->forceFill(['pax_name' => 'Mr Tan', 'pax_contact' => '39112233'])->saveQuietly();

        $leg = LimoLeg::query()->create([
            'legable_type' => LimoBooking::class,
            'legable_id' => $booking->id,
            'sequence' => 0,
            'reference' => '30777',
            'status' => LimoLeg::STATUS_CONFIRMED,
            'start_at' => $startAt,
            'from_location' => self::ADDRESS,
            'to_location' => 'Bahrain Airport',
            'rate' => 12, 'net_amount' => 12,
        ]);
        $leg->forceFill(['from_country' => 'BH', 'to_country' => 'BH'])->saveQuietly();

        return $leg->fresh() ?? $leg;
    }

    private function car(): Vehicle
    {
        $car = new Vehicle();
        $car->forceFill(['name' => 'Mercedes E-Class', 'plate_no' => '54321', 'status' => 'available', 'active' => true])->save();

        return $car;
    }

    private function driver(): LimoDriver
    {
        $driver = new LimoDriver();
        $driver->forceFill(['name' => 'Rashid', 'active' => true])->save();

        return $driver;
    }

    /**
     * The driver's trip page and bills page are the module's own web routes,
     * which load at boot, before a test installs the module. Without them no
     * driver link can be made and every trip copies the full message.
     */
    private function withDriverLinks(): void
    {
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();
    }

    // ── The stores' public pages ─────────────────────────────────────

    public function test_the_privacy_policy_and_account_deletion_pages_are_public(): void
    {
        $this->get("/staff-app/privacy")->assertOk()->assertSee("Privacy Policy")->assertSee("سياسة الخصوصية");
        $this->get("/staff-app/account-deletion")->assertOk()->assertSee("Request deletion")->assertSee("mailto:", false);
    }

    public function test_the_support_page_gives_the_company_contacts(): void
    {
        Setting::set('company.email', 'help@example.test');
        Setting::set('company.phone', '+973 1700 0000');

        $this->get('/staff-app/support')->assertOk()
            ->assertSee('help@example.test')
            ->assertSee('+973 1700 0000')
            ->assertSee('there is no sign-up');
    }

    public function test_the_deletion_form_keeps_one_request_and_ignores_robots(): void
    {
        $this->post('/staff-app/account-deletion', ['name' => 'Abbas', 'login' => 'abbas@example.test', 'note' => 'Left the company'])
            ->assertRedirect(route('staff-app.account-deletion'))
            ->assertSessionHas('deletion_requested');
        $this->post('/staff-app/account-deletion', ['name' => 'Abbas', 'login' => 'abbas@example.test']);
        // The hidden field filled in: thanked, nothing kept.
        $this->post('/staff-app/account-deletion', ['name' => 'Bot', 'login' => 'bot@example.test', 'website' => 'http://spam.test'])
            ->assertSessionHas('deletion_requested');

        $this->assertSame(['abbas@example.test'], AppDeletionRequest::query()->pluck('login')->all());
        $this->assertSame(AppDeletionRequest::SOURCE_WEB, AppDeletionRequest::query()->value('source'));

        $this->post('/staff-app/account-deletion', ['login' => 'someone@example.test'])->assertSessionHasErrors('name');
    }

    public function test_asking_for_deletion_in_the_app_is_kept_for_an_admin_to_close(): void
    {
        $user = $this->staff(['email' => 'abbas@example.test', 'name' => 'Abbas']);
        $this->signIn($user);

        $this->postJson('/api/app/account/deletion-request')->assertOk()->assertJsonStructure(['requested_at', 'message']);
        $this->postJson('/api/app/account/deletion-request')->assertOk();

        $request = AppDeletionRequest::query()->sole();
        $this->assertSame(AppDeletionRequest::SOURCE_APP, $request->source);
        $this->assertSame($user->id, $request->user_id);

        // An admin sees it on top of Settings → Users, and closes it.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->staff(['name' => 'The Owner']));
        Livewire::test(AppDeletionRequests::class)
            ->assertSee('abbas@example.test')
            ->call('markDone', $request->id)
            ->assertDontSee('abbas@example.test');
        $this->assertSame('The Owner', $request->fresh()?->handled_by);
    }

    public function test_only_an_admin_sees_the_deletion_requests(): void
    {
        $this->actingAs($this->staff(['is_admin' => false]));

        Livewire::test(AppDeletionRequests::class)->assertForbidden();
    }

    // ── Signing in ──────────────────────────────────────────────────

    public function test_signing_in_returns_a_token_that_opens_the_api(): void
    {
        $user = $this->staff(['email' => 'abbas@example.test']);

        $token = $this->postJson('/api/app/login', ['login' => 'abbas@example.test', 'password' => 'right-password', 'device_name' => 'Abbas iPhone'])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->json('token');

        $this->assertIsString($token);

        $this->withToken($token)->getJson('/api/app/me')
            ->assertOk()
            ->assertJsonPath('user.name', $user->name)
            ->assertJsonPath('can.view_trips', true);
    }

    public function test_a_wrong_password_is_refused(): void
    {
        $this->staff(['email' => 'abbas@example.test']);

        $this->postJson('/api/app/login', ['login' => 'abbas@example.test', 'password' => 'wrong'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('login');
    }

    public function test_an_arabic_phone_is_answered_in_arabic(): void
    {
        $this->staff(["email" => "abbas@example.test"]);

        $this->withHeader("Accept-Language", "ar")
            ->postJson("/api/app/login", ["login" => "abbas@example.test", "password" => "wrong"])
            ->assertStatus(422)
            ->assertJsonPath("errors.login.0", "بيانات الدخول هذه غير صحيحة.");
    }

    public function test_one_account_is_locked_after_ten_wrong_passwords_from_anywhere(): void
    {
        $this->staff(['email' => 'abbas@example.test']);

        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.' . $i])
                ->postJson('/api/app/login', ['login' => 'abbas@example.test', 'password' => 'wrong'])
                ->assertStatus(422);
        }

        // An eleventh address, and even the right password: locked for now.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])
            ->postJson('/api/app/login', ['login' => 'abbas@example.test', 'password' => 'right-password'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('login');
    }

    public function test_a_paused_account_cannot_sign_in(): void
    {
        $this->staff(['email' => 'abbas@example.test', 'is_paused' => true]);

        $this->postJson('/api/app/login', ['login' => 'abbas@example.test', 'password' => 'right-password'])
            ->assertStatus(422);
    }

    public function test_signing_out_ends_the_token(): void
    {
        $this->staff(['email' => 'abbas@example.test']);
        $token = (string) $this->postJson('/api/app/login', ['login' => 'abbas@example.test', 'password' => 'right-password'])->json('token');

        $this->withToken($token)->postJson('/api/app/logout')->assertOk();

        // A fresh app instance, as a new request would be.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/app/me')->assertStatus(401);
    }

    public function test_nothing_opens_without_a_token(): void
    {
        $this->getJson('/api/app/me')->assertStatus(401);
        $this->getJson('/api/app/trips')->assertStatus(401);
    }

    // ── Trips ───────────────────────────────────────────────────────

    public function test_operations_see_the_trips_waiting_for_a_crew(): void
    {
        $this->signIn($this->staff());
        $leg = $this->trip();

        $this->getJson('/api/app/trips?scope=needs_crew')
            ->assertOk()
            ->assertJsonPath('data.0.id', $leg->id)
            ->assertJsonPath('data.0.missing', 'car_and_driver')
            ->assertJsonPath('data.0.urgency', 'due')
            ->assertJsonPath('data.0.pickup', self::ADDRESS);
    }

    public function test_a_locked_operations_user_gets_the_short_version_and_nothing_to_copy(): void
    {
        $this->signIn($this->staff(locked: true));
        $leg = $this->trip();

        $this->getJson('/api/app/trips/' . $leg->id)
            ->assertOk()
            ->assertJsonPath('data.details_hidden', true)
            ->assertJsonPath('data.pickup', '🔒 Bahrain')
            ->assertJsonPath('data.passenger_phone', null)
            ->assertJsonPath('data.copy_text', '');
    }

    public function test_assigning_from_the_phone_starts_the_trip_and_shows_the_details(): void
    {
        $this->signIn($this->staff(locked: true));
        $leg = $this->trip();
        $car = $this->car();
        $driver = $this->driver();

        $this->getJson('/api/app/trips/' . $leg->id . '/crew-options')
            ->assertOk()
            ->assertJsonPath('cars.0.value', $car->id)
            ->assertJsonPath('drivers.0.value', $driver->id);

        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $car->id, 'driver_id' => $driver->id])
            ->assertOk()
            ->assertJsonPath('started', true)
            ->assertJsonPath('data.details_hidden', false)
            ->assertJsonPath('data.pickup', self::ADDRESS);

        $this->assertSame(LimoLeg::STATUS_ACTIVE, $leg->fresh()?->status);
    }

    public function test_the_phone_keeps_the_pay_agreed_with_the_driver(): void
    {
        $this->signIn($this->staff());
        $leg = $this->trip();
        $driver = $this->driver();
        $payType = $driver->pay_type;
        // Agreed in the office: this driver, 15 BD for the trip; no car yet.
        $leg->forceFill(['driver_id' => $driver->id, 'driver' => $driver->name, 'driver_payment' => 15])->saveQuietly();

        // The phone has no pay field: putting the car on keeps the 15 BD, and
        // the driver's own record is left alone.
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $this->car()->id, 'driver_id' => $driver->id])->assertOk();
        $this->assertSame(15.0, $leg->refresh()->driver_payment);
        $this->assertSame($payType, $driver->refresh()->pay_type);

        // Another driver: the 15 BD was agreed with someone else.
        $other = $this->driver();
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $leg->car_id, 'driver_id' => $other->id])->assertOk();
        $this->assertNull($leg->refresh()->driver_payment);
    }

    public function test_a_driver_without_a_car_is_refused_with_the_reason(): void
    {
        $this->signIn($this->staff());
        $leg = $this->trip();

        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['driver_id' => $this->driver()->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('car_id');

        $this->assertSame(LimoLeg::STATUS_CONFIRMED, $leg->fresh()?->status);
    }

    // ── What the phone does not send stays as it is ──────────────────

    public function test_sending_the_car_alone_keeps_the_driver_on_the_trip(): void
    {
        $this->withDriverLinks();
        $this->signIn($this->staff());
        $leg = $this->trip();
        $first = $this->car();
        $driver = $this->driver();
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $first->id, 'driver_id' => $driver->id])->assertOk();

        // Another car, and nothing said about the driver.
        $second = $this->car();
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $second->id])
            ->assertOk()
            ->assertJsonPath('data.car_id', $second->id)
            ->assertJsonPath('data.driver_id', $driver->id)
            ->assertJsonPath('data.copy_kind', 'driver');

        $leg->refresh();
        $this->assertSame($driver->id, $leg->driver_id);
        $this->assertSame($second->id, $leg->car_id);
    }

    public function test_sending_the_driver_alone_keeps_the_car_on_the_trip(): void
    {
        $this->signIn($this->staff());
        $leg = $this->trip();
        $car = $this->car();
        $first = $this->driver();
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $car->id, 'driver_id' => $first->id])->assertOk();

        $second = $this->driver();
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['driver_id' => $second->id])
            ->assertOk()
            ->assertJsonPath('data.car_id', $car->id)
            ->assertJsonPath('data.driver_id', $second->id);

        $leg->refresh();
        $this->assertSame($car->id, $leg->car_id);
        $this->assertSame($second->id, $leg->driver_id);
    }

    public function test_a_blank_car_or_driver_is_not_a_request_to_take_one_off(): void
    {
        $this->signIn($this->staff());
        $leg = $this->trip();
        $car = $this->car();
        $driver = $this->driver();
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $car->id, 'driver_id' => $driver->id])->assertOk();

        // What a form holding nothing sends.
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => null, 'driver_id' => null])->assertOk();
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', [])->assertOk();

        $leg->refresh();
        $this->assertSame($car->id, $leg->car_id);
        $this->assertSame($driver->id, $leg->driver_id);
    }

    public function test_only_saying_so_takes_the_driver_or_the_car_off(): void
    {
        $this->withDriverLinks();
        $this->signIn($this->staff());
        $leg = $this->trip('2026-11-03 18:00:00');
        $car = $this->car();
        $driver = $this->driver();
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $car->id, 'driver_id' => $driver->id])->assertOk();

        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['remove_driver' => true])
            ->assertOk()
            ->assertJsonPath('data.driver_id', null)
            ->assertJsonPath('data.copy_kind', 'full');
        $this->assertNull($leg->refresh()->driver_id);

        // Back on, then the car comes off: saying so wins over a car sent with it.
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $car->id, 'driver_id' => $driver->id])->assertOk();
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $car->id, 'remove_car' => true])->assertOk();
        $this->assertNull($leg->refresh()->car_id);
    }

    // ── What we pay, when the phone (which asks nothing) changes the crew ──

    public function test_the_phone_keeps_what_was_answered_for_the_same_driver_and_starts_again_for_another(): void
    {
        $this->signIn($this->staff());
        $leg = $this->trip();
        $car = $this->car();
        $driver = $this->driver();
        // Answered in the office: not agreed yet with this driver. No car yet.
        $leg->forceFill(['driver_id' => $driver->id, 'driver' => $driver->name, 'driver_pay_answer' => LimoLeg::PAY_NOT_AGREED])->saveQuietly();

        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $car->id])->assertOk();
        $leg->refresh();
        $this->assertSame($driver->id, $leg->driver_id);
        $this->assertSame(LimoLeg::PAY_NOT_AGREED, $leg->driver_pay_answer);
        $this->assertNull($leg->driver_payment);
        $this->assertSame(0, ActivityLog::query()->where('subject', 'Trip 30777')->count());

        // Another driver: that answer was about someone else. It goes, and it
        // is written down.
        $other = new LimoDriver();
        $other->forceFill(['name' => 'Yusuf', 'active' => true])->save();
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['driver_id' => $other->id])->assertOk();
        $leg->refresh();
        $this->assertSame($other->id, $leg->driver_id);
        $this->assertNull($leg->driver_pay_answer);
        $this->assertNull($leg->driver_payment);
        $this->assertSame(
            ['Driver changed. What we pay Rashid was cleared: not agreed yet.'],
            ActivityLog::query()->where('subject', 'Trip 30777')->pluck('description')->all(),
        );
    }

    public function test_taking_the_car_off_from_the_phone_takes_another_companys_car_off_and_writes_it_down(): void
    {
        $this->signIn($this->staff());
        $leg = $this->trip();
        $driver = $this->driver();
        $driver->forceFill(['pay_type' => LimoDriver::PAY_TYPE_COMMISSION, 'commission_amount' => 15])->save();
        // In another company's car with THEIR driver: one amount, to the company.
        $leg->forceFill([
            'vehicle' => 'Car, white, 1001', 'outside_company' => 'Company A', 'outside_cost' => 40,
            'outside_cost_answer' => LimoLeg::PAY_AMOUNT, 'their_driver' => true,
            'driver_id' => $driver->id, 'driver' => $driver->name,
            'driver_payment' => 0, 'driver_pay_answer' => LimoLeg::PAY_NOTHING,
            'status' => LimoLeg::STATUS_ACTIVE,
        ])->saveQuietly();

        // What the phone does not send stays: the trip keeps the other company's car.
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['driver_id' => $driver->id])->assertOk();
        $leg->refresh();
        $this->assertSame('Company A', $leg->outside_company);
        $this->assertSame(40.0, $leg->outside_cost);
        $this->assertSame(LimoLeg::PAY_AMOUNT, $leg->outside_cost_answer);
        $this->assertTrue($leg->their_driver);
        $this->assertSame(LimoLeg::PAY_NOTHING, $leg->driver_pay_answer);
        $this->assertSame(0, ActivityLog::query()->where('subject', 'Trip 30777')->count());

        // "Take the car off" takes their car off, and what we pay them with
        // it. The phone cannot ask first, so it is written down.
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['remove_car' => true])->assertOk();
        $leg->refresh();
        $this->assertNull($leg->vehicle);
        $this->assertNull($leg->outside_company);
        $this->assertNull($leg->outside_company_id);
        $this->assertNull($leg->outside_cost);
        $this->assertNull($leg->outside_cost_answer);
        $this->assertNull($leg->their_driver);
        // The driver stays. "Nothing to pay him" was never said of him: it
        // followed from the car being theirs, so it goes with the car.
        $this->assertSame($driver->id, $leg->driver_id);
        $this->assertNull($leg->driver_pay_answer);
        $this->assertNull($leg->driver_payment);
        $this->assertSame(
            ["No longer in another company's car. Cleared with it: Company A, we pay them: 40 BD."],
            ActivityLog::query()->where('subject', 'Trip 30777')->pluck('description')->all(),
        );
    }

    // ── The message, asked for when Copy is tapped ───────────────────

    public function test_the_phone_asks_for_the_message_at_the_tap_and_gets_the_drivers_links(): void
    {
        $this->withDriverLinks();
        $this->signIn($this->staff());
        $leg = $this->trip();

        // Opened before anybody was on it: the full details.
        $opened = $this->getJson('/api/app/trips/' . $leg->id)->assertOk();
        $opened->assertJsonPath('data.copy_kind', 'full')
            ->assertJsonPath('data.copy_text_url', '/api/app/trips/' . $leg->id . '/copy-text');
        $this->assertStringContainsString('Pick up: ' . self::ADDRESS, (string) $opened->json('data.copy_text'));
        $before = $this->getJson('/api/app/trips/' . $leg->id . '/copy-text')->assertOk();
        $before->assertJsonPath('data.kind', 'full');

        // Somebody else names the driver; the phone still holds what it opened.
        $this->assertSame([], app(TripCrew::class)->assign($leg, $this->car()->id, $this->driver()->id)['errors']);

        $now = $this->getJson('/api/app/trips/' . $leg->id . '/copy-text')->assertOk();
        $now->assertJsonPath('data.kind', 'driver');
        $this->assertStringContainsString('🚗 Trip: ', (string) $now->json('data.text'));
        $this->assertStringContainsString('🧾 Bills: ', (string) $now->json('data.text'));
        $this->assertStringNotContainsString(self::ADDRESS, (string) $now->json('data.text'));
        $this->assertNotSame($before->json('data.version'), $now->json('data.version'));
        $this->assertSame(['text', 'kind', 'version'], array_keys($now->json('data')));
    }

    public function test_the_message_is_held_back_and_refused_as_the_trips_are(): void
    {
        $leg = $this->trip();

        // Signed out.
        $this->getJson('/api/app/trips/' . $leg->id . '/copy-text')->assertStatus(401);

        // Sees trips only once crewed: nothing to copy.
        $this->signIn($this->staff(locked: true));
        $this->getJson('/api/app/trips/' . $leg->id . '/copy-text')
            ->assertOk()
            ->assertJsonPath('data.text', '')
            ->assertJsonPath('data.kind', '');

        // A trip that is not there.
        $this->getJson('/api/app/trips/999999/copy-text')->assertNotFound();

        // No access to bookings.
        $this->signIn($this->staff(['is_admin' => false, 'email' => 'cashier@example.com']));
        $this->getJson('/api/app/trips/' . $leg->id . '/copy-text')->assertForbidden();
    }

    public function test_no_answer_about_a_trip_may_be_kept_by_the_phone(): void
    {
        $this->withDriverLinks();
        $this->signIn($this->staff());
        $leg = $this->trip();

        foreach ([
            '/api/app/trips?scope=needs_crew',
            '/api/app/trips/' . $leg->id,
            '/api/app/trips/' . $leg->id . '/copy-text',
            '/api/app/trips/' . $leg->id . '/crew-options',
        ] as $url) {
            $this->assertStringContainsString('no-store', (string) $this->getJson($url)->assertOk()->headers->get('Cache-Control'), $url);
        }

        $assigned = $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $this->car()->id, 'driver_id' => $this->driver()->id])->assertOk();
        $this->assertStringContainsString('no-store', (string) $assigned->headers->get('Cache-Control'));

        // Every trip in a list says which message it would copy, and where to ask.
        $this->getJson('/api/app/trips?scope=today')
            ->assertOk()
            ->assertJsonPath('data.0.copy_kind', 'driver')
            ->assertJsonPath('data.0.copy_text_url', '/api/app/trips/' . $leg->id . '/copy-text');
    }

    public function test_someone_without_limousine_access_is_refused(): void
    {
        $this->signIn($this->staff(['is_admin' => false]));
        $leg = $this->trip();

        $this->getJson('/api/app/trips')->assertStatus(403);
        $this->postJson('/api/app/trips/' . $leg->id . '/assign', ['car_id' => $this->car()->id])->assertStatus(403);
    }

    // ── Phones ──────────────────────────────────────────────────────

    public function test_a_phone_registers_for_notifications_and_signs_off(): void
    {
        $user = $this->staff();
        $this->signIn($user);

        $this->postJson('/api/app/devices', ['token' => 'ExponentPushToken[abc123]', 'platform' => 'ios'])->assertOk();
        $this->assertSame(['ExponentPushToken[abc123]'], AppDevice::tokensFor([$user->id]));

        $this->postJson('/api/app/devices', ['token' => 'not-a-push-token'])->assertStatus(422);

        $this->deleteJson('/api/app/devices', ['token' => 'ExponentPushToken[abc123]'])->assertOk();
        $this->assertSame([], AppDevice::tokensFor([$user->id]));
    }

    // ── The business database ───────────────────────────────────────

    public function test_staff_of_one_business_work_in_its_database(): void
    {
        $owner = $this->staff(['email' => 'owner@erp.test', 'is_super_admin' => true]);
        $manager = app(WorkspaceManager::class);
        $workspace = $manager->provision('Wanaan', $owner, ['limousine']);

        // Locked to that business, with its copy of the account inside.
        $staff = $this->staff(['email' => 'abbas@example.test', 'home_workspace_id' => $workspace->id]);
        $manager->withTenant((string) $workspace->databasePath(), function (): void {
            $this->staff(['email' => 'abbas@example.test']);
            $this->trip();
        });

        $this->signIn($staff);

        $this->getJson('/api/app/me')
            ->assertOk()
            ->assertJsonPath('workspace.id', $workspace->id);

        $this->getJson('/api/app/trips?scope=needs_crew')
            ->assertOk()
            ->assertJsonPath('data.0.reference', '30777');
    }

    // ── Notifications ───────────────────────────────────────────────

    public function test_operations_phones_are_reminded_every_10_minutes_and_the_owner_once(): void
    {
        $operations = $this->staff(reminders: true);
        $owner = $this->staff(['is_super_admin' => true]);
        AppDevice::query()->create(['user_id' => $operations->id, 'token' => 'ExponentPushToken[ops]']);
        AppDevice::query()->create(['user_id' => $owner->id, 'token' => 'ExponentPushToken[owner]']);
        $leg = $this->trip();
        $leg->forceFill(['created_at' => '2026-10-30 10:00:00'])->saveQuietly();

        Bus::fake();
        $reminders = app(AppCrewReminders::class);

        $this->assertSame(['reminders' => 1, 'alerts' => 1], $reminders->run(Carbon::now()));
        Bus::assertDispatched(SendExpoPush::class, fn (SendExpoPush $job): bool => ($job->messages[0]['to'] ?? null) === 'ExponentPushToken[ops]'
            && ($job->messages[0]['data']['trip_id'] ?? null) === $leg->id);
        Bus::assertDispatched(SendExpoPush::class, fn (SendExpoPush $job): bool => ($job->messages[0]['to'] ?? null) === 'ExponentPushToken[owner]');
        // A locked screen shows the text: the trip and its time, never the customer.
        Bus::assertNotDispatched(SendExpoPush::class, fn (SendExpoPush $job): bool => str_contains(json_encode($job->messages) ?: '', 'Ministry'));
        Carbon::setTestNow('2026-11-01 08:05:00');
        $this->assertSame(['reminders' => 0, 'alerts' => 0], $reminders->run(Carbon::now()));

        Carbon::setTestNow('2026-11-01 08:10:00');
        $this->assertSame(['reminders' => 1, 'alerts' => 0], $reminders->run(Carbon::now()));

        // Crewed: quiet.
        $leg->forceFill(['car_id' => $this->car()->id, 'driver_id' => $this->driver()->id])->saveQuietly();
        Carbon::setTestNow('2026-11-01 08:20:00');
        $this->assertSame(['reminders' => 0, 'alerts' => 0], $reminders->run(Carbon::now()));
    }

    public function test_the_owner_is_found_in_a_business_database_by_their_main_email(): void
    {
        // Main's super admin, copied into the business as a plain admin.
        $owner = $this->staff(['email' => 'owner@erp.test', 'is_super_admin' => true]);
        $manager = app(WorkspaceManager::class);
        $workspace = $manager->provision('Wanaan', $owner, ['limousine']);

        $sent = $manager->withTenant((string) $workspace->databasePath(), function (): array {
            $copy = User::query()->where('email', 'owner@erp.test')->sole();
            $this->assertFalse($copy->isSuperAdmin());
            AppDevice::query()->create(['user_id' => $copy->id, 'token' => 'ExponentPushToken[owner]']);
            $this->trip()->forceFill(['created_at' => '2026-10-30 10:00:00'])->saveQuietly();

            Bus::fake();

            return app(AppCrewReminders::class)->run(Carbon::now());
        });

        $this->assertSame(1, $sent['alerts']);
    }

    public function test_the_reviewers_demo_holds_only_made_up_trips_and_resets_itself(): void
    {
        $this->staff(['email' => 'owner@erp.test', 'is_super_admin' => true]);

        $this->artisan('staff-app:review-demo', ['--password' => 'review-pass-123'])->assertSuccessful();
        $demo = Workspace::query()->where('slug', AppReviewDemo::SLUG)->sole();

        $token = $this->postJson('/api/app/login', ['login' => AppReviewDemo::LOGIN, 'password' => 'review-pass-123'])
            ->assertOk()->json('token');
        $this->assertIsString($token);
        $this->withToken($token)->getJson('/api/app/me')->assertOk()
            ->assertJsonPath('workspace.id', $demo->id)
            ->assertJsonPath('user.details_after_crew', true);

        $waiting = $this->withToken($token)->getJson('/api/app/trips?scope=needs_crew')->assertOk()->json('data');
        $this->assertIsArray($waiting);
        $this->assertSame(['DEMO-101', 'DEMO-102', 'DEMO-104'], array_column($waiting, 'reference'));

        // What a reviewer does: put a car and a driver on a waiting trip, and see it open.
        $options = $this->withToken($token)->getJson('/api/app/trips/' . $waiting[1]['id'] . '/crew-options')->assertOk();
        $this->withToken($token)->postJson('/api/app/trips/' . $waiting[1]['id'] . '/assign', [
            'car_id' => $options->json('cars.0.value'),
            'driver_id' => $options->json('drivers.0.value'),
        ])->assertOk()->assertJsonPath('data.details_hidden', false);

        // A reviewer crews a trip; the next refresh puts it back as it was.
        $path = (string) $demo->databasePath();
        $legId = app(WorkspaceManager::class)->withTenant($path, function (): int {
            $leg = LimoLeg::query()->where('reference', 'DEMO-101')->sole();
            $leg->forceFill(['car_id' => Vehicle::query()->value('id'), 'driver_id' => LimoDriver::query()->value('id'), 'status' => LimoLeg::STATUS_ACTIVE])->save();

            return $leg->id;
        });

        Carbon::setTestNow('2026-11-02 08:00:00');
        $this->artisan('staff-app:review-demo', ['--refresh' => true])->assertSuccessful();

        app(WorkspaceManager::class)->withTenant($path, function () use ($legId): void {
            $this->assertSame(5, LimoLeg::query()->count());
            $leg = LimoLeg::query()->findOrFail($legId);
            $this->assertNull($leg->car_id);
            $this->assertSame(LimoLeg::STATUS_CONFIRMED, $leg->status);
            $this->assertSame('2026-11-02 10:00:00', $leg->start_at?->format('Y-m-d H:i:s'));
        });
    }

    public function test_the_reviewers_demo_never_wakes_the_owner(): void
    {
        $owner = $this->staff(['email' => 'owner@erp.test', 'is_super_admin' => true]);
        $this->artisan('staff-app:review-demo', ['--password' => 'review-pass-123'])->assertSuccessful();
        $demo = Workspace::query()->where('slug', AppReviewDemo::SLUG)->sole();

        $sent = app(WorkspaceManager::class)->withTenant((string) $demo->databasePath(), function () use ($owner): array {
            foreach (User::query()->get() as $user) {
                AppDevice::query()->create(['user_id' => $user->id, 'token' => 'ExponentPushToken[' . $user->id . ']']);
            }
            LimoLeg::query()->update(['created_at' => '2026-10-30 10:00:00']);
            $this->assertNotNull(User::query()->where('email', $owner->email)->first());

            Bus::fake();
            $reminders = app(AppCrewReminders::class);
            $first = $reminders->run(Carbon::now());
            Carbon::setTestNow('2026-11-01 08:30:00');
            $later = $reminders->run(Carbon::now());

            return [$first, $later];
        });

        // The reviewer: one reminder per waiting trip inside the 12 hours, once.
        $this->assertSame([['reminders' => 2, 'alerts' => 0], ['reminders' => 0, 'alerts' => 0]], $sent);
    }

    public function test_without_a_phone_nobody_is_notified(): void
    {
        $this->staff(reminders: true);
        $this->trip();
        Bus::fake();

        $this->assertSame(['reminders' => 0, 'alerts' => 0], app(AppCrewReminders::class)->run(Carbon::now()));
        Bus::assertNotDispatched(SendExpoPush::class);
    }

    public function test_a_phone_that_uninstalled_the_app_is_forgotten(): void
    {
        $user = $this->staff();
        AppDevice::query()->create(['user_id' => $user->id, 'token' => 'ExponentPushToken[gone]']);
        AppDevice::query()->create(['user_id' => $user->id, 'token' => 'ExponentPushToken[kept]']);

        Http::fake([SendExpoPush::ENDPOINT => Http::response(['data' => [
            ['status' => 'error', 'message' => 'not registered', 'details' => ['error' => 'DeviceNotRegistered']],
            ['status' => 'ok', 'id' => 'ticket-1'],
        ]])]);

        (new SendExpoPush([
            ['to' => 'ExponentPushToken[gone]', 'title' => 't', 'body' => 'b'],
            ['to' => 'ExponentPushToken[kept]', 'title' => 't', 'body' => 'b'],
        ]))->handle(app(\Illuminate\Http\Client\Factory::class));

        $this->assertSame(['ExponentPushToken[kept]'], AppDevice::tokensFor([$user->id]));
    }
}
