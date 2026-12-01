<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\Pos\Models\PosCategory;
use Modules\Pos\Models\PosProduct;
use Modules\WooCommerce\Console\TakeDownHeldBackProducts;
use Modules\WooCommerce\Jobs\SyncProductToWooCommerce;
use Modules\WooCommerce\Livewire\ProductWebsiteStatus;
use Modules\WooCommerce\Livewire\WooCommerceSettings;
use Modules\WooCommerce\Models\WooCommerceConfiguration;
use Modules\WooCommerce\Models\WooCommerceProductLink;
use Modules\WooCommerce\Providers\WooCommerceServiceProvider;
use Modules\WooCommerce\Services\WooCommerceService;
use Tests\TestCase;

/**
 * Phase A — ERP → WooCommerce product push: per-database encrypted config, a
 * queued upsert job, the product save/delete hooks, and the admin Settings tab.
 */
final class WooCommerceModuleTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    private function install(): void
    {
        // Pulls pos (its dependency) too.
        app(ModuleManager::class)->install('woocommerce');
    }

    private function configure(): WooCommerceConfiguration
    {
        return WooCommerceConfiguration::query()->create([
            'store_url' => 'https://shop.example.com',
            'consumer_key' => 'ck_live_secret',
            'consumer_secret' => 'cs_live_secret',
            'api_version' => 'wc/v3',
            'enabled' => true,
        ]);
    }

    /**
     * A product the store would accept: named, categorised, priced and
     * photographed. Anything less is held back from the website by design
     * (see PosProduct::readyForOnlineStore()), so a fixture for testing the
     * push has to be a finished listing.
     */
    private function product(array $attributes = []): PosProduct
    {
        return PosProduct::query()->create(array_merge([
            'name' => 'Oud Perfume',
            'price' => 25.0,
            'tax_rate' => 0.0,
            'active' => true,
            'stock_on_hand' => 7,
            'barcode' => 'OUD-001',
            'pos_category_id' => PosCategory::query()->create(['name' => 'Perfume '.uniqid()])->id,
            'image_path' => 'pos_products/oud.webp',
        ], $attributes));
    }

    public function test_a_busy_database_fails_one_product_instead_of_stopping_the_sync(): void
    {
        $this->install();
        $this->configure();
        $this->product(['barcode' => 'OUD-001']);
        $this->product(['barcode' => 'OUD-002', 'name' => 'Musk']);

        Http::fake(['*' => Http::response(['id' => 1], 200)]);

        // Every status write hits a locked database, the way Kaleem's did.
        WooCommerceProductLink::saving(static function (): never {
            throw new \RuntimeException('SQLSTATE[HY000]: General error: 5 database is locked');
        });

        $result = app(WooCommerceService::class)->syncAllActiveNow();

        $this->assertSame(0, $result['synced']);
        $this->assertSame(2, $result['failed']);
        $this->assertStringContainsString('database is locked', (string) $result['error']);
    }

    public function test_a_push_from_a_business_database_is_sent_back_to_it_without_a_cookie(): void
    {
        $owner = User::factory()->create(['is_admin' => true, 'email' => 'owner@erp.test']);
        $manager = app(\App\Erp\Tenancy\WorkspaceManager::class);
        $workspace = $manager->provision('Kaleem', $owner, ['woocommerce']);

        \Illuminate\Support\Facades\Bus::fake();

        // No workspace cookie: how an account locked to one business works.
        $manager->withTenant((string) $workspace->databasePath(), function (): void {
            $this->configure();
            app(WooCommerceService::class)->syncProduct($this->product());
        });

        \Illuminate\Support\Facades\Bus::assertDispatched(
            SyncProductToWooCommerce::class,
            fn (SyncProductToWooCommerce $job): bool => $job->workspaceId === (int) $workspace->id,
        );
    }

    private function productForm(PosProduct $product): \Livewire\Features\SupportTesting\Testable
    {
        return \Livewire\Livewire::test(\App\Livewire\Views\FormView::class, [
            'model' => PosProduct::class,
            'modelKey' => 'pos.product',
            'recordId' => $product->id,
        ]);
    }

    public function test_ticking_online_on_a_product_without_a_photo_unticks_and_says_why(): void
    {
        $this->install();
        $this->configure();
        Http::fake(['*' => Http::response(['id' => 1], 200)]);
        $product = $this->product(['image_path' => null, 'publish_online' => false]);

        $this->productForm($product)
            ->set('form.publish_online', true)
            // The record refused the tick, so the box shows what was saved…
            ->assertSet('form.publish_online', false)
            // …and says what is missing.
            ->assertSeeHtml('data-field-warning="publish_online"')
            ->assertSee('a photo');

        $this->assertFalse((bool) $product->fresh()->publish_online);
    }

    public function test_a_product_ready_for_the_website_keeps_its_tick_and_no_warning(): void
    {
        $this->install();
        $this->configure();
        Http::fake(['*' => Http::response(['id' => 1], 200)]);
        $product = $this->product(['publish_online' => false]);

        $this->productForm($product)
            ->set('form.publish_online', true)
            ->assertSet('form.publish_online', true)
            ->assertDontSeeHtml('data-field-warning="publish_online"');
    }

    public function test_no_website_warning_where_no_store_is_connected(): void
    {
        $this->install();
        $product = $this->product(['image_path' => null]);

        $this->productForm($product)->assertDontSeeHtml('data-field-warning="publish_online"');
    }

    public function test_install_creates_the_config_and_link_tables(): void
    {
        $this->install();

        $this->assertTrue(Schema::hasTable('woocommerce_configuration'));
        $this->assertTrue(Schema::hasTable('woocommerce_product_links'));
    }

    public function test_credentials_are_encrypted_at_rest(): void
    {
        $this->install();

        Livewire::test(WooCommerceSettings::class)
            ->set('storeUrl', 'https://shop.example.com')
            ->set('consumerKey', 'ck_SUPER_SECRET')
            ->set('consumerSecret', 'cs_SUPER_SECRET')
            ->set('enabled', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('saved', true)
            ->assertSet('consumerKey', ''); // cleared after save

        $config = WooCommerceConfiguration::current();
        $this->assertTrue($config->isConfigured());
        $this->assertSame('ck_SUPER_SECRET', $config->consumer_key);

        $raw = DB::table('woocommerce_configuration')->value('consumer_key');
        $this->assertIsString($raw);
        $this->assertNotSame('ck_SUPER_SECRET', $raw);
    }

    public function test_enabling_without_credentials_is_rejected(): void
    {
        $this->install();

        Livewire::test(WooCommerceSettings::class)
            ->set('enabled', true)
            ->set('storeUrl', '')
            ->call('save')
            ->assertHasErrors('enabled')
            ->assertSet('saved', false);
    }

    public function test_non_admin_cannot_open_the_settings_tab(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        Livewire::test(WooCommerceSettings::class)->assertForbidden();
    }

    public function test_service_queues_a_sync_and_creates_a_link(): void
    {
        $this->install();
        $this->configure();
        $product = $this->product();
        Bus::fake();

        app(WooCommerceService::class)->syncProduct($product);

        Bus::assertDispatched(SyncProductToWooCommerce::class, function (SyncProductToWooCommerce $job) use ($product): bool {
            return $job->posProductId === (int) $product->id && $job->action === 'sync';
        });

        $link = WooCommerceProductLink::query()->where('pos_product_id', $product->id)->first();
        $this->assertNotNull($link);
        $this->assertSame('queued', $link->last_status);
    }

    public function test_service_no_ops_when_not_configured(): void
    {
        $this->install();
        $product = $this->product();
        Bus::fake();

        // No config row → unconfigured.
        app(WooCommerceService::class)->syncProduct($product);

        Bus::assertNothingDispatched();
        $this->assertSame(0, WooCommerceProductLink::query()->count());
    }

    public function test_job_creates_a_remote_product_then_updates_it(): void
    {
        $this->install();
        $this->configure();
        $product = $this->product();

        Http::fake([
            // The category term lookup is its own call; the product call is what this test is about.
            "*/wp-json/wc/v3/products/categories*" => Http::response([["id" => 42, "name" => "Perfume"]], 200),
            '*/wp-json/wc/v3/products' => Http::response(['id' => 555], 201),
            '*/wp-json/wc/v3/products/555' => Http::response(['id' => 555], 200),
        ]);

        // First run → POST, stores the remote id.
        (new SyncProductToWooCommerce((int) $product->id))->handle(app(WooCommerceService::class));

        $link = WooCommerceProductLink::query()->where('pos_product_id', $product->id)->firstOrFail();
        $this->assertSame(555, $link->woo_id);
        $this->assertSame('synced', $link->last_status);

        Http::assertSent(function ($request): bool {
            // …the product call, not the category lookup that shares the path.
            return $request->method() === 'POST'
                && str_ends_with(strtok($request->url(), '?'), '/wp-json/wc/v3/products')
                && $request['sku'] === 'OUD-001'
                && $request['status'] === 'publish'
                && $request['stock_quantity'] === 7;
        });

        // Second run → PUT to the same remote id (update, not duplicate).
        (new SyncProductToWooCommerce((int) $product->id))->handle(app(WooCommerceService::class));

        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/wp-json/wc/v3/products/555'));
    }

    public function test_secondary_gallery_images_push_after_the_primary(): void
    {
        $this->install();
        $this->configure();
        $product = $this->product([
            'image_path' => 'pos_products/primary.webp',
            'gallery_images' => ['pos_products/extra1.webp', 'pos_products/extra2.webp'],
        ]);

        Http::fake([
            // The category term lookup is its own call; the product call is what this test is about.
            "*/wp-json/wc/v3/products/categories*" => Http::response([["id" => 42, "name" => "Perfume"]], 200),
            '*/wp-json/wc/v3/products' => Http::response(['id' => 777], 201),
        ]);

        (new SyncProductToWooCommerce((int) $product->id))->handle(app(WooCommerceService::class));

        Http::assertSent(function ($request): bool {
            $images = $request['images'] ?? [];

            // Primary first, then both gallery images, in order.
            return is_array($images)
                && count($images) === 3
                && str_contains((string) $images[0]['src'], 'primary.webp')
                && str_contains((string) $images[1]['src'], 'extra1.webp')
                && str_contains((string) $images[2]['src'], 'extra2.webp');
        });
    }

    public function test_the_product_category_maps_to_a_woocommerce_term(): void
    {
        $this->install();
        $this->configure();
        $category = PosCategory::query()->create(['name' => 'Men']);
        $product = $this->product(['pos_category_id' => $category->id]);

        Http::fake([
            // The store already has a "Men" category (matched by name on search).
            '*/wp-json/wc/v3/products/categories*' => Http::response([['id' => 42, 'name' => 'Men']], 200),
            '*/wp-json/wc/v3/products' => Http::response(['id' => 888], 201),
        ]);

        (new SyncProductToWooCommerce((int) $product->id))->handle(app(WooCommerceService::class));

        Http::assertSent(function ($request): bool {
            if ($request->method() !== 'POST' || ! str_ends_with(strtok($request->url(), '?'), '/products')) {
                return false;
            }
            $categories = $request['categories'] ?? [];

            return is_array($categories)
                && count($categories) === 1
                && (int) $categories[0]['id'] === 42;
        });
    }

    public function test_a_missing_category_is_created_on_the_store(): void
    {
        $this->install();
        $this->configure();
        $category = PosCategory::query()->create(['name' => 'Women']);
        $product = $this->product(['pos_category_id' => $category->id]);

        Http::fake([
            // Search returns nothing → the service creates the term, gets id 9.
            '*/wp-json/wc/v3/products/categories*' => Http::sequence()
                ->push([], 200)          // GET search: empty
                ->push(['id' => 9, 'name' => 'Women'], 201), // POST create
            '*/wp-json/wc/v3/products' => Http::response(['id' => 889], 201),
        ]);

        (new SyncProductToWooCommerce((int) $product->id))->handle(app(WooCommerceService::class));

        // The store was asked to create the missing category…
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with(strtok($request->url(), '?'), '/products/categories')
            && $request['name'] === 'Women');

        // …and the product carries that new term id.
        Http::assertSent(function ($request): bool {
            if ($request->method() !== 'POST' || ! str_ends_with(strtok($request->url(), '?'), '/products')) {
                return false;
            }

            return (int) ($request['categories'][0]['id'] ?? 0) === 9;
        });
    }

    public function test_job_unpublish_sets_the_remote_listing_to_draft(): void
    {
        $this->install();
        $this->configure();
        $product = $this->product();

        WooCommerceProductLink::query()->create([
            'pos_product_id' => $product->id,
            'woo_id' => 900,
        ]);

        Http::fake(['*/wp-json/wc/v3/products/900' => Http::response(['id' => 900], 200)]);

        (new SyncProductToWooCommerce((int) $product->id, 'unpublish'))->handle(app(WooCommerceService::class));

        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/products/900')
            && $request['status'] === 'draft');

        $this->assertSame('unpublished', WooCommerceProductLink::query()
            ->where('pos_product_id', $product->id)->value('last_status'));
    }

    public function test_a_failed_push_marks_the_link_and_throws(): void
    {
        $this->install();
        $this->configure();
        $product = $this->product();

        Http::fake(['*' => Http::response('bad request', 400)]);

        try {
            (new SyncProductToWooCommerce((int) $product->id))->handle(app(WooCommerceService::class));
            $this->fail('Expected a WooCommerceException.');
        } catch (\Modules\WooCommerce\Exceptions\WooCommerceException) {
            // expected
        }

        $this->assertSame('failed', WooCommerceProductLink::query()
            ->where('pos_product_id', $product->id)->value('last_status'));
    }

    public function test_sync_all_now_runs_synchronously_and_reports_outcomes(): void
    {
        $this->install();
        $this->configure();

        // Configured but the database has no products → clear, accurate message.
        $empty = Livewire::test(WooCommerceSettings::class)->call('syncAllNow');
        $this->assertStringContainsString('No active products', (string) $empty->get('syncMessage'));
        $this->assertFalse($empty->get('syncError'));

        // With a product + a healthy store → synced immediately (no queue).
        $product = $this->product();
        Http::fake([
            // The category term lookup is its own call; the product call is what this test is about.
            "*/wp-json/wc/v3/products/categories*" => Http::response([["id" => 42, "name" => "Perfume"]], 200),
            '*/wp-json/wc/v3/products' => Http::response(['id' => 321], 201),
        ]);

        $ok = Livewire::test(WooCommerceSettings::class)->call('syncAllNow');
        $this->assertStringContainsString('synced', (string) $ok->get('syncMessage'));
        $this->assertFalse($ok->get('syncError'));
        $this->assertSame(321, WooCommerceProductLink::query()->where('pos_product_id', $product->id)->value('woo_id'));
    }

    public function test_sync_all_now_surfaces_a_store_error(): void
    {
        $this->install();
        $this->configure();
        $this->product();

        Http::fake(['*' => Http::response('Unauthorized', 401)]);

        $component = Livewire::test(WooCommerceSettings::class)->call('syncAllNow');

        $this->assertTrue($component->get('syncError'));
        $this->assertStringContainsString('failed', (string) $component->get('syncMessage'));
        $this->assertStringContainsString('401', (string) $component->get('syncMessage'));
    }

    public function test_saving_an_active_product_queues_a_push_when_enabled(): void
    {
        $this->install();
        $this->configure();
        // The module's boot() (and its model hooks) doesn't run after an in-test
        // install — register it explicitly, like PurchaseConfirmTest does.
        $this->app->register(WooCommerceServiceProvider::class);
        Bus::fake();

        $this->product();

        Bus::assertDispatched(SyncProductToWooCommerce::class);
    }

    public function test_a_retried_create_adopts_the_existing_listing_instead_of_duplicating(): void
    {
        // If the store is slow and the reply is lost, the product WAS created —
        // the ERP just never learned its id. Retrying used to create it again.
        $this->install();
        $this->configure();
        $product = $this->product();

        Http::fake([
            // The category term lookup is its own call; the product call is what this test is about.
            "*/wp-json/wc/v3/products/categories*" => Http::response([["id" => 42, "name" => "Perfume"]], 200),
            // The SKU lookup finds the listing the lost reply belonged to.
            '*/wp-json/wc/v3/products?sku=OUD-001' => Http::response([['id' => 888, 'sku' => 'OUD-001']], 200),
            '*/wp-json/wc/v3/products/888' => Http::response(['id' => 888], 200),
            '*/wp-json/wc/v3/products' => Http::response(['id' => 999], 201),
        ]);

        (new SyncProductToWooCommerce((int) $product->id))->handle(app(WooCommerceService::class));

        $link = WooCommerceProductLink::query()->where('pos_product_id', $product->id)->firstOrFail();
        $this->assertSame(888, $link->woo_id, 'the existing listing should be adopted');

        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/wp-json/wc/v3/products'));
    }

    /**
     * A product can be real in the shop and not ready for the website — no
     * photo, no description yet. `active` cannot say that (it would take the
     * product off the register too), so the product carries its own switch.
     */
    public function test_a_product_held_back_from_the_website_is_never_listed(): void
    {
        $this->install();
        $this->configure();
        $product = $this->product(['publish_online' => false]);

        Http::fake(['*' => Http::response(['id' => 1], 201)]);

        $result = app(WooCommerceService::class)->pushNow((int) $product->id);

        $this->assertTrue($result['skipped']);
        Http::assertNothingSent();
    }

    /** Turning it off takes down what is already on the store, not just future pushes. */
    public function test_holding_back_a_listed_product_takes_it_down(): void
    {
        $this->install();
        $this->configure();
        $product = $this->product();

        WooCommerceProductLink::query()->create(['pos_product_id' => $product->id, 'woo_id' => 900]);
        $product->update(['publish_online' => false]);

        Http::fake(['*/wp-json/wc/v3/products/900' => Http::response(['id' => 900], 200)]);

        app(WooCommerceService::class)->pushNow((int) $product->id);

        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/products/900')
            && $request['status'] === 'draft');
    }

    public function test_a_new_product_is_shown_online_unless_it_is_held_back(): void
    {
        $this->install();

        $this->assertTrue($this->product(['barcode' => 'A-1'])->publishesOnline());
        $this->assertFalse($this->product(['barcode' => 'A-2', 'publish_online' => false])->publishesOnline());
        $this->assertFalse($this->product(['barcode' => 'A-3', 'active' => false])->publishesOnline());
    }

    /**
     * The switch cannot claim more than the product has. A listing needs a
     * name, a category, a price and a photo; ticking it on anything less
     * turns it straight back off at save time, so nobody has to remember
     * which products were still waiting for their photo.
     */
    public function test_an_unfinished_product_switches_itself_off(): void
    {
        $this->install();

        $noPhoto = $this->product(['barcode' => 'B-1', 'image_path' => null, 'publish_online' => true]);
        $noCategory = $this->product(['barcode' => 'B-2', 'pos_category_id' => null, 'publish_online' => true]);
        $noPrice = $this->product(['barcode' => 'B-3', 'price' => 0, 'publish_online' => true]);

        $this->assertFalse((bool) $noPhoto->refresh()->publish_online);
        $this->assertFalse((bool) $noCategory->refresh()->publish_online);
        $this->assertFalse((bool) $noPrice->refresh()->publish_online);
        $this->assertSame(['photo'], $noPhoto->missingForOnlineStore());

        // …and it comes back on by hand once the photo is there.
        $noPhoto->update(['image_path' => 'pos_products/oud.webp', 'publish_online' => true]);
        $this->assertTrue((bool) $noPhoto->refresh()->publish_online);
    }

    /**
     * Switching the flag off through the app pushes the takedown itself, but a
     * product held back any other way — a data migration, an import, an edit
     * made before the store was connected — would leave a listing up that
     * nobody would think to go and remove. The deploy runs this.
     */
    public function test_the_takedown_command_removes_listings_the_erp_no_longer_publishes(): void
    {
        $this->install();
        $this->configure();

        $heldBack = $this->product(['barcode' => 'C-1', 'image_path' => null]);
        $listed = $this->product(['barcode' => 'C-2']);

        WooCommerceProductLink::query()->create(['pos_product_id' => $heldBack->id, 'woo_id' => 900]);
        WooCommerceProductLink::query()->create(['pos_product_id' => $listed->id, 'woo_id' => 901]);

        Http::fake(['*' => Http::response(['id' => 900], 200)]);

        Artisan::registerCommand(new TakeDownHeldBackProducts());
        $this->artisan('woocommerce:take-down-held-back')->assertExitCode(0);

        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/products/900')
            && $request['status'] === 'draft');

        // The finished listing is left exactly as it is.
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/products/901'));

        $this->assertSame('unpublished', WooCommerceProductLink::query()
            ->where('pos_product_id', $heldBack->id)->value('last_status'));
    }

    public function test_the_takedown_command_removes_a_listing_whose_product_was_deleted(): void
    {
        $this->install();
        $this->configure();

        $gone = $this->product(['barcode' => 'C-3']);
        $goneId = (int) $gone->id;

        WooCommerceProductLink::query()->create(['pos_product_id' => $goneId, 'woo_id' => 902]);

        // Deleted straight out of the table, so the model's own delete hook
        // never fires — the same hole a store outage or a late connection
        // leaves: a listing nobody in the ERP can see any more.
        PosProduct::query()->whereKey($goneId)->delete();

        Http::fake(['*' => Http::response(['id' => 902], 200)]);

        Artisan::registerCommand(new TakeDownHeldBackProducts());
        $this->artisan('woocommerce:take-down-held-back')->assertExitCode(0);

        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/products/902')
            && $request['status'] === 'draft');

        $this->assertSame('unpublished', WooCommerceProductLink::query()
            ->where('pos_product_id', $goneId)->value('last_status'));
    }

    /**
     * A store that is unreachable, slow, or behind a broken certificate throws
     * out of the HTTP client. That used to escape the push and show the admin
     * a 500 page part-way through a sync; it is a failed push like any other.
     */
    public function test_a_store_that_cannot_be_reached_is_a_failed_push_not_an_error_page(): void
    {
        $this->install();
        $this->configure();
        $product = $this->product();

        Http::fake(fn () => throw new ConnectionException('Could not resolve host: shop.example.com'));

        $result = app(WooCommerceService::class)->pushNow((int) $product->id);

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['skipped']);
        $this->assertStringContainsString('Could not resolve host', (string) $result['error']);
        $this->assertSame('failed', WooCommerceProductLink::query()
            ->where('pos_product_id', $product->id)->value('last_status'));
    }

    /** …and the button says so, instead of the admin meeting a 500 page. */
    public function test_the_sync_button_reports_a_store_that_cannot_be_reached(): void
    {
        $this->install();
        $this->configure();
        $this->product();

        Http::fake(fn () => throw new ConnectionException('Could not resolve host: shop.example.com'));

        $component = Livewire::test(WooCommerceSettings::class)->call('syncAllNow');

        $this->assertTrue($component->get('syncError'));
        $this->assertStringContainsString('failed', (string) $component->get('syncMessage'));
    }

    // ── "Website" box on the product page ─────────────────────────────────

    private function websiteBox(PosProduct $product): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::test(ProductWebsiteStatus::class, ['productId' => $product->id]);
    }

    public function test_the_website_box_shows_the_stores_refusal_in_its_own_words(): void
    {
        $this->install();
        $this->configure();
        Bus::fake();
        $product = $this->product();
        WooCommerceProductLink::query()->updateOrCreate(['pos_product_id' => $product->id], [
            'last_status' => 'failed',
            'last_error' => 'HTTP 400: {"code":"woocommerce_product_image_upload_error"}',
        ]);

        $this->websiteBox($product)
            ->assertSeeHtml('data-website-status="failed"')
            ->assertSee('woocommerce_product_image_upload_error');
    }

    public function test_send_now_pushes_straight_away_without_the_queue(): void
    {
        $this->install();
        $this->configure();
        Bus::fake();
        $product = $this->product();
        Http::fake([
            '*/products/categories*' => Http::response([['id' => 5, 'name' => $product->category?->name]], 200),
            '*/products?*' => Http::response([], 200),
            '*/products' => Http::response(['id' => 4321], 201),
        ]);

        $this->websiteBox($product)
            ->call('sendNow')
            ->assertSet('resultOk', true)
            ->assertSeeHtml('data-website-status="on"')
            ->assertSeeHtml('https://shop.example.com/?p=4321');

        $link = WooCommerceProductLink::query()->where('pos_product_id', $product->id)->firstOrFail();
        $this->assertSame('synced', $link->last_status);
        $this->assertSame(4321, $link->woo_id);
        Bus::assertNotDispatched(SyncProductToWooCommerce::class);
    }

    public function test_send_now_reports_a_refusal(): void
    {
        $this->install();
        $this->configure();
        Bus::fake();
        $product = $this->product();
        Http::fake(['*' => Http::response('{"code":"woocommerce_rest_authentication_error"}', 401)]);

        $this->websiteBox($product)
            ->call('sendNow')
            ->assertSet('resultOk', false)
            ->assertSee('woocommerce_rest_authentication_error')
            ->assertSeeHtml('data-website-status="failed"');
    }

    public function test_the_box_follows_a_save_on_the_product_form(): void
    {
        $this->install();
        $this->configure();
        Bus::fake();
        $product = $this->product();
        Http::fake(['*' => Http::response('nope', 500)]);

        $box = $this->websiteBox($product)->call('sendNow')->assertSet('resultOk', false);
        $this->assertNotSame('', $box->get('result'));

        // A save queues a fresh push, so the old result no longer applies.
        WooCommerceProductLink::query()->where('pos_product_id', $product->id)->update(['last_status' => 'queued', 'updated_at' => now()]);
        $box->dispatch('record-saved', id: $product->id)
            ->assertSet('result', '')
            ->assertSeeHtml('data-website-status="queued"');
    }

    public function test_a_push_waiting_too_long_reads_as_stuck(): void
    {
        $this->install();
        $this->configure();
        Bus::fake();
        $product = $this->product();
        $link = WooCommerceProductLink::query()->updateOrCreate(['pos_product_id' => $product->id], ['last_status' => 'queued']);
        WooCommerceProductLink::query()->whereKey($link->id)->update(['updated_at' => now()->subMinutes(30)]);

        $this->websiteBox($product)->assertSeeHtml('data-website-status="stuck"');
    }

    public function test_a_switched_off_connection_says_so_and_offers_no_send(): void
    {
        $this->install();
        $this->configure()->update(['enabled' => false]);
        $product = $this->product();

        $this->assertTrue(ProductWebsiteStatus::available());
        $this->websiteBox($product)
            ->assertSeeHtml('data-website-status="off"')
            ->assertDontSeeHtml('data-website-send');
    }

    public function test_a_product_not_ready_is_explained_and_not_sent(): void
    {
        $this->install();
        $this->configure();
        Bus::fake();
        Http::fake();
        $product = $this->product(['image_path' => null]);

        $this->websiteBox($product)
            ->assertSeeHtml('data-website-status="held_back"')
            ->assertDontSeeHtml('data-website-send')
            ->call('sendNow')
            ->assertSet('resultOk', false);

        Http::assertNothingSent();
    }

    public function test_the_box_is_hidden_where_no_store_is_set_up(): void
    {
        $this->install();

        $this->assertFalse(ProductWebsiteStatus::available());
    }

    public function test_a_user_without_product_access_cannot_open_the_box(): void
    {
        $this->install();
        $this->configure();
        $product = $this->product();
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->websiteBox($product)->assertForbidden();
    }

    public function test_the_website_description_box_shows_only_while_the_product_goes_online(): void
    {
        $this->install();
        $this->configure();
        Http::fake(['*' => Http::response(['id' => 1], 200)]);
        $product = $this->product();

        $this->productForm($product)
            ->assertSee('Website description')
            ->set('form.publish_online', false)
            ->assertDontSee('Website description')
            ->set('form.publish_online', true)
            ->assertSee('Website description')
            ->set('form.description', 'A warm oud.')
            ->assertHasNoErrors();

        $this->assertSame('A warm oud.', $product->fresh()?->description);
    }

    public function test_no_website_description_box_where_no_store_is_connected(): void
    {
        $this->install();
        $product = $this->product();

        $this->productForm($product)->assertDontSee('Website description');
    }

    public function test_the_description_is_pushed_and_an_empty_one_leaves_the_websites_alone(): void
    {
        $this->install();
        $this->configure();
        $product = $this->product(['description' => "Warm oud & amber.\nLasts all day."]);

        Http::fake([
            '*/wp-json/wc/v3/products/categories*' => Http::response([['id' => 42, 'name' => 'Perfume']], 200),
            '*/wp-json/wc/v3/products' => Http::response(['id' => 555], 201),
            '*/wp-json/wc/v3/products/555' => Http::response(['id' => 555], 200),
        ]);

        (new SyncProductToWooCommerce((int) $product->id))->handle(app(WooCommerceService::class));

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with((string) strtok($request->url(), '?'), '/wp-json/wc/v3/products')
            && $request['description'] === "Warm oud &amp; amber.\nLasts all day.");

        // Emptied here: the push carries no description, so the website keeps its own.
        $product->forceFill(['description' => ''])->saveQuietly();
        (new SyncProductToWooCommerce((int) $product->id))->handle(app(WooCommerceService::class));

        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && ! array_key_exists('description', $request->data()));
    }

    public function test_editing_the_description_sends_the_product_again(): void
    {
        $this->install();
        $this->configure();
        $product = $this->product();
        $this->app->register(WooCommerceServiceProvider::class);
        Bus::fake();

        $product->description = 'New words.';
        $product->save();

        Bus::assertDispatched(SyncProductToWooCommerce::class);
    }

    public function test_the_website_description_is_written_in_english_and_arabic(): void
    {
        $this->install();
        $this->configure();
        Http::fake(['*' => Http::response(['id' => 1], 200)]);
        $product = $this->product();

        $this->productForm($product)
            ->assertSeeHtml("switchLocale('description', 'ar')")
            ->set('form.description', 'A warm oud.')
            ->call('switchLocale', 'description', 'ar')
            ->set('form.description', 'عود دافئ.')
            ->assertHasNoErrors();

        $this->assertSame(
            ['en' => 'A warm oud.', 'ar' => 'عود دافئ.'],
            $product->fresh()?->getTranslations('description'),
        );
    }

    public function test_the_website_gets_the_english_description_or_the_arabic_when_there_is_no_english(): void
    {
        $this->install();
        $this->configure();
        $product = $this->product();
        $product->setTranslations('description', ['en' => 'Warm oud.', 'ar' => 'عود دافئ.'])->saveQuietly();

        Http::fake([
            '*/wp-json/wc/v3/products/categories*' => Http::response([['id' => 42, 'name' => 'Perfume']], 200),
            '*/wp-json/wc/v3/products' => Http::response(['id' => 555], 201),
            '*/wp-json/wc/v3/products/555' => Http::response(['id' => 555], 200),
        ]);

        (new SyncProductToWooCommerce((int) $product->id))->handle(app(WooCommerceService::class));
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with((string) strtok($request->url(), '?'), '/wp-json/wc/v3/products')
            && $request['description'] === 'Warm oud.');

        $product->setTranslations('description', ['en' => '', 'ar' => 'عود دافئ.'])->saveQuietly();
        (new SyncProductToWooCommerce((int) $product->id))->handle(app(WooCommerceService::class));
        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && ($request->data()['description'] ?? null) === 'عود دافئ.');
    }
}
