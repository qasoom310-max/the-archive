<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Notifications\NotificationCenter;
use App\Erp\Notifications\NotificationItem;
use App\Erp\Push\PushAlerts;
use App\Erp\Push\PushKeys;
use App\Erp\Push\PushSender;
use App\Erp\Settings\Setting;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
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
            ->assertSee('data-install-app', false);
    }

    public function test_the_key_is_made_once_and_kept_encrypted(): void
    {
        $this->actingAs(User::factory()->create());

        $first = $this->getJson(route('push.key'))->assertOk()->json('key');
        $second = $this->getJson(route('push.key'))->json('key');

        $this->assertIsString($first);
        $this->assertSame($first, $second);
        $stored = Setting::get(PushKeys::PRIVATE);
        $this->assertIsString($stored);
        $this->assertNotSame(app(PushKeys::class)->get()['private'], $stored);
    }

    public function test_a_computer_can_turn_pop_ups_on_and_off(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->postJson(route('push.subscribe'), $this->subscription('https://push.example.com/a'))->assertOk();
        $this->postJson(route('push.subscribe'), $this->subscription('https://push.example.com/a'))->assertOk();
        $this->assertSame(1, PushSubscription::query()->where('user_id', $user->id)->count());

        $this->postJson(route('push.subscribe'), $this->subscription('http://insecure.example.com/a'))->assertUnprocessable();

        // Someone else cannot remove it.
        $this->actingAs(User::factory()->create());
        $this->postJson(route('push.unsubscribe'), ['endpoint' => 'https://push.example.com/a'])->assertOk();
        $this->assertSame(1, PushSubscription::query()->count());

        $this->actingAs($user);
        $this->postJson(route('push.unsubscribe'), ['endpoint' => 'https://push.example.com/a'])->assertOk();
        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_only_new_alerts_pop_up_and_each_only_once(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->postJson(route('push.subscribe'), $this->subscription('https://push.example.com/a'))->assertOk();

        $this->alerts = [new NotificationItem('Old alert', '', '/app/rental')];
        $alerts = app(PushAlerts::class);

        // What was already there when pop-ups were turned on is not sent.
        $this->assertSame(0, $alerts->run());

        $this->alerts[] = new NotificationItem('Abdullah has a booking', 'BK/00001', 'https://elsewhere.example/app/limousine/booking?tab=queue');
        $this->assertSame(1, $alerts->run());
        $payload = $this->sender->sent[0]['payload'];
        $this->assertSame('Abdullah has a booking', $payload['title']);
        $this->assertSame('/app/limousine/booking?tab=queue', $payload['url']); // never another site
        $this->assertSame(2, $payload['count']);

        // Same alerts next minute: nothing new.
        $this->assertSame(0, $alerts->run());
    }

    public function test_many_new_alerts_become_one_summary(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->postJson(route('push.subscribe'), $this->subscription('https://push.example.com/a'))->assertOk();
        $alerts = app(PushAlerts::class);
        $alerts->run();

        foreach (range(1, 5) as $n) {
            $this->alerts[] = new NotificationItem('Alert ' . $n);
        }

        $this->assertSame(1, $alerts->run());
        $this->assertSame('erp-summary', $this->sender->sent[0]['payload']['tag']);
    }

    public function test_a_computer_the_browser_says_is_gone_is_removed(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->postJson(route('push.subscribe'), $this->subscription('https://push.example.com/gone'))->assertOk();
        $alerts = app(PushAlerts::class);
        $alerts->run();

        $this->sender->gone = [PushSubscription::hashOf('https://push.example.com/gone')];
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
