<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Rules\CompanyRules;
use App\Livewire\Pages\CompanyRulesPage;
use App\Models\RuleAcceptance;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Tests\TestCase;

final class CompanyRulesTest extends TestCase
{
    use DatabaseMigrations;

    public function test_every_signed_in_user_can_read_the_rules(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/rules')
            ->assertOk()
            ->assertSee('Wanaan rules')
            ->assertSee('Your duties on the ERP')
            ->assertSee('Article 107')
            ->assertSee('Smoking in the car')
            ->assertSee('Luxury car')
            ->assertSee('I have read and agree');
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/rules')->assertRedirect();
    }

    public function test_agreeing_needs_the_box_ticked_and_records_the_version_once(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(CompanyRulesPage::class)
            ->call('accept')
            ->assertHasErrors('confirmRead');
        $this->assertSame(0, RuleAcceptance::query()->count());

        Livewire::actingAs($user)->test(CompanyRulesPage::class)
            ->set('confirmRead', true)->call('accept')
            ->assertHasNoErrors()
            ->set('confirmRead', true)->call('accept');

        $rows = RuleAcceptance::query()->get();
        $this->assertCount(1, $rows);
        $this->assertSame($user->id, $rows[0]->user_id);
        $this->assertSame(CompanyRules::VERSION, $rows[0]->version);
        $this->assertTrue(RuleAcceptance::hasAcceptedCurrent($user));
    }

    public function test_the_reminder_shows_until_the_current_version_is_agreed(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/my-tasks')->assertSee('data-rules-banner', false);
        // Not on the rules page itself.
        $this->actingAs($user)->get('/rules')->assertDontSee('data-rules-banner', false);

        // Agreeing to an OLD version does not count.
        RuleAcceptance::query()->create(['user_id' => $user->id, 'version' => '2000-01-01', 'accepted_at' => now()]);
        $this->actingAs($user)->get('/my-tasks')->assertSee('data-rules-banner', false);

        RuleAcceptance::query()->create(['user_id' => $user->id, 'version' => CompanyRules::VERSION, 'accepted_at' => now()]);
        $this->actingAs($user)->get('/my-tasks')->assertDontSee('data-rules-banner', false);
    }

    public function test_the_modern_look_has_the_reminder_the_menu_link_and_a_back_button(): void
    {
        $user = User::factory()->create(['ui_theme' => 'modern']);

        $this->actingAs($user)->get('/my-tasks')
            ->assertSee('data-rules-banner', false)
            ->assertSee('data-rules-link', false)
            ->assertSee('data-back-button', false);

        // No back button on the dashboard: nowhere to go back to.
        $this->actingAs($user)->get('/')->assertDontSee('data-back-button', false);

        RuleAcceptance::query()->create(['user_id' => $user->id, 'version' => CompanyRules::VERSION, 'accepted_at' => now()]);
        $this->actingAs($user)->get('/my-tasks')->assertDontSee('data-rules-banner', false);
    }

    public function test_only_the_owner_sees_who_has_agreed(): void
    {
        $owner = User::factory()->create(['name' => 'Owner', 'is_admin' => true, 'is_super_admin' => true]);
        $admin = User::factory()->create(['name' => 'Office Admin', 'is_admin' => true]);
        $driver = User::factory()->create(['name' => 'Late Driver']);
        RuleAcceptance::query()->create(['user_id' => $admin->id, 'version' => CompanyRules::VERSION, 'accepted_at' => now()]);

        $this->actingAs($owner)->get('/rules')
            ->assertSee('data-rules-roster', false)
            ->assertSee('Late Driver')
            ->assertSee('Not yet');

        $this->actingAs($admin)->get('/rules')->assertDontSee('data-rules-roster', false);
        $this->actingAs($driver)->get('/rules')->assertDontSee('data-rules-roster', false);
    }

    public function test_every_rule_has_its_arabic(): void
    {
        $ar = json_decode((string) file_get_contents(lang_path('ar.json')), true);
        $missing = array_values(array_filter(
            CompanyRules::strings(),
            static fn (string $s): bool => ! isset($ar[$s]),
        ));

        $this->assertSame([], $missing, 'Add the Arabic for these rules to lang/ar.json.');
    }

    public function test_the_text_people_agree_to_cannot_change_without_a_new_version(): void
    {
        $this->assertSame(
            CompanyRules::TEXT_HASH,
            CompanyRules::textHash(),
            'The rules text (English or Arabic) or an amount changed. Bump CompanyRules::VERSION '
            . 'so everyone agrees again, then set TEXT_HASH to ' . CompanyRules::textHash() . '.',
        );
    }

    public function test_agreeing_stores_where_it_was_done_from(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CompanyRulesPage::class)
            ->set('confirmRead', true)->call('accept');

        $row = RuleAcceptance::query()->sole();
        $this->assertNotNull($row->ip_address);
        $this->assertNotSame('', (string) $row->user_agent);
    }

    public function test_a_database_without_the_table_never_breaks_pages(): void
    {
        $user = User::factory()->create();
        \Illuminate\Support\Facades\Schema::drop('rule_acceptances');

        $this->assertTrue(RuleAcceptance::hasAcceptedCurrent($user));
        $this->actingAs($user)->get('/my-tasks')->assertOk()->assertDontSee('data-rules-banner', false);
    }

    public function test_the_classic_look_has_the_back_button_going_to_the_parent_page(): void
    {
        $user = User::factory()->create(['ui_theme' => 'classic']);

        $this->actingAs($user)->get('/updates/2026-12-05-wanaan-rules')
            ->assertSee('data-rules-link', false)
            ->assertSee('canGoBack', false)
            ->assertSee(json_encode(url('/updates'), JSON_UNESCAPED_SLASHES), false);

        // /app/<module> goes up to the dashboard: "/app" alone is not a page.
        $this->actingAs($user)->get('/app/settings')
            ->assertSee(json_encode(url('/'), JSON_UNESCAPED_SLASHES), false);
    }

    public function test_the_rules_page_reads_in_arabic(): void
    {
        $user = User::factory()->create();
        app()->setLocale('ar');

        $html = Livewire::actingAs($user)->test(CompanyRulesPage::class)->html();

        $this->assertStringContainsString('قوانين وانان', $html);
        $this->assertStringContainsString('المادة 107', $html);
        $this->assertStringContainsString('بطانة السقف', $html);
    }
}
