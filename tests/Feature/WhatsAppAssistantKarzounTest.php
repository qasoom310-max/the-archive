<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Modules\WhatsApp\Assistant\Brain\Brain;
use Modules\WhatsApp\Assistant\Brain\BrainReply;
use Modules\WhatsApp\Assistant\WhatsAppMessenger;
use Modules\WhatsApp\Livewire\AssistantSettings;
use Modules\WhatsApp\Models\AssistantConfiguration;
use Modules\WhatsApp\Models\AssistantStaff;
use Modules\WhatsApp\Models\ConversationMessage;
use Tests\TestCase;

/**
 * The staff assistant through Karzoun: messages arrive signed with
 * `X-Karzoun-Signature-256` and replies leave through waba.karzoun.chat with
 * the number's `Karzoun-API-Key`, never through Meta.
 */
final class WhatsAppAssistantKarzounTest extends TestCase
{
    use DatabaseMigrations;

    private const KEY = 'karzoun-key-4165f5';

    private const SECRET = 'karzoun-signing-secret';

    private const STAFF = '97338467744';

    private KarzounScriptedBrain $brain;

    private User $owner;

    private int $ws;

    protected function setUp(): void
    {
        parent::setUp();

        app(ModuleManager::class)->install('limousine');
        app(ModuleManager::class)->install('whatsapp');
        Route::middleware('web')->group(base_path('Modules/WhatsApp/routes/web.php'));
        $provider = new \Modules\WhatsApp\Providers\WhatsAppServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        $this->ws = (int) app(WorkspaceManager::class)->ensureMain()->id;
        $this->owner = User::factory()->create(['name' => 'Qassim', 'is_admin' => true, 'is_super_admin' => true]);

        AssistantConfiguration::query()->create([
            'ai_api_key' => 'sk-test', 'ai_model' => 'claude-opus-5', 'enabled' => true,
            'provider' => 'karzoun', 'karzoun_api_key' => self::KEY, 'karzoun_webhook_secret' => self::SECRET,
        ]);
        AssistantStaff::query()->create(['phone' => self::STAFF, 'user_id' => $this->owner->id, 'active' => true]);

        $this->brain = new KarzounScriptedBrain();
        $this->app->instance(Brain::class, $this->brain);

        Http::fake([
            'waba.karzoun.chat/media' => Http::response(['id' => 'media-k1']),
            'waba.karzoun.chat/messages' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.out']]]),
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.meta']]]),
        ]);

        $this->withoutDefer();
    }

    public function test_a_karzoun_message_is_answered_through_karzoun(): void
    {
        $this->brain->queue(new BrainReply('end_turn', 'Hello from the bot', [], []));

        $this->deliver($this->payload(self::STAFF, 'wamid.k1', 'hello'))->assertOk();

        $this->assertSame(1, $this->brain->calls);
        Http::assertSent(fn (HttpRequest $r): bool => $r->url() === 'https://waba.karzoun.chat/messages'
            && $r->hasHeader('Karzoun-API-Key', self::KEY)
            && ($r->data()['to'] ?? null) === self::STAFF
            && ($r->data()['text']['body'] ?? null) === 'Hello from the bot');
        Http::assertNotSent(fn (HttpRequest $r): bool => str_contains($r->url(), 'graph.facebook.com'));
    }

    public function test_the_signed_test_event_gets_a_2xx_and_runs_nothing(): void
    {
        $body = (string) json_encode(['object' => 'karzoun', 'event' => 'webhook.test', 'channel' => 'whatsapp', 'sent_at' => '2026-12-09T10:00:00.000Z']);

        $this->deliver($body)->assertOk();

        $this->assertSame(0, $this->brain->calls);
        Http::assertNothingSent();
    }

