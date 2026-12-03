<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Notifications\NotificationCenter;
use App\Erp\Notifications\NotificationItem;
use App\Erp\Push\PushAlerts;
use App\Erp\Push\PushKeys;
use App\Erp\Push\PushSender;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The ERP as an installed app: the app file and icons, the counter on the icon,
 * and pop-up notifications that send each NEW bell alert once.
 */
final class AppInstallTest extends TestCase
{
    use DatabaseMigrations;

    /** @var list<NotificationItem> */
    private array $alerts = [];

    private FakePushSender $sender;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->sender = new FakePushSender();
        $this->app->instance(PushSender::class, $this->sender);
        app(NotificationCenter::class)->register(fn (Authenticatable $u): array => $this->alerts);
    }

    public function test_the_app_file_names_the_app_and_its_icons_exist(): void
    {
        $manifest = json_decode((string) file_get_contents(public_path('manifest.webmanifest')), true);

        $this->assertIsArray($manifest);
        $this->assertSame('Wanaan ERP', $manifest['name']);
        $this->assertSame('standalone', $manifest['display']);
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path(ltrim($icon['src'], '/')));
        }
    }

    public function test_the_background_helper_never_intercepts_page_loads(): void
    {
        $sw = (string) file_get_contents(public_path('sw.js'));

        $this->assertStringContainsString("addEventListener('push'", $sw);
        $this->assertStringNotContainsString("addEventListener('fetch'", $sw);
    }

    public function test_pages_link_the_app_file_and_the_bell_carries_its_count(): void
    {
        $this->actingAs(User::factory()->create());
        $this->alerts = [new NotificationItem('Car papers expiring')];

        $this->get('/')->assertOk()
            ->assertSee('rel="manifest"', false)
            ->assertSee('data-unread-count="1"', false)
            ->assertDontSee('data-install-app', false);

        // Installing lives on the Profile page only.
        $this->get(route('profile'))->assertOk()->assertSee('data-install-app', false);
    }

    public function test_one_key_for_the_whole_site_made_once_and_kept_encrypted(): void
    {
        $this->actingAs(User::factory()->create());

        $first = $this->getJson(route('push.key'))->assertOk()->json('key');
        $second = (new PushKeys())->publicKey(); // a fresh instance reads the same file

        $this->assertIsString($first);
        $this->assertSame($first, $second);
        $file = json_decode((string) Storage::disk('local')->get(PushKeys::FILE), true);
        $this->assertIsArray($file);
        $this->assertNotSame((new PushKeys())->get()['private'], $file['private']); // stored encrypted
    }

    public function test_only_real_browser_push_services_are_accepted(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson(route('push.subscribe'), $this->subscription('https://169.254.169.254/latest'))->assertUnprocessable();
        $this->postJson(route('push.subscribe'), $this->subscription('https://evil.example.com/a'))->assertUnprocessable();
        $this->postJson(route('push.subscribe'), $this->subscription('https://wns2-par02p.notify.windows.com/w/?token=x'))->assertOk();
    }

    public function test_status_is_per_person_and_drops_a_previous_persons_registration(): void
    {
        $a = User::factory()->create();
        $this->actingAs($a);
        $this->postJson(route('push.subscribe'), $this->subscription('https://fcm.googleapis.com/fcm/send/shared'))->assertOk();
        $status = $this->postJson(route('push.status'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/shared'])->assertJson(['registered' => true]);
        $this->assertSame((new PushKeys())->publicKey(), $status->json('key')); // lets the browser spot an old-key address

        // A signed out (or was signed out for being idle); B signs in on the same computer.
        $this->actingAs(User::factory()->create());
        $this->postJson(route('push.status'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/shared'])->assertJson(['registered' => false]);
        $this->assertSame(0, PushSubscription::query()->count()); // A's alerts no longer go to this computer
    }

    public function test_a_pop_up_click_enters_the_database_it_came_from(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('push.open', ['workspace' => 7, 'to' => '/app/rental/maintenance/12']))
            ->assertRedirect(route('workspaces.enter', ['workspace' => 7]));
        $this->assertSame(url('/app/rental/maintenance/12'), session('url.intended'));

        // Never another site.
        foreach (['//evil.example.com/x', 'https://evil.example.com/x', '/\\evil.example.com', 'javascript:alert(1)'] as $bad) {
            $this->get(route('push.open', ['workspace' => 7, 'to' => $bad]));
            $this->assertSame(url('/'), session('url.intended'), $bad);
        }
    }

    public function test_a_computer_can_turn_pop_ups_on_and_off(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->postJson(route('push.subscribe'), $this->subscription('https://fcm.googleapis.com/fcm/send/a'))->assertOk();
        $this->postJson(route('push.subscribe'), $this->subscription('https://fcm.googleapis.com/fcm/send/a'))->assertOk();
        $this->assertSame(1, PushSubscription::query()->where('user_id', $user->id)->count());

        $this->postJson(route('push.subscribe'), $this->subscription('http://insecure.example.com/a'))->assertUnprocessable();

        // Someone else cannot remove it.
        $this->actingAs(User::factory()->create());
        $this->postJson(route('push.unsubscribe'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/a'])->assertOk();
        $this->assertSame(1, PushSubscription::query()->count());

        $this->actingAs($user);
        $this->postJson(route('push.unsubscribe'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/a'])->assertOk();
        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_only_new_alerts_pop_up_and_each_only_once(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->postJson(route('push.subscribe'), $this->subscription('https://fcm.googleapis.com/fcm/send/a'))->assertOk();

        $this->alerts = [new NotificationItem('Old alert', '', '/app/rental')];
        $alerts = app(PushAlerts::class);

        // What was already there when pop-ups were turned on is not sent.
        $this->assertSame(0, $alerts->run());

        $this->alerts[] = new NotificationItem('Abdullah has a booking', 'BK/00001', 'https://elsewhere.example/app/limousine/booking?tab=queue');
        $this->assertSame(1, $alerts->run());
        $payload = $this->sender->sent[0]['payload'];
        $this->assertSame('Abdullah has a booking', $payload['title']);
        // Opens the database it came from, then the page — never another site.
        $this->assertStringEndsWith('?to=' . rawurlencode('/app/limousine/booking?tab=queue'), $payload['url']);
        $this->assertStringStartsWith('/push/open/', $payload['url']);
        $this->assertSame(2, $payload['count']);

        // Same alerts next minute: nothing new.
        $this->assertSame(0, $alerts->run());
    }

    public function test_a_number_going_down_is_not_news_but_going_up_is(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->postJson(route('push.subscribe'), $this->subscription('https://fcm.googleapis.com/fcm/send/a'))->assertOk();
        $alerts = app(PushAlerts::class);

        $this->alerts = [new NotificationItem('Work orders', '3 awaiting your approval', '/app/rental/maintenance')];
        $alerts->run(); // first look

        $this->alerts = [new NotificationItem('Work orders', '2 awaiting your approval', '/app/rental/maintenance')];
        $this->assertSame(0, $alerts->run(), 'approving one of three must not pop up');

        $this->alerts = [new NotificationItem('Work orders', '4 awaiting your approval', '/app/rental/maintenance')];
        $this->assertSame(1, $alerts->run(), 'a new one arriving does');
        $this->assertSame('4 awaiting your approval', $this->sender->sent[0]['payload']['body']);

        $this->assertSame(0, $alerts->run());
    }

    public function test_a_pop_up_is_written_in_the_persons_language(): void
    {
        $user = User::factory()->create(['language' => 'ar']);
        $this->actingAs($user);
        $this->postJson(route('push.subscribe'), $this->subscription('https://fcm.googleapis.com/fcm/send/a'))->assertOk();
        $show = false;
        app(NotificationCenter::class)->register(function (Authenticatable $u) use (&$show): array {
            return $show ? [new NotificationItem(app()->getLocale() === 'ar' ? 'بالعربي' : 'English')] : [];
        });
        $alerts = app(PushAlerts::class);
        app()->setLocale('en');
        $alerts->run(); // first look, nothing there yet

        $show = true; // a new alert appears
        $alerts->run();

        $titles = array_map(static fn (array $m): string => (string) $m['payload']['title'], $this->sender->sent);
        $this->assertContains('بالعربي', $titles);
        $this->assertNotContains('English', $titles);
        $this->assertSame('en', app()->getLocale()); // the run puts the language back
    }

    public function test_older_saved_state_counts_as_a_first_look_not_a_burst(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->postJson(route('push.subscribe'), $this->subscription('https://fcm.googleapis.com/fcm/send/a'))->assertOk();
        \Illuminate\Support\Facades\DB::table('push_alert_states')->insert(['user_id' => $user->id, 'fingerprints' => json_encode(['oldhash1', 'oldhash2']), 'created_at' => now(), 'updated_at' => now()]);
        $this->alerts = [new NotificationItem('A'), new NotificationItem('B')];

        $this->assertSame(0, app(PushAlerts::class)->run());
    }

    public function test_many_new_alerts_become_one_summary(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->postJson(route('push.subscribe'), $this->subscription('https://fcm.googleapis.com/fcm/send/a'))->assertOk();
        $alerts = app(PushAlerts::class);
        $alerts->run();

        foreach (range(1, 5) as $n) {
            $this->alerts[] = new NotificationItem('Alert ' . $n);
        }

        $this->assertSame(1, $alerts->run());
        $this->assertStringStartsWith('erp-summary', $this->sender->sent[0]['payload']['tag']);
    }

    public function test_a_computer_the_browser_says_is_gone_is_removed(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->postJson(route('push.subscribe'), $this->subscription('https://fcm.googleapis.com/fcm/send/gone'))->assertOk();
        $alerts = app(PushAlerts::class);
        $alerts->run();

        $this->sender->gone = [PushSubscription::hashOf('https://fcm.googleapis.com/fcm/send/gone')];
        $this->alerts[] = new NotificationItem('New one');
        $alerts->run();

        $this->assertSame(0, PushSubscription::query()->count());
    }

    /** @return array<string, mixed> */
    private function subscription(string $endpoint): array
    {
        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'BPublicKeyForTests', 'auth' => 'authForTests']];
    }
}

final class FakePushSender implements PushSender
{
    /** @var list<array{subscription: PushSubscription, payload: array<string, mixed>}> */
    public array $sent = [];

    /** @var list<string> */
    public array $gone = [];

    public function send(array $messages): array
    {
        $this->sent = array_merge($this->sent, $messages);

        return $this->gone;
    }
}
