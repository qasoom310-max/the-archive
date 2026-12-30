<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Mail\SystemSender;
use App\Livewire\Settings\MailCheck;
use App\Models\MailServerConfiguration;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

final class MicrosoftMailTest extends TestCase
{
    use DatabaseMigrations;

    private const TENANT = '11111111-2222-3333-4444-555555555555';

    private const CLIENT = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

    private function owner(): User
    {
        $user = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($user);

        return $user;
    }

    private function switchOn(): void
    {
        MailServerConfiguration::query()->create([
            'provider' => MailServerConfiguration::MICROSOFT,
            'ms_tenant_id' => self::TENANT,
            'ms_client_id' => self::CLIENT,
            'ms_client_secret' => 'demo-app-secret',
            'username' => 'erp@demo-company.test',
            'enabled' => true,
        ]);
        config(['mail.default' => 'log', 'mail.from.address' => 'hello@example.com']);
        SystemSender::align();
        Mail::purge('microsoft');
    }

    /** @param array<string, mixed> $sendBody */
    private function fakeMicrosoft(int $sendStatus = 202, array $sendBody = []): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'demo-token', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => Http::response($sendBody, $sendStatus),
        ]);
    }

    public function test_the_owner_saves_the_app_and_the_secret_is_kept_out_of_sight(): void
    {
        $this->owner();

        Livewire::test(MailCheck::class)
            ->set('provider', 'microsoft')
            ->assertSeeHtml('data-microsoft-fields')
            ->set('tenantId', self::TENANT)
            ->set('clientId', strtoupper(self::CLIENT))
            ->set('clientSecret', 'demo-app-secret')
            ->set('secretExpiresOn', now()->addYears(2)->toDateString())
            ->set('username', 'erp@demo-company.test')
            ->set('enabled', true)
            ->call('saveMailbox')
            ->assertHasNoErrors()
            ->assertSet('clientSecret', '')
            ->assertDontSee('demo-app-secret');

        $row = DB::table('mail_server_configuration')->first();
        $this->assertNotNull($row);
        $this->assertSame('microsoft', $row->provider);
        $this->assertSame(self::CLIENT, $row->ms_client_id);
        $this->assertNotSame('demo-app-secret', $row->ms_client_secret, 'The secret is stored encrypted.');

        config(['mail.default' => 'log', 'mail.from.address' => 'hello@example.com']);
        SystemSender::align();

        $this->assertSame('microsoft', config('mail.default'));
        $this->assertSame('erp@demo-company.test', config('mail.mailers.microsoft.mailbox'));
        $this->assertSame('erp@demo-company.test', config('mail.from.address'));
    }

    public function test_it_cannot_be_switched_on_without_the_secret_or_with_a_bad_app_id(): void
    {
        $this->owner();

        Livewire::test(MailCheck::class)
            ->set('provider', 'microsoft')
            ->set('tenantId', self::TENANT)
            ->set('clientId', 'not-a-guid')
            ->set('username', 'erp@demo-company.test')
            ->set('enabled', true)
            ->call('saveMailbox')
            ->assertHasErrors('clientId')
            ->set('clientId', self::CLIENT)
            ->call('saveMailbox')
            ->assertHasErrors('clientSecret');

        $this->assertSame(0, MailServerConfiguration::query()->count());
    }

    public function test_an_email_goes_out_through_microsoft_with_its_hidden_copies(): void
    {
        $this->switchOn();
        $this->fakeMicrosoft();

        Mail::raw('Hello there', static function (Message $message): void {
            $message->to('customer@demo-company.test')->bcc('office@demo-company.test')->subject('Your invoice');
        });

        Http::assertSent(static fn (Request $r): bool => str_contains($r->url(), 'login.microsoftonline.com/' . self::TENANT)
            && $r['grant_type'] === 'client_credentials'
            && $r['client_id'] === self::CLIENT);

        Http::assertSent(static function (Request $r): bool {
            if (! str_contains($r->url(), 'graph.microsoft.com/v1.0/users/erp%40demo-company.test/sendMail')) {
                return false;
            }
            $mime = base64_decode($r->body(), true);

            return $r->hasHeader('Authorization', 'Bearer demo-token')
                && is_string($mime)
                && str_contains($mime, 'Subject: Your invoice')
                && str_contains($mime, 'customer@demo-company.test')
                && str_contains($mime, 'Bcc: office@demo-company.test');
        });
    }

    public function test_microsofts_refusal_is_shown_word_for_word_without_the_secret(): void
    {
        $this->owner();
        $this->switchOn();
        $this->fakeMicrosoft(403, ['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied. Check credentials and try again.']]);

        Livewire::test(MailCheck::class)
            ->set('to', 'someone@demo-company.test')
            ->call('send')
            ->assertSet('result.ok', false)
            ->assertSee('ErrorAccessDenied')
            ->assertDontSee('demo-app-secret');
    }

    public function test_a_wrong_secret_says_the_app_sign_in_was_refused(): void
    {
        $this->owner();
        $this->switchOn();
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['error' => 'invalid_client', 'error_description' => "AADSTS7000215: Invalid client secret provided.\r\nTrace ID: x"], 401),
        ]);

        Livewire::test(MailCheck::class)
            ->set('to', 'someone@demo-company.test')
            ->call('send')
            ->assertSet('result.ok', false)
            ->assertSee('AADSTS7000215')
            ->assertDontSee('Trace ID');

        Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), 'graph.microsoft.com'));
    }

    public function test_the_owner_is_warned_before_the_secret_runs_out(): void
    {
        $this->owner();
        MailServerConfiguration::query()->create([
            'provider' => 'microsoft', 'ms_tenant_id' => self::TENANT, 'ms_client_id' => self::CLIENT,
            'ms_client_secret' => 'demo-app-secret', 'username' => 'erp@demo-company.test', 'enabled' => true,
            'ms_secret_expires_on' => now()->addDays(10)->toDateString(),
        ]);

        Livewire::test(MailCheck::class)->assertSeeHtml('data-secret-expiry')->assertSee('10');
    }
}