    public function test_a_wrong_signature_or_no_saved_secret_is_refused(): void
    {
        $body = $this->payload(self::STAFF, 'wamid.k2', 'hello');

        $this->deliver($body, 'sha256=nope')->assertForbidden();

        AssistantConfiguration::query()->update(['karzoun_webhook_secret' => null]);
        $this->deliver($body)->assertForbidden();

        $this->assertSame(0, $this->brain->calls);
        $this->assertSame(0, ConversationMessage::query()->count());
    }

    public function test_the_previous_signature_counts_while_a_new_secret_is_entered(): void
    {
        $body = $this->payload(self::STAFF, 'wamid.k3', 'hello');

        $this->call('POST', "/integrations/whatsapp/{$this->ws}/webhook", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_KARZOUN_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'the-new-secret'),
            'HTTP_X_KARZOUN_SIGNATURE_256_PREVIOUS' => 'sha256=' . hash_hmac('sha256', $body, self::SECRET),
        ], $body)->assertOk();

        $this->assertSame(1, $this->brain->calls);
    }

    public function test_a_message_without_a_phone_number_is_ignored(): void
    {
        $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => ['messages' => [
            ['from_user_id' => 'BH.123', 'id' => 'wamid.k4', 'type' => 'text', 'text' => ['body' => 'hello']],
        ]]]]]]]);

        $this->deliver($body)->assertOk();

        $this->assertSame(0, $this->brain->calls);
        Http::assertNothingSent();
    }

    public function test_a_pdf_is_uploaded_to_karzoun_then_sent(): void
    {
        $sent = app(WhatsAppMessenger::class)->sendDocument(self::STAFF, '%PDF-1.4 demo', 'QT-00001.pdf', 'Your quotation');

        $this->assertTrue($sent);
        Http::assertSent(fn (HttpRequest $r): bool => $r->url() === 'https://waba.karzoun.chat/media' && $r->hasHeader('Karzoun-API-Key', self::KEY));
        Http::assertSent(fn (HttpRequest $r): bool => $r->url() === 'https://waba.karzoun.chat/messages'
            && ($r->data()['document']['id'] ?? null) === 'media-k1');
    }

    public function test_settings_choose_karzoun_and_keep_its_secrets_hidden(): void
    {
        AssistantConfiguration::query()->update(['provider' => 'meta', 'karzoun_api_key' => null, 'karzoun_webhook_secret' => null, 'enabled' => false]);
        $this->actingAs($this->owner);

        // Switching on still needs the API key.
        Livewire::test(AssistantSettings::class)
            ->set('provider', 'karzoun')
            ->set('enabled', true)
            ->call('save')
            ->assertHasErrors('enabled');
        $this->assertFalse(AssistantConfiguration::current()->usesKarzoun());

        Livewire::test(AssistantSettings::class)
            ->set('provider', 'karzoun')
            ->set('karzounApiKey', self::KEY)
            ->set('karzounWebhookSecret', self::SECRET)
            ->set('enabled', true)
            ->call('save')
            ->assertHasNoErrors();

        $config = AssistantConfiguration::current();
        $this->assertTrue($config->karzounReady());
        $this->assertTrue((bool) $config->enabled);
        $this->assertNotSame(self::KEY, DB::table('whatsapp_assistant_configuration')->value('karzoun_api_key'));

        $html = Livewire::test(AssistantSettings::class)->assertSet('provider', 'karzoun')->html();
        $this->assertStringNotContainsString(self::KEY, $html);
        $this->assertStringNotContainsString(self::SECRET, $html);
    }

    public function test_an_unknown_provider_is_refused(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(AssistantSettings::class)
            ->set('provider', 'somebody-else')
            ->call('save')
            ->assertHasErrors('provider');
    }

    public function test_before_a_secret_is_saved_only_karzouns_test_event_is_answered(): void
    {
        AssistantConfiguration::query()->update(['karzoun_webhook_secret' => null]);
        $test = $this->testEvent();

        // Karzoun signs with a secret the ERP does not have yet.
        $this->deliver($test, 'sha256=' . hash_hmac('sha256', $test, 'not-known-here'))->assertOk();
        $this->call('POST', "/integrations/whatsapp/{$this->ws}/webhook", [], [], [], ['CONTENT_TYPE' => 'application/json'], $test)->assertOk();

        // A real message is still refused, signed or not.
        $message = $this->payload(self::STAFF, 'wamid.k5', 'hello');
        $this->deliver($message, 'sha256=' . hash_hmac('sha256', $message, 'not-known-here'))->assertForbidden();
        $this->call('POST', "/integrations/whatsapp/{$this->ws}/webhook", [], [], [], ['CONTENT_TYPE' => 'application/json'], $message)->assertForbidden();

        // A test event carrying messages is not a test event.
        $mixed = (string) json_encode(['object' => 'karzoun', 'event' => 'webhook.test'] + json_decode($message, true));
        $this->deliver($mixed)->assertForbidden();

        $this->assertSame(0, $this->brain->calls);
        $this->assertSame(0, ConversationMessage::query()->count());
        Http::assertNothingSent();
    }

    public function test_once_a_secret_is_saved_the_test_event_must_be_signed(): void
    {
        $test = $this->testEvent();

        $this->deliver($test, 'sha256=nope')->assertForbidden();
        $this->deliver($test)->assertOk();
    }

    public function test_the_unchecked_test_event_is_only_for_karzoun(): void
    {
        AssistantConfiguration::query()->update(['provider' => 'meta', 'karzoun_webhook_secret' => null]);

        $this->call('POST', "/integrations/whatsapp/{$this->ws}/webhook", [], [], [], ['CONTENT_TYPE' => 'application/json'], $this->testEvent())
            ->assertForbidden();
    }

    public function test_settings_save_with_the_api_key_and_no_secret_yet(): void
    {
        AssistantConfiguration::query()->update(['provider' => 'meta', 'karzoun_api_key' => null, 'karzoun_webhook_secret' => null, 'enabled' => false]);
        $this->actingAs($this->owner);

        Livewire::test(AssistantSettings::class)
            ->set('provider', 'karzoun')
            ->set('karzounApiKey', self::KEY)
            ->set('karzounWebhookSecret', '')
            ->set('enabled', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Secret missing');

        $config = AssistantConfiguration::current();
        $this->assertTrue($config->usesKarzoun());
        $this->assertTrue((bool) $config->enabled);
        $this->assertSame(self::KEY, $config->karzoun_api_key);
        $this->assertNull($config->karzoun_webhook_secret);
        $this->assertFalse($config->karzounReady());
    }

    private function testEvent(): string
    {
        return (string) json_encode(['object' => 'karzoun', 'event' => 'webhook.test', 'channel' => 'whatsapp', 'sent_at' => '2026-12-09T10:00:00.000Z']);
    }

    private function payload(string $from, string $id, string $text): string
    {
        return (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => ['messages' => [
            ['from' => $from, 'id' => $id, 'type' => 'text', 'text' => ['body' => $text]],
        ]]]]]]]);
    }

    /** @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response> */
    private function deliver(string $body, ?string $signature = null): \Illuminate\Testing\TestResponse
    {
        return $this->call('POST', "/integrations/whatsapp/{$this->ws}/webhook", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_KARZOUN_SIGNATURE_256' => $signature ?? 'sha256=' . hash_hmac('sha256', $body, self::SECRET),
            'HTTP_X_KARZOUN_EVENT_ID' => 'evt-' . uniqid(),
        ], $body);
    }
}

/** A brain that answers from a script. */
final class KarzounScriptedBrain implements Brain
{
    public int $calls = 0;

    /** @var list<BrainReply> */
    private array $script = [];

    public function queue(BrainReply $reply): void
    {
        $this->script[] = $reply;
    }

    public function respond(string $apiKey, string $model, string $system, array $messages, array $tools): BrainReply
    {
        $this->calls++;

        return array_shift($this->script) ?? new BrainReply('end_turn', 'OK', [], []);
    }
}
