<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Settings\MailCheck;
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

    public function test_a_bad_address_is_refused(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_super_admin' => true]));

        Livewire::test(MailCheck::class)->set('to', 'not-an-address')->call('send')->assertHasErrors('to');
    }
}
