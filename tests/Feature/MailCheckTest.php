<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Mail\SystemSender;
use App\Livewire\Settings\MailCheck;
use App\Models\MailServerConfiguration;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

final class MailCheckTest extends TestCase
{
    use DatabaseMigrations;

    public function test_only_the_owner_can_open_it(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(MailCheck::class)->assertForbidden();
    }

    public function test_the_owner_sees_how_the_server_sends_and_never_the_password(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.demo-company.test',
            'mail.mailers.smtp.username' => 'erp@demo-company.test',
            'mail.mailers.smtp.password' => 'the-secret-password',
            'mail.from.address' => 'erp@demo-company.test',
        ]);

        Livewire::test(MailCheck::class)
            ->assertSee('smtp.demo-company.test')
            ->assertSee('erp@demo-company.test')
            ->assertDontSee('the-secret-password');
    }

    public function test_a_server_that_sends_nothing_says_so_and_sends_nothing(): void
    {
        Mail::fake();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        config(['mail.default' => 'log']);

        Livewire::test(MailCheck::class)
            ->assertSeeHtml('data-mail-check-off')
            ->set('to', 'someone@demo-company.test')
            ->call('send')
            ->assertSet('result.ok', false);
    }

    public function test_a_test_email_goes_to_the_address_typed(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        config(['mail.default' => 'array']);
        // The in-memory mailer stands in for a real one here.
        config(['mail.mailers.memory' => ['transport' => 'array'], 'mail.default' => 'memory']);

        Livewire::test(MailCheck::class)
            ->set('to', 'someone@demo-company.test')
            ->call('send')
            ->assertHasNoErrors()
            ->assertSet('result.ok', true);

        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertSame('someone@demo-company.test', $sent[0]->getEnvelope()->getRecipients()[0]->getAddress());
    }

    public function test_only_the_servers_side_of_the_conversation_is_kept(): void
    {
        $debug = "> EHLO erp\n< 250 OK\n> AUTH LOGIN\n< 334 VXNlcm5hbWU6\n> c2VjcmV0\n< 235 Authentication succeeded\n< 250 2.0.0 Ok: queued as ABC123\n";

        $lines = MailCheck::serverAnswers($debug);

        $this->assertContains('250 2.0.0 Ok: queued as ABC123', $lines);
        $this->assertNotContains('c2VjcmV0', $lines);
        $this->assertStringNotContainsString('c2VjcmV0', implode("\n", $lines));
    }

    public function test_the_owner_sets_the_mailbox_and_the_system_sends_through_it(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        config(['mail.default' => 'log', 'mail.from.address' => 'hello@example.com']);

        Livewire::test(MailCheck::class)
            ->set('host', 'SMTP.Demo-Provider.test')
            ->set('port', '587')
            ->set('username', 'erp@demo-company.test')
            ->set('password', 'demo-mailbox-password')
            ->set('enabled', true)
            ->call('saveMailbox')
            ->assertHasNoErrors()
            ->assertSet('password', '')
            ->assertDontSee('demo-mailbox-password');

        $row = \Illuminate\Support\Facades\DB::table('mail_server_configuration')->first();
        $this->assertNotNull($row);
        $this->assertSame('smtp.demo-provider.test', $row->host);
        $this->assertNotSame('demo-mailbox-password', $row->password, 'The password is stored encrypted.');

        // What every later request does when it starts.
        config(['mail.default' => 'log', 'mail.mailers.smtp.host' => 'old.server.test', 'mail.from.address' => 'hello@example.com']);
        SystemSender::align();

        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp.demo-provider.test', config('mail.mailers.smtp.host'));
        $this->assertSame('erp@demo-company.test', config('mail.mailers.smtp.username'));
        $this->assertSame('demo-mailbox-password', config('mail.mailers.smtp.password'));
        $this->assertSame('erp@demo-company.test', config('mail.from.address'));
    }

    public function test_a_saved_password_is_kept_when_the_box_is_left_empty(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        MailServerConfiguration::query()->create([
            'host' => 'smtp.demo-provider.test', 'port' => 587, 'username' => 'erp@demo-company.test',
            'password' => 'kept-password', 'enabled' => true,
        ]);

        Livewire::test(MailCheck::class)
            ->assertSet('password', '')
            ->assertDontSee('kept-password')
            ->set('port', '465')
            ->call('saveMailbox')
            ->assertHasNoErrors();

        $mailbox = MailServerConfiguration::current();
        $this->assertSame(465, $mailbox->port);
        $this->assertSame('kept-password', $mailbox->password);
    }

    public function test_it_cannot_be_switched_on_without_a_password(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));

        Livewire::test(MailCheck::class)
            ->set('host', 'smtp.demo-provider.test')
            ->set('username', 'erp@demo-company.test')
            ->set('enabled', true)
            ->call('saveMailbox')
            ->assertHasErrors('password');

        $this->assertSame(0, MailServerConfiguration::query()->count());
    }

    public function test_a_mailbox_switched_off_leaves_the_server_settings_alone(): void
    {
        MailServerConfiguration::query()->create([
            'host' => 'smtp.demo-provider.test', 'port' => 587, 'username' => 'erp@demo-company.test',
            'password' => 'kept-password', 'enabled' => false,
        ]);
        config(['mail.default' => 'log', 'mail.mailers.smtp.host' => 'old.server.test']);

        SystemSender::align();

        $this->assertSame('log', config('mail.default'));
        $this->assertSame('old.server.test', config('mail.mailers.smtp.host'));
    }

    public function test_another_admin_cannot_set_the_mailbox(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        $page = Livewire::test(MailCheck::class);

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $page->set('host', 'smtp.demo-provider.test')->call('saveMailbox')->assertForbidden();
    }

    public function test_it_sits_on_the_sending_tab_of_customer_emails_for_the_owner_only(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));
        Livewire::test(\App\Livewire\Settings\CustomerEmailSettings::class)
            ->assertDontSeeHtml('data-mail-check')
            ->set('tab', 'delivery')
            ->assertSeeHtml('data-mail-check');

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Livewire::test(\App\Livewire\Settings\CustomerEmailSettings::class)
            ->set('tab', 'delivery')
            ->assertDontSeeHtml('data-mail-check');
    }

    public function test_a_bad_address_is_refused(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));

        Livewire::test(MailCheck::class)->set('to', 'not-an-address')->call('send')->assertHasErrors('to');
    }
}
