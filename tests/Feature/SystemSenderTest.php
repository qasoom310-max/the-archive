<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Mail\SystemSender;
use App\Livewire\Auth\ForgotPassword;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

final class SystemSenderTest extends TestCase
{
    use DatabaseMigrations;

    public function test_a_sender_that_was_never_set_becomes_the_mailbox_the_server_signs_in_to(): void
    {
        config([
            'mail.mailers.smtp.username' => 'erp@demo-company.test',
            'mail.from.address' => 'hello@example.com',
            'mail.from.name' => 'Example',
            'app.name' => 'Demo ERP',
        ]);

        SystemSender::align();

        $this->assertSame('erp@demo-company.test', config('mail.from.address'));
        $this->assertSame('Demo ERP', config('mail.from.name'));
    }

    public function test_a_sender_on_another_domain_becomes_the_mailbox(): void
    {
        config([
            'mail.mailers.smtp.username' => 'erp@demo-company.test',
            'mail.from.address' => 'noreply@erp.demo-company.test',
        ]);

        SystemSender::align();

        $this->assertSame('erp@demo-company.test', config('mail.from.address'));
    }

    public function test_a_chosen_address_on_the_mailbox_domain_is_kept(): void
    {
        config([
            'mail.mailers.smtp.username' => 'erp@demo-company.test',
            'mail.from.address' => 'Accounts@Demo-Company.test',
            'mail.from.name' => 'Demo Accounts',
        ]);

        SystemSender::align();

        $this->assertSame('Accounts@Demo-Company.test', config('mail.from.address'));
        $this->assertSame('Demo Accounts', config('mail.from.name'));
    }

    public function test_a_sign_in_name_that_is_not_an_address_changes_nothing(): void
    {
        config([
            'mail.mailers.smtp.username' => 'apikey',
            'mail.from.address' => 'hello@example.com',
        ]);

        SystemSender::align();

        $this->assertSame('hello@example.com', config('mail.from.address'));
    }

    public function test_a_live_server_that_sends_nothing_says_so_instead_of_check_your_email(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'someone@demo-company.test']);

        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['mail.default' => 'log']);

        Livewire::test(ForgotPassword::class)
            ->set('email', 'someone@demo-company.test')
            ->call('send')
            ->assertHasErrors('email')
            ->assertSet('sent', false);

        $this->app->detectEnvironment(static fn (): string => 'testing');

        Notification::assertNothingSent();
    }

    public function test_a_live_server_that_sends_still_sends_the_link(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'someone@demo-company.test']);

        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['mail.default' => 'smtp']);

        Livewire::test(ForgotPassword::class)
            ->set('email', 'someone@demo-company.test')
            ->call('send')
            ->assertHasNoErrors()
            ->assertSet('sent', true);

        $this->app->detectEnvironment(static fn (): string => 'testing');

        Notification::assertSentTo($user, \App\Notifications\ResetPasswordLink::class);
    }
}
