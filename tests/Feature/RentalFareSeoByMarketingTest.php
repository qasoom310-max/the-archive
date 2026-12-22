<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Office\OfficeTokens;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\OfficeToken;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Livewire\Livewire;
use Modules\Rental\Livewire\FareCarForm;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\FareCarSource;
use Modules\Rental\Models\RentalSupplier;
use Modules\Rental\Models\Vehicle;
use Modules\Rental\Services\FareSeoDrafts;
use Tests\TestCase;

/**
 * The office's Marketing Manager writes a car's SEO (owner, 2026-12-06): asked
 * in the ERP, read and drafted through the office API, approved by a person.
 */
final class RentalFareSeoByMarketingTest extends TestCase
{
    use DatabaseMigrations;

    private Workspace $main;

    protected function setUp(): void
    {
        parent::setUp();
        $this->main = app(WorkspaceManager::class)->ensureMain();
        app(ModuleManager::class)->install('rental');
    }

    /** @param  array<string, mixed>  $attributes */
    private function car(array $attributes = []): FareCar
    {
        // seo_status is not mass-assignable (only FareSeoDrafts moves it), so it is forced here.
        $car = new FareCar();
        $car->forceFill($attributes + [
            'name_en' => 'Ford Expedition', 'slug' => 'ford-expedition', 'rate_1d' => 45, 'rate_1d_enabled' => true,
            'seo_title_en' => 'Live title',
        ])->save();

        return $car;
    }

    private function editor(): User
    {
        return User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares', 'rent_fares_edit']]);
    }

    private function key(bool $mayWrite): string
    {
        [$token, $plain] = app(OfficeTokens::class)->issue('AI office', [(int) $this->main->id]);
        if ($mayWrite) {
            $token->forceFill(['may_write_fare_seo' => true])->save();
        }

        return $plain;
    }

    /** @return array<string, string> */
    private function headers(string $key): array
    {
        return ['Authorization' => 'Bearer ' . $key, 'X-Workspace' => (string) $this->main->id, 'Accept' => 'application/json'];
    }

