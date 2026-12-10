<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Calendar\EventWindow;
use App\Erp\Modules\ModuleManager;
use App\Erp\Office\OfficeTokens;
use App\Erp\Settings\Setting;
use App\Erp\Tenancy\WorkspaceManager;
use App\Http\Controllers\Api\Office\OfficeAdCalendarController;
use App\Http\Middleware\OfficeApi;
use App\Livewire\Pages\AdCalendar;
use App\Models\ActivityLog;
use App\Models\CalendarEvent;
use App\Models\OfficeToken;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The ad calendar through the AI office's door (owner, 2026-12-10): the
 * Marketing Manager reads it, adds selling windows, and edits only the ones
 * the office added. It never deletes, never touches the owner's events, never
 * makes a closure, never changes the rules — and every other office route
 * stays read-only.
 */
final class OfficeAdCalendarTest extends TestCase
{
    use DatabaseMigrations;

    private const URL = '/api/office/v1/ads-calendar';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        foreach (glob(storage_path('app/workspaces') . '/*.sqlite') ?: [] as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function main(): Workspace
    {
        return app(WorkspaceManager::class)->ensureMain();
    }

    /**
     * @param  list<Workspace>  $workspaces
     * @param  list<string>  $rights  columns switched on for the key
     */
    private function key(array $workspaces, array $rights = ['may_write_ad_calendar']): string
    {
        [$token, $plain] = app(OfficeTokens::class)->issue('AI office', array_map(static fn (Workspace $w): int => (int) $w->id, $workspaces));
        if ($rights !== []) {
            $token->forceFill(array_fill_keys($rights, true))->save();
        }

        return $plain;
    }

    /** @return array<string, string> */
    private function headers(string $key, Workspace $workspace): array
    {
        return ['Authorization' => 'Bearer ' . $key, 'X-Workspace' => (string) $workspace->id, 'Accept' => 'application/json'];
    }

    /** @param  array<string, mixed>  $attributes */
    private function ownerEvent(array $attributes = []): CalendarEvent
    {
        return CalendarEvent::query()->create($attributes + [
            'name' => 'F1 weekend', 'start_date' => '2027-04-09', 'end_date' => '2027-04-11', 'recurs' => false,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function officeEvent(array $attributes = []): CalendarEvent
    {
        $event = new CalendarEvent($attributes + [
            'name' => 'Spring break', 'start_date' => '2027-03-20', 'end_date' => '2027-03-27', 'recurs' => true,
        ]);
        $event->forceFill(['by_office' => true])->save();

        return $event;
    }

    // ── Reading ─────────────────────────────────────────────────────

    public function test_the_calendar_is_read_with_rules_plan_a_light_summary_and_the_events(): void
    {
        $main = $this->main();
        $owner = $this->ownerEvent(['notes' => 'Circuit side']);
        $mine = $this->officeEvent();
        // A key with no write right at all still reads.
        $key = $this->key([$main], []);

        $response = $this->getJson(self::URL, $this->headers($key, $main))->assertOk()
            ->assertJsonPath('today', '2026-12-10')
            ->assertJsonPath('markets', ['BH', 'SA'])
            ->assertJsonPath('leadDays.rental', 14)
            ->assertJsonCount(12, 'heatmap.months')
            ->assertJsonCount(2, 'events')
            ->assertJsonPath('events.0.id', $mine->id)
            ->assertJsonPath('events.0.by_office', true)
            ->assertJsonPath('events.0.recurs', true)
            ->assertJsonPath('events.1.id', $owner->id)
            ->assertJsonPath('events.1.name', 'F1 weekend')
            ->assertJsonPath('events.1.start', '2027-04-09')
            ->assertJsonPath('events.1.end', '2027-04-11')
            ->assertJsonPath('events.1.kind', EventWindow::KIND_CUSTOM)
            ->assertJsonPath('events.1.notes', 'Circuit side')
            ->assertJsonPath('events.1.by_office', false)
            ->assertJsonStructure(['plan', 'unnamed', 'sources', 'heatmap' => ['from', 'to', 'firstRecord', 'baseline', 'total', 'bySource', 'bestMonth', 'worstMonth']]);

        // Light: a month is its key, label and total, with no day-by-day cells.
        $this->assertSame(['key', 'label', 'total'], array_keys($response->json('heatmap.months.0')));

        // The office's recurring window is in the plan ahead (20 March is inside 120 days).
        $this->assertContains('custom:' . $mine->id, array_column($response->json('plan'), 'key'));
    }

    public function test_a_business_database_is_read_and_written_and_never_main(): void
    {
        $main = $this->main();
        $owner = User::factory()->create(['email' => 'owner@erp.test', 'is_admin' => true, 'is_super_admin' => true]);
        $manager = app(WorkspaceManager::class);
        $business = $manager->provision('Wanaan', $owner, []);
        $other = $manager->provision('Cafe', $owner, []);

        $this->ownerEvent(['name' => 'Main only']);
        $manager->withTenant((string) $business->databasePath(), function (): void {
            $this->ownerEvent(['name' => 'Wanaan only']);
        });

        $key = $this->key([$main, $business]);

        $this->getJson(self::URL, $this->headers($key, $business))->assertOk()
            ->assertJsonCount(1, 'events')
            ->assertJsonPath('events.0.name', 'Wanaan only');

        $created = $this->postJson(self::URL . '/events', ['name' => 'Eid offers', 'start' => '2027-03-01', 'end' => '2027-03-05'], $this->headers($key, $business))
            ->assertCreated()->json('data.id');

        // It landed in the business, not in Main; Main is the default again and writable.
        $this->assertSame(Workspace::$landlordConnection, DB::getDefaultConnection());
        $this->assertSame(['Main only'], CalendarEvent::query()->pluck('name')->all());
        $manager->withTenant((string) $business->databasePath(), function () use ($created): void {
            $this->assertSame(['Wanaan only', 'Eid offers'], CalendarEvent::query()->orderBy('id')->pluck('name')->all());
            $this->assertTrue(CalendarEvent::query()->findOrFail($created)->isByOffice());
        });

        // The same id through Main is Main's own (owner) event: refused, unchanged.
        $this->assertFalse(CalendarEvent::query()->whereKey($created)->where('by_office', true)->exists());

        // A workspace the key does not list is closed to reads and writes alike.
        $this->getJson(self::URL, $this->headers($key, $other))->assertForbidden();
        $this->postJson(self::URL . '/events', ['name' => 'X', 'start' => '2027-03-01', 'end' => '2027-03-05'], $this->headers($key, $other))->assertForbidden();
        $this->postJson(self::URL . '/events', ['name' => 'X', 'start' => '2027-03-01', 'end' => '2027-03-05'], ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'])->assertForbidden();
        $manager->withTenant((string) $other->databasePath(), function (): void {
            $this->assertSame(0, CalendarEvent::query()->count());
        });
    }

    // ── Who may write ───────────────────────────────────────────────

    public function test_a_key_without_the_right_cannot_add_or_edit(): void
    {
        $main = $this->main();
        $mine = $this->officeEvent();

        // No right, and the OTHER write right: neither opens the calendar.
        foreach ([[], ['may_write_fare_seo']] as $rights) {
            $key = $this->key([$main], $rights);

            $this->postJson(self::URL . '/events', ['name' => 'Eid offers', 'start' => '2027-03-01', 'end' => '2027-03-05'], $this->headers($key, $main))
                ->assertForbidden()->assertJsonPath('error', 'This key may not add or edit ad-calendar events (office:key ad-calendar switches it on).');
            $this->patchJson(self::URL . '/events/' . $mine->id, ['name' => 'Changed'], $this->headers($key, $main))->assertForbidden();
        }

        $this->assertSame(['Spring break'], CalendarEvent::query()->pluck('name')->all());

        // Without any key at all, and with a revoked one: 401.
        $this->postJson(self::URL . '/events', ['name' => 'X', 'start' => '2027-03-01', 'end' => '2027-03-05'], ['X-Workspace' => (string) $main->id])->assertUnauthorized();
        $revoked = $this->key([$main]);
        OfficeToken::query()->orderByDesc('id')->firstOrFail()->forceFill(['revoked_at' => now()])->save();
        $this->postJson(self::URL . '/events', ['name' => 'X', 'start' => '2027-03-01', 'end' => '2027-03-05'], $this->headers($revoked, $main))->assertUnauthorized();
        $this->assertSame(1, CalendarEvent::query()->count());
    }

    public function test_the_ad_calendar_right_does_not_open_the_other_write(): void
    {
        $main = $this->main();
        $key = $this->key([$main]);

        $this->postJson('/api/office/v1/rental/fare-cars/1/seo-draft', ['seo_title_en' => 'X'], $this->headers($key, $main))->assertForbidden();
    }

    public function test_the_right_is_switched_on_and_off_from_the_command_line(): void
    {
        $main = $this->main();
        [$token] = app(OfficeTokens::class)->issue('AI office', [(int) $main->id]);
        $this->assertFalse($token->mayWriteAdCalendar());

        $this->artisan('office:key', ['action' => 'ad-calendar', 'target' => 'AI office'])->assertSuccessful();
        $this->assertTrue($token->refresh()->mayWriteAdCalendar());
        $this->assertFalse($token->mayWriteFareSeo());
        $this->artisan('office:key', ['action' => 'list'])->expectsOutputToContain('Ad calendar')->assertSuccessful();

        $this->artisan('office:key', ['action' => 'ad-calendar', 'target' => (string) $token->id, '--off' => true])->assertSuccessful();
        $this->assertFalse($token->refresh()->mayWriteAdCalendar());

        $this->artisan('office:key', ['action' => 'ad-calendar', 'target' => '999'])->assertFailed();

        // A revoked key holds no right, whatever its column says.
        $token->forceFill(['may_write_ad_calendar' => true, 'revoked_at' => now()])->save();
        $this->assertFalse($token->mayWriteAdCalendar());
    }

    // ── Adding ──────────────────────────────────────────────────────

    public function test_an_event_is_added_marked_as_the_offices_and_logged(): void
    {
        $main = $this->main();
        $key = $this->key([$main]);

        $id = $this->postJson(self::URL . '/events', [
            'name' => '  School holidays  ', 'start' => '2027-06-15', 'end' => '2027-08-31', 'recurs' => false, 'notes' => ' Families travel ',
            // None of these is taken from the request.
            'by_office' => false, 'id' => 999, 'created_at' => '2000-01-01 00:00:00', 'kind' => 'custom',
        ], $this->headers($key, $main))
            ->assertCreated()
            ->assertJsonPath('data.name', 'School holidays')
            ->assertJsonPath('data.start', '2027-06-15')
            ->assertJsonPath('data.end', '2027-08-31')
            ->assertJsonPath('data.kind', EventWindow::KIND_CUSTOM)
            ->assertJsonPath('data.recurs', false)
            ->assertJsonPath('data.notes', 'Families travel')
            ->assertJsonPath('data.by_office', true)
            ->json('data.id');

        $this->assertNotSame(999, $id);
        $event = CalendarEvent::query()->findOrFail($id);
        $this->assertTrue($event->isByOffice());
        $this->assertSame(EventWindow::KIND_CUSTOM, $event->kind);
        $this->assertSame('2026', $event->getAttribute('created_at')->format('Y'));

        $log = ActivityLog::query()->where('action', 'created')->firstOrFail();
        $this->assertSame($id, (int) $log->subject_id);
        $this->assertNull($log->user_id);
        $this->assertStringContainsString('added by the AI office', (string) $log->description);
        $this->assertStringContainsString('School holidays', (string) $log->description);

        // recurs is yearly unless said otherwise, as on the page.
        $this->postJson(self::URL . '/events', ['name' => 'National day offers', 'start' => '2027-12-14', 'end' => '2027-12-17'], $this->headers($key, $main))
            ->assertCreated()->assertJsonPath('data.recurs', true)->assertJsonPath('data.notes', null);

        // The lock is back for the read that follows a write.
        Route::middleware(OfficeApi::class)->get('/api/office/v1/_test-write', static function (): array {
            try {
                DB::table('calendar_events')->insert(['name' => 'x', 'start_date' => '2027-01-01', 'end_date' => '2027-01-01']);

                return ['wrote' => true];
            } catch (\Throwable) {
                return ['wrote' => false];
            }
        });
        $this->getJson('/api/office/v1/_test-write', $this->headers($key, $main))->assertOk()->assertJsonPath('wrote', false);
        $this->assertSame(2, CalendarEvent::query()->count());
    }

    public function test_a_closure_or_any_other_kind_is_refused_for_the_owner_alone(): void
    {
        $main = $this->main();
        $key = $this->key([$main]);
        $mine = $this->officeEvent();

        foreach ([EventWindow::KIND_CLOSED, EventWindow::KIND_ISLAMIC, 'anything', null, ['custom']] as $kind) {
            $this->postJson(self::URL . '/events', ['name' => 'Renovation', 'start' => '2027-02-01', 'end' => '2027-02-10', 'kind' => $kind], $this->headers($key, $main))
                ->assertStatus(422)
                ->assertJsonPath('error', 'The office may only add selling windows (kind "custom"). Closures and every other kind are for the owner alone: ask the owner.');

            // Nor can an event the office added be turned into one.
            $this->patchJson(self::URL . '/events/' . $mine->id, ['kind' => $kind], $this->headers($key, $main))->assertStatus(422);
            $this->patchJson(self::URL . '/events/' . $mine->id, ['name' => 'Renovation', 'kind' => $kind], $this->headers($key, $main))->assertStatus(422);
        }

        $this->assertSame(1, CalendarEvent::query()->count());
        $this->assertSame(EventWindow::KIND_CUSTOM, $mine->refresh()->kind);
        $this->assertSame('Spring break', $mine->name);
    }

    public function test_what_is_sent_is_checked_like_on_the_page(): void
    {
        $main = $this->main();
        $key = $this->key([$main]);
        $good = ['name' => 'Eid offers', 'start' => '2027-03-01', 'end' => '2027-03-05'];

        $bad = [
            ['name' => ''],
            ['name' => '   '],
            ['name' => str_repeat('a', 121)],
            ['name' => ['x']],
            ['name' => "Eid offers\nSecond line"],
            ['start' => null],
            ['start' => 'tomorrow'],
            ['start' => '2027-02-30'],
            ['start' => '01/03/2027'],
            ['end' => '2027-02-28'],
            ['end' => '2029-03-01'],
            ['start' => '1999-12-31', 'end' => '1999-12-31'],
            ['start' => '2100-01-01', 'end' => '2100-01-02'],
            ['notes' => str_repeat('n', 256)],
            ['notes' => ['x']],
            ['recurs' => 'sometimes'],
        ];
        foreach ($bad as $change) {
            $response = $this->postJson(self::URL . '/events', $change + $good, $this->headers($key, $main));
            $response->assertStatus(422);
            $this->assertNotSame('', (string) $response->json('error'), json_encode($change) ?: '');
        }

        // Not JSON at all, and nothing at all.
        $this->call('POST', self::URL . '/events', [], [], [], $this->transformHeadersToServerVars($this->headers($key, $main) + ['Content-Type' => 'application/json']), 'not json')->assertStatus(422);
        $this->postJson(self::URL . '/events', [], $this->headers($key, $main))->assertStatus(422);

        $this->assertSame(0, CalendarEvent::query()->count());
    }

    public function test_the_office_cannot_fill_the_calendar(): void
    {
        $main = $this->main();
        $key = $this->key([$main]);

        for ($i = 0; $i < OfficeAdCalendarController::MAX_OFFICE_EVENTS; $i++) {
            $this->officeEvent(['name' => 'Window ' . $i]);
        }

        $this->postJson(self::URL . '/events', ['name' => 'One more', 'start' => '2027-03-01', 'end' => '2027-03-05'], $this->headers($key, $main))->assertStatus(422);
        $this->assertSame(OfficeAdCalendarController::MAX_OFFICE_EVENTS, CalendarEvent::query()->count());
    }

    // ── Editing ─────────────────────────────────────────────────────

    public function test_an_event_the_owner_made_cannot_be_edited(): void
    {
        $main = $this->main();
        $key = $this->key([$main]);
        $owner = $this->ownerEvent();
        $closure = $this->ownerEvent(['name' => 'Renovation', 'kind' => EventWindow::KIND_CLOSED]);

        foreach ([$owner, $closure] as $event) {
            $this->patchJson(self::URL . '/events/' . $event->id, ['name' => 'Taken over', 'start' => '2027-01-01', 'end' => '2027-01-02', 'by_office' => true], $this->headers($key, $main))
                ->assertForbidden()
                ->assertJsonPath('error', 'This event was added by the owner, so the office may not change it. The office edits only the events it added itself: ask the owner.');
        }

        $this->assertSame('F1 weekend', $owner->refresh()->name);
        $this->assertSame('2027-04-09', $owner->start_date->toDateString());
        $this->assertFalse($owner->isByOffice());
        $this->assertSame('Renovation', $closure->refresh()->name);

        // An office event the owner turned into a closure on the page is the owner's from then on.
        $taken = $this->officeEvent(['name' => 'Eid break', 'kind' => EventWindow::KIND_CLOSED]);
        $this->patchJson(self::URL . '/events/' . $taken->id, ['start' => '2027-01-01', 'end' => '2027-12-31'], $this->headers($key, $main))
            ->assertForbidden()
            ->assertJsonPath('error', 'The owner changed this event into a closure, so the office may no longer change it: ask the owner.');
        $this->assertSame('2027-03-20', $taken->refresh()->start_date->toDateString());

        $this->assertSame(0, ActivityLog::query()->count());
    }

    public function test_the_office_edits_its_own_event_and_only_what_it_sends(): void
    {
        $main = $this->main();
        $key = $this->key([$main]);
        $mine = $this->officeEvent(['notes' => 'First guess']);

        $this->patchJson(self::URL . '/events/' . $mine->id, ['end' => '2027-03-30'], $this->headers($key, $main))
            ->assertOk()
            ->assertJsonPath('data.id', $mine->id)
            ->assertJsonPath('data.name', 'Spring break')
            ->assertJsonPath('data.start', '2027-03-20')
            ->assertJsonPath('data.end', '2027-03-30')
            ->assertJsonPath('data.recurs', true)
            ->assertJsonPath('data.notes', 'First guess')
            ->assertJsonPath('data.by_office', true);

        // The office's mark cannot be taken off (or anything else slipped in) by an edit.
        $this->patchJson(self::URL . '/events/' . $mine->id, ['name' => 'Spring holidays', 'recurs' => false, 'notes' => null, 'by_office' => false, 'kind' => 'custom'], $this->headers($key, $main))
            ->assertOk()
            ->assertJsonPath('data.name', 'Spring holidays')
            ->assertJsonPath('data.recurs', false)
            ->assertJsonPath('data.notes', null)
            ->assertJsonPath('data.by_office', true);

        $mine->refresh();
        $this->assertTrue($mine->isByOffice());
        $this->assertSame(EventWindow::KIND_CUSTOM, $mine->kind);

        $log = ActivityLog::query()->where('action', 'updated')->orderByDesc('id')->firstOrFail();
        $this->assertStringContainsString('edited by the AI office', (string) $log->description);
        $this->assertStringContainsString('Spring break', (string) $log->description);
        $this->assertStringContainsString('Spring holidays', (string) $log->description);

        // The whole event is checked again: an end before the start it already has.
        $this->patchJson(self::URL . '/events/' . $mine->id, ['end' => '2027-03-01'], $this->headers($key, $main))->assertStatus(422);
        $this->patchJson(self::URL . '/events/' . $mine->id, ['name' => ''], $this->headers($key, $main))->assertStatus(422);
        $this->patchJson(self::URL . '/events/' . $mine->id, [], $this->headers($key, $main))->assertStatus(422);
        $this->patchJson(self::URL . '/events/' . $mine->id, ['by_office' => false], $this->headers($key, $main))->assertStatus(422);
        $this->assertSame('2027-03-30', $mine->refresh()->end_date->toDateString());
    }

    public function test_an_event_that_does_not_exist_is_not_found(): void
    {
        $main = $this->main();
        $key = $this->key([$main]);

        $this->patchJson(self::URL . '/events/999999', ['name' => 'X'], $this->headers($key, $main))->assertNotFound()
            ->assertJsonPath('error', 'There is no ad-calendar event with that id in this workspace.');
        $this->patchJson(self::URL . '/events/abc', ['name' => 'X'], $this->headers($key, $main))->assertNotFound();
        $this->patchJson(self::URL . '/events/1%20OR%201=1', ['name' => 'X'], $this->headers($key, $main))->assertNotFound();
    }

    // ── What it can never do ────────────────────────────────────────

    public function test_nothing_can_be_deleted(): void
    {
        $main = $this->main();
        $key = $this->key([$main]);
        $owner = $this->ownerEvent();
        $mine = $this->officeEvent();

        foreach ([$owner, $mine] as $event) {
            $this->deleteJson(self::URL . '/events/' . $event->id, [], $this->headers($key, $main))->assertStatus(405);
            // Nor by dressing a POST up as a DELETE.
            $this->postJson(self::URL . '/events/' . $event->id, ['_method' => 'DELETE'], $this->headers($key, $main))->assertStatus(405);
            $this->postJson(self::URL . '/events/' . $event->id, [], $this->headers($key, $main) + ['X-HTTP-Method-Override' => 'DELETE'])->assertStatus(405);
        }
        $this->deleteJson(self::URL . '/events', [], $this->headers($key, $main))->assertStatus(405);
        $this->deleteJson(self::URL, [], $this->headers($key, $main))->assertStatus(405);

        // PUT is not an edit either.
        $this->putJson(self::URL . '/events/' . $mine->id, ['name' => 'X'], $this->headers($key, $main))->assertStatus(405);

        $this->assertSame(2, CalendarEvent::query()->count());
        $this->assertSame('Spring break', $mine->refresh()->name);
    }

    public function test_a_write_group_route_answers_only_its_own_methods(): void
    {
        $main = $this->main();
        $key = $this->key([$main]);
        $mine = $this->officeEvent();

        // Even if someone later adds a DELETE route to the write group by
        // mistake, the door itself refuses the method.
        Route::middleware(OfficeApi::class . ':' . OfficeApi::WRITE_AD_CALENDAR)->delete('/api/office/v1/_test-delete/{id}', static function (string $id): array {
            CalendarEvent::query()->whereKey((int) $id)->delete();

            return ['deleted' => true];
        });
        // And a write mode nobody defined opens nothing.
        Route::middleware(OfficeApi::class . ':everything')->post('/api/office/v1/_test-unknown', static function (): array {
            CalendarEvent::query()->delete();

            return ['deleted' => true];
        });

        $this->deleteJson('/api/office/v1/_test-delete/' . $mine->id, [], $this->headers($key, $main))->assertStatus(405);
        $this->postJson('/api/office/v1/_test-unknown', [], $this->headers($key, $main))->assertStatus(500);
        $this->assertSame(1, CalendarEvent::query()->count());
    }

    public function test_the_rules_and_every_other_route_stay_read_only(): void
    {
        $main = $this->main();
        $key = $this->key([$main]);
        Setting::set('adcal.lead_days.rental', 21);

        // The read route does not take writes, and no route changes the rules.
        $this->postJson(self::URL, ['leadDays' => ['rental' => 1], 'markets' => ['KW']], $this->headers($key, $main))->assertStatus(405);
        $this->patchJson(self::URL, ['leadDays' => ['rental' => 1]], $this->headers($key, $main))->assertStatus(405);
        $this->postJson(self::URL . '/events', ['name' => 'Eid offers', 'start' => '2027-03-01', 'end' => '2027-03-05', 'leadDays' => ['rental' => 1], 'markets' => ['KW']], $this->headers($key, $main))->assertCreated();
        $this->getJson(self::URL, $this->headers($key, $main))->assertOk()
            ->assertJsonPath('leadDays.rental', 21)
            ->assertJsonPath('markets', ['BH', 'SA']);

        // Holding the calendar right changes nothing about the rest of the door.
        $this->postJson('/api/office/v1/staff', [], $this->headers($key, $main))->assertStatus(405);
        $this->patchJson('/api/office/v1/staff', [], $this->headers($key, $main))->assertStatus(405);
        $this->deleteJson('/api/office/v1/activity', [], $this->headers($key, $main))->assertStatus(405);

        // And a read endpoint with a bug in it still cannot write, with this key too.
        Route::middleware(OfficeApi::class)->get('/api/office/v1/_test-write', static function (): array {
            try {
                CalendarEvent::query()->delete();

                return ['wrote' => true];
            } catch (\Throwable) {
                return ['wrote' => false];
            }
        });
        $this->getJson('/api/office/v1/_test-write', $this->headers($key, $main))->assertOk()->assertJsonPath('wrote', false);
        $this->assertSame(1, CalendarEvent::query()->count());
    }

    // ── The owner's page ────────────────────────────────────────────

    public function test_the_page_marks_the_offices_events_and_the_admin_still_edits_and_removes_them(): void
    {
        $this->main();
        // The page shows its lists only where there are sales to read.
        app(ModuleManager::class)->install('rental');
        $this->ownerEvent();
        $mine = $this->officeEvent();
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        $page = Livewire::test(AdCalendar::class)->assertSeeHtml('Added by AI office');
        $this->assertSame(1, substr_count($page->html(), 'Added by AI office'));

        // An edit on the page keeps the mark; the page cannot set it on a new event.
        $page->call('openEvent', $mine->id)->set('eventName', 'Spring break (checked)')->call('saveEvent')->assertHasNoErrors();
        $this->assertSame('Spring break (checked)', $mine->refresh()->name);
        $this->assertTrue($mine->isByOffice());

        $page->call('openEvent')->set('eventName', 'Wedding season')->set('eventStart', '2027-10-01')->set('eventEnd', '2027-10-31')->call('saveEvent')->assertHasNoErrors();
        $this->assertFalse(CalendarEvent::query()->where('name', 'Wedding season')->firstOrFail()->isByOffice());

        $page->call('deleteEvent', $mine->id);
        $this->assertNull(CalendarEvent::query()->find($mine->id));
    }
}
