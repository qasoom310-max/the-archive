<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Branding\GlassUi;
use App\Livewire\Pages\GlassStyleGuide;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Three looks — Modern (the default), Glass and Classic — each person's own
 * choice, and anyone can go back to Classic any time. (phpunit.xml pins the
 * default to Classic for the rest of the suite; these tests set it themselves.)
 */
final class GlassUiTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        config(['erp.ui_default' => 'modern']);
    }

    public function test_someone_who_never_chose_gets_modern(): void
    {
        $this->actingAs(User::factory()->create());

        $html = (string) $this->get('/')->assertOk()->getContent();
        $this->assertTrue($this->htmlHas('ui-glass', $html));
        $this->assertTrue($this->htmlHas('ui-modern', $html));
        $this->assertStringContainsString('data-glass-shell', $html);
    }

    public function test_the_new_look_keeps_every_link_the_classic_header_has(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        $html = (string) $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('data-glass-shell', $html);
        $this->assertStringContainsString('data-updates-link', $html);   // What's new
        $this->assertStringContainsString('data-activity-link', $html);  // Activity log (admin)
        $this->assertStringContainsString('data-my-database', $html);    // My database (admin)
    }

    public function test_staff_do_not_get_the_admin_links(): void
    {
        $this->actingAs(User::factory()->create());

        $html = (string) $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('data-updates-link', $html);
        $this->assertStringNotContainsString('data-activity-link', $html);
        $this->assertStringNotContainsString('data-my-database', $html);
    }

    public function test_pages_print_as_black_on_white_in_the_new_looks(): void
    {
        $css = (string) file_get_contents(resource_path('css/app.css'));
        $print = substr($css, (int) strrpos($css, '@media print {'));
        $this->assertStringContainsString('html.ui-glass .g-main *', $print);
        $this->assertStringContainsString('color: #000 !important', $print);
    }

    public function test_staff_can_switch_to_classic_and_back(): void
    {
        $staff = User::factory()->create();
        $this->actingAs($staff);

        $this->post(route('interface'), ['theme' => 'classic'])->assertRedirect()->assertCookie(GlassUi::COOKIE);
        $this->assertSame('classic', $staff->fresh()?->getAttribute('ui_theme'));

        $classic = (string) $this->get('/')->assertOk()->getContent();
        $this->assertFalse($this->htmlHas('ui-glass', $classic));
        $this->assertStringNotContainsString('data-glass-shell', $classic);
        // The way back is on the Profile page, not in the user menu.
        $this->assertStringNotContainsString('data-switch-', $classic);
        $this->assertStringNotContainsString('data-install-app', $classic);
        $this->get(route('profile'))->assertOk()->assertSee('data-interface-switch', false);

        $this->post(route('interface'), ['theme' => 'modern'])->assertRedirect();
        $modern = (string) $this->get('/')->getContent();
        $this->assertTrue($this->htmlHas('ui-modern', $modern));
        // …and the new look's menu carries none of it either.
        $this->assertStringNotContainsString('data-switch-', $modern);
        $this->assertStringNotContainsString('data-install-app', $modern);
    }

    public function test_glass_is_the_same_layout_without_the_modern_colours(): void
    {
        $this->actingAs(User::factory()->create(['ui_theme' => 'glass']));

        $html = (string) $this->get('/')->assertOk()->getContent();
        $this->assertTrue($this->htmlHas('ui-glass', $html));
        $this->assertFalse($this->htmlHas('ui-modern', $html));
    }

    public function test_an_unknown_choice_falls_back_to_the_default(): void
    {
        $staff = User::factory()->create();
        $this->actingAs($staff);

        $this->post(route('interface'), ['theme' => 'neon'])->assertRedirect();
        $this->assertSame('modern', $staff->fresh()?->getAttribute('ui_theme'));
    }

    public function test_the_till_kitchen_and_floor_plan_stay_classic(): void
    {
        $this->actingAs(User::factory()->create(['ui_theme' => 'modern']));

        foreach (GlassUi::CLASSIC_ONLY as $name) {
            $this->assertFalse(GlassUi::active($this->requestFor($name)), $name . ' should stay Classic');
        }
        $this->assertTrue(GlassUi::active($this->requestFor('dashboard')));
    }

    public function test_the_style_guide_is_for_super_admins_only(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Livewire::test(GlassStyleGuide::class)->assertNotFound();

        $this->get(route('profile'))->assertOk()->assertDontSee('data-glass-guide-link', false);

        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'is_admin' => true]));
        $this->get('/app/_ui')->assertOk()->assertSee('g-card-hero', false);
        // Its link sits on the Profile page, not in the user menu.
        $this->get(route('profile'))->assertOk()->assertSee('data-glass-guide-link', false);
        $this->get('/')->assertOk()->assertDontSee(route('glass.guide'), false);
    }

    public function test_the_profile_page_offers_all_three_looks_to_everyone(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('profile'))->assertOk()
            ->assertSee('data-interface-switch', false)
            ->assertSee('value="modern"', false)
            ->assertSee('value="glass"', false)
            ->assertSee('value="classic"', false);
    }

    public function test_the_default_setting_can_be_classic(): void
    {
        config(['erp.ui_default' => 'classic']);
        $this->actingAs(User::factory()->create());

        $this->assertFalse($this->htmlHas('ui-glass', (string) $this->get('/')->getContent()));
    }

    private function requestFor(string $routeName): Request
    {
        $request = Request::create('/x');
        $route = (new Route('GET', '/x', []))->name($routeName);
        $request->setRouteResolver(static fn (): Route => $route);

        return $request;
    }

    private function htmlHas(string $class, string $html): bool
    {
        return preg_match('/<html[^>]*class="[^"]*\b' . preg_quote($class, '/') . '\b/', $html) === 1;
    }
}
