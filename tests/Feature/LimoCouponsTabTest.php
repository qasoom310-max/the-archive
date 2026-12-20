<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Enums\ModuleState;
use App\Erp\Modules\ModuleManager;
use App\Erp\Navigation\ModuleMenu;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Livewire\Navigation\CommandPalette;
use App\Models\Auth\Group;
use App\Models\Auth\ModelAccess;
use App\Models\Ir\IrModule;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Modules\Limousine\Models\LimoCoupon;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Services\CouponGiver;
use Tests\TestCase;

/**
 * The Coupons page as a tab of Limousine, and found by the top search.
 *
 * The page was reached from one button on the Limousine first page only, and
 * the search knew nothing of it: the owner looked for "the voucher page" and
 * did not find it. It now has a tab, and typing "coupon" or "voucher" in the
 * search offers it. Both go by one rule: whoever may open bookings may open
 * Coupons, because the page itself is guarded by the bookings key.
 */
final class LimoCouponsTabTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    /** An Administrator of every app. */
    private User $admin;

    /** An Administrator kept to another app. */
    private User $otherAdmin;

    /** Staff who may open bookings. */
    private User $desk;

    /** Staff with nothing in Limousine. */
    private User $stranger;

    /** Staff holding an access row for coupons alone, which must open nothing. */
    private User $strayRow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $this->actingAs($this->owner);
        app(ModuleManager::class)->install('limousine');

        // Module routes register at boot, gated on the module already being
        // installed, which it was not until the line above.
        Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        Route::getRoutes()->refreshNameLookups();

        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->otherAdmin = User::factory()->create(['is_admin' => true, 'admin_apps' => ['pos']]);
        $this->desk = $this->staffWith('limousine.booking');
        $this->stranger = User::factory()->create(['is_admin' => false]);
        $this->strayRow = $this->staffWith(LimoCoupon::MODEL_KEY);
    }

    /** A member of staff whose own group may read, change and add $model. */
    private function staffWith(string $model): User
    {
        $user = User::factory()->create(['is_admin' => false]);
        $group = Group::query()->create(['name' => 'Group of ' . $user->id, 'code' => 'user:' . $user->id]);
        $user->groups()->attach($group);
        ModelAccess::query()->create([
            'name' => 'test:' . $model . ':' . $user->id,
            'model' => $model,
            'group_id' => $group->id,
            'perm_read' => true,
            'perm_write' => true,
            'perm_create' => true,
            'perm_unlink' => true,
        ]);

        return $user;
    }

    /**
     * @return list<array{0: User, 1: bool}>  each kind of person, and whether Coupons is theirs to open
     */
    private function people(): array
    {
        return [
            [$this->owner, true],
            [$this->admin, true],
            [$this->desk, true],
            [$this->otherAdmin, false],
            [$this->stranger, false],
            [$this->strayRow, false],
        ];
    }

    private function limousine(): IrModule
    {
        return IrModule::query()->where('name', 'limousine')->firstOrFail();
    }

    public function test_coupons_is_a_page_of_limousine_between_commission_agent_and_customer(): void
    {
        $items = app(ModuleMenu::class)->items($this->limousine(), $this->owner);
        $labels = array_column($items, 'label');

        $at = array_search('Coupons', $labels, true);
        $this->assertIsInt($at);
        $this->assertSame('Commission agent', $labels[$at - 1]);
        $this->assertSame('Customer', $labels[$at + 1]);

        $item = $items[$at];
        $this->assertSame(LimoCoupon::MODEL_KEY, $item['model']);
        // The address the page already had: the tab is a new way in, not a new page.
        $this->assertSame(url('/app/limousine/coupon'), $item['url']);
        $this->assertSame(route('limousine.coupon.index'), $item['url']);
    }

    public function test_the_tab_is_offered_to_exactly_the_people_the_page_lets_in(): void
    {
        $menu = app(ModuleMenu::class);

        foreach ($this->people() as [$user, $mayOpen]) {
            $offered = in_array(LimoCoupon::MODEL_KEY, array_column($menu->items($this->limousine(), $user), 'model'), true);
            $this->assertSame($mayOpen, $offered, 'The tab, for user ' . $user->id);

            $page = $this->actingAs($user)->get('/app/limousine/coupon');
            $mayOpen ? $page->assertOk() : $page->assertForbidden();
        }
    }

    public function test_the_tab_sits_in_the_top_bar_and_is_lit_on_its_own_page(): void
    {
        // The Modern look, which is what everyone gets (the test run is pinned to Classic).
        config(['erp.ui_default' => 'modern']);

        $bar = '/<a href="[^"]*\/app\/limousine\/coupon"[^>]*class="g-tab is-active"[^>]*aria-current="page"[^>]*>\s*Coupons\s*<\/a>/';

        $this->assertMatchesRegularExpression($bar, (string) $this->get('/app/limousine/coupon')->assertOk()->getContent());

        // On another page of Limousine it is there, and not lit.
        $bookings = (string) $this->get('/app/limousine/booking')->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression($bar, $bookings);
        $this->assertMatchesRegularExpression('/<a href="[^"]*\/app\/limousine\/coupon"[^>]*class="g-tab"[^>]*>\s*Coupons\s*<\/a>/', $bookings);

        // The page carries the tab's name, also in the browser tab.
        $this->get('/app/limousine/coupon')->assertSee('<title>Coupons', false)->assertDontSee('Refund coupons');
    }

    public function test_the_name_has_its_arabic(): void
    {
        // The first page's button and the tab print the name through a variable,
        // which the Arabic check of written-out texts cannot see.
        $this->assertSame('القسائم', __('Coupons', [], 'ar'));
        $this->assertNotSame('Vouchers a customer can spend on a booking', __('Vouchers a customer can spend on a booking', [], 'ar'));
        $this->assertNotSame('Taken back on', __('Taken back on', [], 'ar'));
    }

    public function test_the_list_and_form_engine_can_read_coupons_and_never_write_one(): void
    {
        $access = app(AccessControl::class);
        // Even with a row that says everybody may change and add coupons.
        $this->grantEveryone(LimoCoupon::MODEL_KEY);

        foreach ($this->people() as [$user, $mayOpen]) {
            $this->assertSame($mayOpen, $access->allows($user, LimoCoupon::MODEL_KEY, Permission::Read), 'Reading, for user ' . $user->id);

            foreach ([Permission::Write, Permission::Create, Permission::Unlink] as $permission) {
                $this->assertFalse($access->allows($user, LimoCoupon::MODEL_KEY, $permission), $permission->name . ', for user ' . $user->id);
            }
        }

        $this->assertFalse($access->allows(null, LimoCoupon::MODEL_KEY, Permission::Read));
    }

    public function test_a_plain_download_of_the_list_goes_by_the_same_rule_and_shows_a_coupon_taken_back(): void
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Guest', 'phone' => '+973 0000 0000']);
        $giver = app(CouponGiver::class);
        $standing = $giver->give($customer, 40, now()->addYear(), 'Apology for a late car', $this->owner->id);
        $takenBack = $giver->give($customer, 25, now()->addYear(), 'Given by mistake', $this->owner->id);
        $this->assertTrue($giver->takeBack($takenBack, $this->owner->id));

        $lines = preg_split('/\R/', trim($this->get('/app/export/' . LimoCoupon::MODEL_KEY . '/csv')->assertOk()->streamedContent()));
        $this->assertIsArray($lines);

        // The amount is headed "Issued": it is what the coupon was made for, not what is left.
        $this->assertStringContainsString('Issued', $lines[0]);
        $this->assertStringContainsString('Taken back on', $lines[0]);
        $this->assertStringNotContainsString('Remaining', $lines[0]);

        $rowOf = static fn (LimoCoupon $coupon): string => (string) collect($lines)->first(static fn (string $line): bool => str_contains($line, $coupon->code));
        $this->assertStringContainsString('Demo Guest', $rowOf($standing));
        $this->assertStringContainsString('Given by mistake', $rowOf($takenBack));
        // The coupon taken back carries the day it was; the one that stands has nothing there.
        $this->assertStringContainsString(now()->format('Y'), (string) str_getcsv($rowOf($takenBack))[5]);
        $this->assertSame('', trim((string) str_getcsv($rowOf($standing))[5], " \u{2014}-"));

        foreach ($this->people() as [$user, $mayOpen]) {
            $download = $this->actingAs($user)->get('/app/export/' . LimoCoupon::MODEL_KEY . '/csv');
            $mayOpen ? $download->assertOk() : $download->assertForbidden();
        }
    }

    public function test_the_top_search_finds_the_page_by_coupon_and_by_voucher(): void
    {
        $address = 'href="' . url('/app/limousine/coupon') . '"';

        foreach (['voucher', 'Vouchers', 'coupon', 'COUPONS', 'قسيمة', 'القسائم', 'كوبون'] as $typed) {
            Livewire::test(CommandPalette::class)
                ->set('query', $typed)
                ->assertSeeHtml($address)
                ->assertSee('Coupons')
                ->assertSee('Vouchers a customer can spend on a booking')
                ->assertSee('Limousine');
        }

        // Typed with a space before or after, as the desk does.
        Livewire::test(CommandPalette::class)->set('query', ' voucher ')->assertSeeHtml($address);

        // A word that has nothing to do with it.
        Livewire::test(CommandPalette::class)->set('query', 'invoice')->assertDontSeeHtml($address);
    }

    public function test_the_search_offers_the_page_only_to_the_people_it_lets_in(): void
    {
        $address = 'href="' . url('/app/limousine/coupon') . '"';

        foreach ($this->people() as [$user, $mayOpen]) {
            $search = Livewire::actingAs($user)->test(CommandPalette::class)->set('query', 'voucher');
            $mayOpen ? $search->assertSeeHtml($address) : $search->assertDontSeeHtml($address);
        }
    }

    public function test_the_open_search_lists_the_apps_only_until_something_is_typed(): void
    {
        $address = 'href="' . url('/app/limousine/coupon') . '"';

        Livewire::test(CommandPalette::class)
            ->assertSee('Limousine')
            ->assertDontSeeHtml($address)
            ->set('query', '   ')
            ->assertDontSeeHtml($address)
            ->set('query', 'vou')
            ->assertSeeHtml($address)
            ->set('query', '')
            ->assertDontSeeHtml($address);
    }

    public function test_a_database_that_does_not_run_limousine_is_not_offered_the_page(): void
    {
        $this->limousine()->forceFill(['state' => ModuleState::Uninstalled])->save();

        Livewire::test(CommandPalette::class)
            ->set('query', 'voucher')
            ->assertDontSeeHtml('/app/limousine/coupon')
            ->assertSee('No matches.');
    }

    public function test_the_search_pill_gives_way_before_a_tab_slides_under_the_bell(): void
    {
        // One more tab makes the bar tighter. On a small laptop "More" was pushed
        // under the bell; the pill now shrinks first. A rule of the look, so it is
        // pinned where the rule is written.
        $css = (string) file_get_contents(resource_path('css/app.css'));

        $this->assertMatchesRegularExpression(
            '/@media \(min-width: 768px\) \{\s*html\.ui-glass \.g-search \{ flex: 0 1000 260px; min-width: 96px; \}\s*html\.ui-glass \.g-tabs \{ flex: 1 1 auto; \}\s*\}/',
            $css,
        );
    }
}