    public function test_an_editor_asks_and_only_requested_cars_reach_the_office_without_internal_data(): void
    {
        $car = $this->car();
        $this->car(['name_en' => 'Nissan Sunny', 'slug' => 'nissan-sunny']); // not asked
        $supplier = RentalSupplier::query()->create(['company' => 'Secret Rent Co', 'phone' => '33445566']);
        FareCarSource::query()->create(['fare_car_id' => $car->id, 'supplier_id' => $supplier->id, 'their_price_per_day' => 31.5]);
        $car->vehicles()->attach(Vehicle::query()->create(['name' => 'FORD EXPEDITION', 'plate_no' => '424242', 'daily_rate' => 40])->id);

        $this->actingAs($this->editor());
        Livewire::test(FareCarForm::class, ['id' => $car->id])->set('tab', 'seo')->call('askForSeo')->assertHasNoErrors();
        $this->assertSame(FareSeoDrafts::REQUESTED, $car->refresh()->seo_status);

        $response = $this->getJson('/api/office/v1/rental/fare-seo-requests', $this->headers($this->key(false)))->assertOk();
        $this->assertSame([$car->id], array_column($response->json('data'), 'id'));
        $body = (string) $response->getContent();
        foreach (['Secret Rent Co', '33445566', '31.5', '424242'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $this->assertSame('Ford Expedition', $response->json('data.0.facts.name.en'));
    }

    public function test_a_viewer_cannot_ask_and_a_read_only_key_cannot_post_a_draft(): void
    {
        $car = $this->car(['seo_status' => 'requested']);
        $this->actingAs(User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares']]));
        Livewire::test(FareCarForm::class, ['id' => $car->id])->call('askForSeo')->assertForbidden();
        Livewire::test(FareCarForm::class, ['id' => $car->id])->call('approveSeoDraft')->assertForbidden();

        $this->postJson('/api/office/v1/rental/fare-cars/' . $car->id . '/seo-draft', ['seo_title_en' => 'X'], $this->headers($this->key(false)))->assertForbidden();
        // The read routes still refuse anything but GET, even for a key that may write drafts.
        $this->postJson('/api/office/v1/rental/fare-seo-requests', [], $this->headers($this->key(true)))->assertStatus(405);
        $this->assertNull($car->refresh()->seo_draft);
    }

    public function test_a_draft_is_kept_apart_and_only_seo_fields_are_taken(): void
    {
        $car = $this->car(['seo_status' => 'requested']);
        $key = $this->key(true);

        // Anything beyond the SEO/GEO fields is refused outright.
        $this->postJson('/api/office/v1/rental/fare-cars/' . $car->id . '/seo-draft', ['seo_title_en' => 'New', 'rate_1d' => 1], $this->headers($key))->assertStatus(422);
        $this->assertSame(45.0, $car->refresh()->rate_1d);

        $this->postJson('/api/office/v1/rental/fare-cars/' . $car->id . '/seo-draft', [
            'seo_title_en' => 'Rent a Ford Expedition in Bahrain | Wanaan',
            'seo_title_ar' => 'استأجر فورد إكسبيديشن في البحرين | وانان',
            'summary_en' => 'A seven-seat SUV for families.',
            'faq' => [['q_en' => 'Can I drive to Saudi?', 'a_en' => 'No.', 'q_ar' => 'هل يمكنني القيادة إلى السعودية؟', 'a_ar' => 'لا.']],
            'areas_served' => ['Juffair', 'Airport'],
            'slug' => 'ford-expedition-bahrain',
        ], $this->headers($key))->assertOk();

        $car->refresh();
        $this->assertSame(FareSeoDrafts::DRAFT, $car->seo_status);
        $this->assertSame('Live title', $car->seo_title_en, 'The live text is untouched until a person approves.');
        $this->assertSame('Rent a Ford Expedition in Bahrain | Wanaan', $car->seo_draft['seo_title_en']);

        // A car nobody asked about takes no draft.
        $other = $this->car(['name_en' => 'Nissan Sunny', 'slug' => 'nissan-sunny']);
        $this->postJson('/api/office/v1/rental/fare-cars/' . $other->id . '/seo-draft', ['seo_title_en' => 'X'], $this->headers($key))->assertStatus(422);
    }

    public function test_an_editor_approves_the_draft_into_the_live_fields_or_discards_it(): void
    {
        $car = $this->car(['seo_status' => 'requested']);
        app(FareSeoDrafts::class)->acceptDraft($car, ['seo_title_en' => 'Drafted title', 'slug' => 'ford-expedition-bahrain', 'areas_served' => ['Juffair']]);

        $editor = $this->editor();
        $this->actingAs($editor);
        Livewire::test(FareCarForm::class, ['id' => $car->id])->set('tab', 'seo')
            ->assertSee('Drafted title')
            ->call('approveSeoDraft')
            ->assertSet('seo_title_en', 'Drafted title');

        $car->refresh();
        $this->assertSame(['Drafted title', 'ford-expedition-bahrain', ['Juffair'], FareSeoDrafts::APPROVED, $editor->id, null],
            [$car->seo_title_en, $car->slug, $car->areas_served, $car->seo_status, $car->seo_reviewed_by, $car->seo_draft]);

        // Ask again, draft again, discard: nothing on the card changes.
        app(FareSeoDrafts::class)->request($car, $editor);
        app(FareSeoDrafts::class)->acceptDraft($car->refresh(), ['seo_title_en' => 'Second try']);
        Livewire::test(FareCarForm::class, ['id' => $car->id])->call('discardSeoDraft');
        $car->refresh();
        $this->assertSame(['Drafted title', FareSeoDrafts::NONE, null], [$car->seo_title_en, $car->seo_status, $car->seo_draft]);
    }

    public function test_a_published_car_keeps_its_address_whatever_the_draft_suggests(): void
    {
        $car = $this->car(['seo_status' => 'requested', 'active' => true]); // switched on = published
        $this->assertTrue($car->isPublished());
        app(FareSeoDrafts::class)->acceptDraft($car, ['seo_title_en' => 'T', 'slug' => 'something-else']);
        $this->assertArrayNotHasKey('slug', $car->refresh()->seo_draft);

        app(FareSeoDrafts::class)->approve($car, $this->editor());
        $this->assertSame('ford-expedition', $car->refresh()->slug);
    }

    public function test_a_missing_car_and_one_nobody_asked_about_get_the_same_answer(): void
    {
        $car = $this->car();
        $key = $this->key(true);

        $missing = $this->postJson('/api/office/v1/rental/fare-cars/999999/seo-draft', ['seo_title_en' => 'X'], $this->headers($key));
        $notAsked = $this->postJson('/api/office/v1/rental/fare-cars/' . $car->id . '/seo-draft', ['seo_title_en' => 'X'], $this->headers($key));

        $missing->assertStatus(422);
        $notAsked->assertStatus(422);
        $this->assertSame($missing->json('error'), $notAsked->json('error'));
    }

    public function test_a_draft_arriving_after_a_person_decided_is_refused_and_approve_needs_the_draft_it_showed(): void
    {
        $drafts = app(FareSeoDrafts::class);
        $car = $this->car(['seo_status' => 'requested']);
        $stale = FareCar::query()->findOrFail($car->id); // read while still "requested"

        $this->assertSame([], $drafts->acceptDraft($car, ['seo_title_en' => 'First']));
        $drafts->discard($car->refresh(), $this->editor());
        // The office's second post was built on the old status: compare-and-set refuses it.
        $this->assertSame([FareSeoDrafts::NOT_WAITING], $drafts->acceptDraft($stale, ['seo_title_en' => 'Late']));
        $this->assertNull($car->refresh()->seo_draft);

        // Approving a draft that was replaced in the meantime changes nothing.
        $drafts->request($car, $this->editor());
        $drafts->acceptDraft($car->refresh(), ['seo_title_en' => 'Seen by the editor']);
        $seen = $car->refresh();
        $this->travel(1)->minutes();
        $drafts->acceptDraft($car->refresh(), ['seo_title_en' => 'Newer draft']);
        $this->assertFalse($drafts->approve($seen, $this->editor()));
        $this->assertSame(['Live title', FareSeoDrafts::DRAFT], [$car->refresh()->seo_title_en, $car->seo_status]);
    }

    public function test_approve_and_discard_leave_an_audit_trail_with_before_and_after(): void
    {
        $drafts = app(FareSeoDrafts::class);
        $car = $this->car(['seo_status' => 'requested']);
        $drafts->acceptDraft($car, ['seo_title_en' => 'Drafted title']);
        $editor = $this->editor();

        $this->assertTrue($drafts->approve($car->refresh(), $editor));
        $log = \App\Models\ActivityLog::query()->latest('id')->firstOrFail();
        $this->assertSame($editor->id, $log->user_id);
        $this->assertStringContainsString('approved', (string) $log->description);
        $this->assertStringContainsString('seo_title_en: «Live title» → «Drafted title»', (string) $log->description);

        $drafts->request($car->refresh(), $editor);
        $drafts->acceptDraft($car->refresh(), ['summary_en' => 'Short']);
        $drafts->discard($car->refresh(), $editor);
        $this->assertStringContainsString('discarded (fields: summary_en)', (string) \App\Models\ActivityLog::query()->latest('id')->firstOrFail()->description);
    }

    public function test_asking_again_moves_the_request_forward(): void
    {
        $car = $this->car();
        $editor = $this->editor();
        app(FareSeoDrafts::class)->request($car, $editor);
        $first = $car->refresh()->seo_requested_at;

        $this->travel(2)->days();
        $this->actingAs($editor);
        Livewire::test(FareCarForm::class, ['id' => $car->id])->set('tab', 'seo')->assertSee('Ask again')->call('askForSeo');

        $this->assertTrue($car->refresh()->seo_requested_at->gt($first));
        $this->assertSame(FareSeoDrafts::REQUESTED, $car->seo_status);
    }

    // ── "Generate with Marketing Manager" on a new card and on both tabs (owner, 2026-12-22) ──

    public function test_a_new_car_is_saved_and_asked_about_in_one_press(): void
    {
        $editor = $this->editor();
        $this->actingAs($editor);

        Livewire::test(FareCarForm::class)->set('tab', 'geo')
            ->assertSee('Generate with Marketing Manager')
            ->set('name_en', 'Toyota Crown')->set('seats', '5')->set('rate_1d', '25')
            ->call('askForSeo')->assertHasNoErrors()
            ->assertRedirect(url('/app/rental/fare_car/' . FareCar::query()->sole()->id) . '?tab=geo');

        $car = FareCar::query()->sole();
        $this->assertSame('Toyota Crown', $car->name_en);
        $this->assertSame(FareSeoDrafts::REQUESTED, $car->seo_status);
        $this->assertSame($editor->id, (int) $car->seo_requested_by);

        // The office reads what was typed, although the card did not exist a moment ago.
        $facts = $this->getJson('/api/office/v1/rental/fare-seo-requests', $this->headers($this->key(false)))->assertOk()->json('data.0.facts');
        $this->assertSame('Toyota Crown', $facts['name']['en']);
        $this->assertSame(5, $facts['specs']['seats']);
        $this->assertEquals(25.0, $facts['prices']['tiers'][0]['per_day']);

        // Back on the saved card the note says what happens next.
        Livewire::test(FareCarForm::class, ['id' => $car->id])->set('tab', 'geo')
            ->assertSee('Waiting for the Marketing Manager')->assertSee('He usually answers within half an hour');
    }

    public function test_a_new_car_that_cannot_be_saved_is_neither_created_nor_asked_about(): void
    {
        $this->actingAs($this->editor());

        // No name, and the 1-day price is switched on but empty: the same checks as Save.
        Livewire::test(FareCarForm::class)->set('tab', 'seo')->call('askForSeo')
            ->assertHasErrors(['name_en', 'rate_1d'])->assertNoRedirect();

        $this->assertSame(0, FareCar::query()->count());
    }

    public function test_what_is_on_the_screen_is_saved_before_the_manager_is_asked(): void
    {
        $car = $this->car(['seats' => 5]);
        $this->actingAs($this->editor());

        Livewire::test(FareCarForm::class, ['id' => $car->id])->set('tab', 'seo')
            ->set('seats', '7')->set('insurance_included_en', 'Comprehensive insurance')
            ->call('askForSeo')->assertHasNoErrors()->assertNoRedirect();

        $this->assertSame(7, $car->refresh()->seats);
        $facts = $this->getJson('/api/office/v1/rental/fare-seo-requests', $this->headers($this->key(false)))->assertOk()->json('data.0.facts');
        $this->assertSame(7, $facts['specs']['seats'], 'He writes from what was on the screen, not from the card as it was.');
        $this->assertSame('Comprehensive insurance', $facts['insurance']['included']['en']);
    }

    public function test_the_button_is_on_the_seo_and_geo_tabs_only_and_says_what_is_still_empty(): void
    {
        $this->actingAs($this->editor());
        $new = Livewire::test(FareCarForm::class);

        foreach (['seo', 'geo'] as $tab) {
            $new->set('tab', $tab)->assertSee('Generate with Marketing Manager')
                ->assertSee('Pressing it saves this card first')
                ->assertSee('Still empty: Car & specs · Prices · Km & insurance');
        }
        foreach (['car', 'pictures', 'prices', 'km', 'extras', 'rules'] as $tab) {
            $new->set('tab', $tab)->assertDontSee('Generate with Marketing Manager');
        }

        // Each tab drops off the list as soon as it has something he can write from.
        $new->set('tab', 'seo')->set('seats', '5')->set('rate_1d', '25')
            ->assertSee('Still empty: Km & insurance')->assertDontSee('Car & specs ·');
        $new->set('km_per_day', '200')->assertDontSee('Still empty');
    }

    public function test_someone_who_may_only_look_gets_no_button(): void
    {
        $car = $this->car();
        $this->actingAs(User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares']]));

        Livewire::test(FareCarForm::class, ['id' => $car->id])->set('tab', 'seo')
            ->assertSee('SEO by the Marketing Manager')->assertDontSee('Generate with Marketing Manager')->assertDontSee('Pressing it saves this card first');
        // A new card is not theirs to open at all, so the button cannot be reached that way either.
        Livewire::test(FareCarForm::class)->assertForbidden();
    }

    public function test_editors_get_a_bell_alert_while_a_draft_waits_and_viewers_do_not(): void
    {
        $car = $this->car(['seo_status' => 'requested']);
        $editor = $this->editor();
        $viewer = User::factory()->create(['is_admin' => false, 'report_pages' => ['rent_fares']]);
        // The module's bell provider, as NotificationBellTest reads it (the bell and the phone pop-ups both come from it).
        $titles = fn (User $u): array => array_map(fn ($i) => $i->title, app(\Modules\Rental\Support\RentalNotifications::class)->for($u));

        $this->assertNotContains('SEO draft ready: Ford Expedition', $titles($editor), 'Nothing while it is only requested.');

        app(FareSeoDrafts::class)->acceptDraft($car, ['seo_title_en' => 'Drafted']);
        $this->assertContains('SEO draft ready: Ford Expedition', $titles($editor));
        $this->assertNotContains('SEO draft ready: Ford Expedition', $titles($viewer));

        app(FareSeoDrafts::class)->approve($car->refresh(), $editor);
        $this->assertNotContains('SEO draft ready: Ford Expedition', $titles($editor), 'Gone once approved.');
    }

    public function test_the_write_right_is_switched_on_per_key_from_the_command_line(): void
    {
        [$token] = app(OfficeTokens::class)->issue('AI office (office.wanaan-bh.com)', [(int) $this->main->id]);
        $this->assertFalse($token->mayWriteFareSeo());

        $this->artisan('office:key', ['action' => 'fare-seo', 'target' => 'AI office (office.wanaan-bh.com)'])->assertSuccessful();
        $this->assertTrue(OfficeToken::query()->findOrFail($token->id)->mayWriteFareSeo());

        $this->artisan('office:key', ['action' => 'fare-seo', 'target' => (string) $token->id, '--off' => true])->assertSuccessful();
        $this->assertFalse(OfficeToken::query()->findOrFail($token->id)->mayWriteFareSeo());
    }
}
