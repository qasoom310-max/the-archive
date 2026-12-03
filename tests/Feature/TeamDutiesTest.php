<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\CompanyTimezone;
use App\Erp\Settings\SettingManager;
use App\Erp\Team\DutyCatalog;
use App\Erp\Team\TeamBell;
use App\Erp\Team\TeamRun;
use App\Erp\Team\TeamTasks;
use App\Livewire\Team\MyTasks;
use App\Livewire\Team\TeamPage;
use App\Models\AbdullahMessage;
use App\Models\Team\TeamDuty;
use App\Models\Team\TeamDutyDay;
use App\Models\Team\TeamDutyItem;
use App\Models\Team\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoReceipt;
use Tests\TestCase;

final class TeamDutiesTest extends TestCase
{
    use DatabaseMigrations;

    private string $timezone = 'UTC';

    private User $owner;

    private User $prej;

    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();
        app(SettingManager::class)->flush();
        app(ModuleManager::class)->install('limousine');
        $this->timezone = CompanyTimezone::current();
        app(SettingManager::class)->set('company.timezone', 'Asia/Bahrain');
        CompanyTimezone::apply();
        // Thursday 3 Dec 2026, 08:00 in Bahrain.
        Carbon::setTestNow(Carbon::parse('2026-12-03 08:00:00', 'Asia/Bahrain'));

        $this->owner = User::factory()->create(['name' => 'Owner', 'is_admin' => true, 'is_super_admin' => true]);
        $this->prej = User::factory()->create(['name' => 'Prej Accounts', 'is_admin' => true]);
        $this->ali = User::factory()->create(['name' => 'Ali Ops', 'is_admin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CompanyTimezone::restore($this->timezone);
        parent::tearDown();
    }

    private function receipt(): LimoReceipt
    {
        $customer = LimoCustomer::query()->create(['name' => 'Demo Co', 'type' => 'company']);

        return LimoReceipt::query()->create(['customer_id' => $customer->id, 'date' => now(), 'amount' => 20, 'method' => 'cash']);
    }

    /** Prej owns "confirm payments", closes at 18:00, Ali is her lead; checks are on. */
    private function team(): void
    {
        $this->actingAs($this->owner);
        Livewire::test(TeamPage::class)->call('switchOn', true);
        $member = TeamMember::query()->create(['user_id' => $this->prej->id, 'lead_user_id' => $this->ali->id, 'closing_time' => '18:00']);
        TeamDuty::query()->create(['user_id' => $member->user_id, 'duty_key' => 'limo.receipts_confirm']);
    }

    private function at(string $time): Carbon
    {
        $now = Carbon::parse('2026-12-03 ' . $time . ':00', 'Asia/Bahrain')->setTimezone(config('app.timezone'));
        Carbon::setTestNow($now);

        return $now;
    }

    public function test_the_team_page_is_for_the_owner_only(): void
    {
        $this->actingAs($this->owner)->get('/app/settings/team')->assertOk()->assertSee('Duty checks are off');

        $this->actingAs($this->prej)->get('/app/settings/team')->assertForbidden();
        $this->actingAs($this->prej)->get('/app/settings')->assertDontSee('/app/settings/team');
        $member = TeamMember::query()->create(['user_id' => $this->prej->id]);
        Livewire::actingAs($this->prej)->test(TeamPage::class)->assertForbidden();
        $this->assertSame(0, TeamDuty::query()->count());
        $this->assertTrue($member->active);
    }

    public function test_the_owner_adds_a_person_gives_duties_a_lead_and_a_closing_time(): void
    {
        $this->actingAs($this->owner);
        $page = Livewire::test(TeamPage::class)
            ->set('newMember', (string) $this->prej->id)->call('addMember');
        $member = TeamMember::query()->where('user_id', $this->prej->id)->firstOrFail();

        $page->call('toggleDuty', $member->id, 'limo.receipts_confirm')
            ->call('toggleDuty', $member->id, 'not.a.duty')
            ->call('setLead', $member->id, (string) $this->ali->id)
            ->call('setClosing', $member->id, '17:30')
            ->call('setClosing', $member->id, 'late')
            ->assertSeeHtml('data-team-member="' . $this->prej->id . '"');

        $member->refresh();
        $this->assertSame($this->ali->id, $member->lead_user_id);
        $this->assertSame('17:30', $member->closing_time);
        $this->assertSame(['limo.receipts_confirm'], TeamDuty::query()->where('user_id', $this->prej->id)->pluck('duty_key')->all());

        $page->call('toggleDuty', $member->id, 'limo.receipts_confirm');
        $this->assertSame(0, TeamDuty::query()->count());
    }

    public function test_my_tasks_lists_only_my_open_work_and_it_goes_away_when_done(): void
    {
        $this->team();
        $receipt = $this->receipt();

        Livewire::actingAs($this->prej)->test(MyTasks::class)
            ->assertSeeHtml('data-my-tasks')
            ->assertSee('Confirm the payment received: ' . $receipt->reference)
            ->assertSeeHtml('href="/app/limousine/receipt/' . $receipt->id . '"');

        // Ali owns no duty: he never sees Prej's list.
        Livewire::actingAs($this->ali)->test(MyTasks::class)
            ->assertSee('No duties are given to you yet.')
            ->assertDontSee((string) $receipt->reference);

        $receipt->forceFill(['confirmed_at' => now()])->save();
        Livewire::actingAs($this->prej)->test(MyTasks::class)->assertSeeHtml('data-all-done');
    }

    public function test_work_from_before_the_checks_were_switched_on_is_not_chased(): void
    {
        $old = $this->receipt();
        $old->forceFill(['created_at' => now()->subDays(5)])->save();
        $this->team();

        $this->assertSame([], app(TeamTasks::class)->for($this->prej));
    }

    public function test_a_duty_whose_app_is_missing_finds_nothing(): void
    {
        \Illuminate\Support\Facades\Schema::dropIfExists('rental_orders');
        $catalog = app(DutyCatalog::class);
        $this->assertFalse($catalog->available('rental.returns_due'));
        $this->assertSame([], $catalog->items('rental.returns_due', now()));
    }

    public function test_the_person_then_the_lead_then_the_owner_are_told_once_each(): void
    {
        $this->team();
        $receipt = $this->receipt();
        $run = app(TeamRun::class);

        // Morning: the work is noted, nobody is told yet.
        $this->assertSame(1, $run->run()['seen']);
        $this->assertSame(0, AbdullahMessage::query()->count());
        $this->assertCount(1, TeamBell::for($this->prej));

        // 16:00, two hours before her closing: Prej gets her numbered list, once.
        $this->at('16:05');
        $this->assertSame(1, $run->run()['people']);
        $message = AbdullahMessage::query()->where('user_id', $this->prej->id)->where('kind', 'duties')->sole();
        $this->assertSame('/app/limousine/receipt/' . $receipt->id, $message->facts['tasks'][0]['url']);
        $this->assertStringContainsString('18:00', (string) $message->body);
        $this->at('17:30');
        $this->assertSame(0, $run->run()['people']);

        // 19:00, an hour after closing: Ali, her lead, is told, once.
        $this->at('19:05');
        $this->assertSame(1, $run->run()['leads']);
        $lead = AbdullahMessage::query()->where('user_id', $this->ali->id)->where('kind', 'duties_lead')->sole();
        // Abdullah speaks Arabic unless the person chose another language.
        $this->assertSame('Prej Accounts: أكّد الدفعة المستلمة: ' . $receipt->reference, $lead->facts['tasks'][0]['label']);
        $this->at('19:30');
        $this->assertSame(0, $run->run()['leads']);

        // 21:00: the owner's end-of-day list, once, and the day is written down.
        $this->at('21:10');
        $this->assertTrue($run->run()['owner']);
        $this->assertSame(1, AbdullahMessage::query()->where('user_id', $this->owner->id)->where('kind', 'duties_owner')->count());
        $this->at('22:00');
        $this->assertFalse($run->run()['owner']);
        $day = TeamDutyDay::query()->where('user_id', $this->prej->id)->sole();
        $this->assertSame(1, $day->open_at_close);
        $this->assertSame(0, $day->done_on_time);
    }

    public function test_work_done_before_closing_needs_no_reminder_and_counts_on_time(): void
    {
        $this->team();
        $receipt = $this->receipt();
        $run = app(TeamRun::class);
        $run->run();

        $this->at('12:00');
        $receipt->forceFill(['confirmed_at' => now()])->save();
        $run->run();
        $this->assertNotNull(TeamDutyItem::query()->sole()->resolved_at);
        $this->assertSame([], TeamBell::for($this->prej));

        $this->at('21:05');
        $run->run();
        $this->assertSame(0, AbdullahMessage::query()->count());
        $this->assertSame(1, TeamDutyDay::query()->where('user_id', $this->prej->id)->sole()->done_on_time);
    }

    public function test_a_missed_tick_catches_up_and_nothing_runs_while_switched_off(): void
    {
        $run = app(TeamRun::class);
        $this->assertSame(0, $run->run()['seen']);

        $this->team();
        $this->receipt();
        // The cron was down all afternoon: the first run after 16:00 still reminds.
        $this->at('17:45');
        $this->assertSame(1, $run->run()['people']);
    }

    public function test_sunday_morning_the_owner_gets_each_persons_weekly_score_with_the_trend(): void
    {
        $this->team();
        TeamDutyDay::query()->create(['date' => '2026-11-25', 'user_id' => $this->prej->id, 'done_on_time' => 1, 'done_late' => 1, 'open_at_close' => 0]);
        TeamDutyDay::query()->create(['date' => '2026-12-03', 'user_id' => $this->prej->id, 'done_on_time' => 3, 'done_late' => 0, 'open_at_close' => 1]);
        // Saturday, the last day of the week, counts too.
        TeamDutyDay::query()->create(['date' => '2026-12-05', 'user_id' => $this->prej->id, 'done_on_time' => 3, 'done_late' => 0, 'open_at_close' => 1]);

        Carbon::setTestNow(Carbon::parse('2026-12-06 09:00:00', 'Asia/Bahrain')->setTimezone(config('app.timezone')));
        $run = app(TeamRun::class);
        $this->assertTrue($run->run()['week']);
        $this->assertFalse($run->run()['week']);

        $week = AbdullahMessage::query()->where('user_id', $this->owner->id)->where('kind', 'duties_week')->sole();
        $this->assertStringContainsString('Prej Accounts: 75% ↑', (string) $week->body); // 6 on time of 8
        $this->assertNull(TeamRun::score($this->ali->id, now()->subDays(7), now()));
    }

    public function test_work_finished_late_in_the_evening_still_counts_on_its_day(): void
    {
        $this->team();
        $receipt = $this->receipt();
        $run = app(TeamRun::class);
        $run->run();
        $this->at('21:05');
        $run->run();

        $this->at('22:30');
        $receipt->forceFill(['confirmed_at' => now()])->save();
        $run->run();
        // The next morning the day is final: done, late, and no longer open at close.
        Carbon::setTestNow(Carbon::parse('2026-12-04 08:00:00', 'Asia/Bahrain'));
        $run->run();
        $day = TeamDutyDay::query()->where('date', '2026-12-03')->where('user_id', $this->prej->id)->sole();
        $this->assertSame([0, 1, 0], [$day->done_on_time, $day->done_late, $day->open_at_close]);
    }

    public function test_a_missed_end_of_day_is_sent_the_next_morning(): void
    {
        $this->team();
        $this->receipt();
        app(SettingManager::class)->set(TeamRun::OWNER_TIME, '23:55');
        app(SettingManager::class)->set('team.day_sent', '2026-12-02');
        $run = app(TeamRun::class);
        $run->run();
        $this->at('19:05');
        $run->run();
        $this->at('23:50');
        $this->assertFalse($run->run()['owner']);
        // Owner time is 23:55 and no tick landed before midnight: the first one after sends it.
        Carbon::setTestNow(Carbon::parse('2026-12-04 00:05:00', 'Asia/Bahrain'));
        $this->assertTrue($run->run()['owner']);
        $this->assertFalse($run->run()['owner']);
        $this->assertSame('2026-12-03', app(SettingManager::class)->get('team.day_sent'));
    }

    public function test_taking_a_duty_away_drops_its_work_instead_of_counting_it_done(): void
    {
        $this->team();
        $this->receipt();
        $run = app(TeamRun::class);
        $run->run();

        TeamDuty::query()->where('user_id', $this->prej->id)->delete();
        $run->run();
        $item = TeamDutyItem::query()->sole();
        $this->assertTrue($item->dropped);
        $this->assertNull(TeamDutyDay::query()->where('user_id', $this->prej->id)->first());
    }

    public function test_the_bell_is_quiet_once_a_person_is_off_the_team_or_the_checks_are_off(): void
    {
        $this->team();
        $this->receipt();
        $run = app(TeamRun::class);
        $run->run();
        $this->assertCount(1, TeamBell::for($this->prej));

        TeamMember::query()->where('user_id', $this->prej->id)->update(['active' => false]);
        $this->assertSame([], TeamBell::for($this->prej));
        $run->run();
        $this->assertTrue(TeamDutyItem::query()->sole()->dropped);

        TeamMember::query()->where('user_id', $this->prej->id)->update(['active' => true]);
        $run->run();
        $this->assertCount(1, TeamBell::for($this->prej));
        Livewire::actingAs($this->owner)->test(TeamPage::class)->call('switchOn', false);
        $this->assertSame([], TeamBell::for($this->prej));
        $this->assertSame(0, TeamDutyItem::query()->whereNull('resolved_at')->count());
    }

    public function test_work_found_after_closing_is_due_the_next_day_and_reminded_then(): void
    {
        $this->team();
        $this->at('19:00');
        $receipt = $this->receipt();
        $run = app(TeamRun::class);
        $run->run();
        $this->assertSame(0, AbdullahMessage::query()->count());

        Carbon::setTestNow(Carbon::parse('2026-12-04 16:10:00', 'Asia/Bahrain'));
        $this->assertSame(1, $run->run()['people']);
        $this->assertStringContainsString((string) $receipt->reference, AbdullahMessage::query()->where('kind', 'duties')->sole()->facts['tasks'][0]['label']);
    }

    public function test_still_open_work_is_listed_again_the_next_day(): void
    {
        $this->team();
        $this->receipt();
        $run = app(TeamRun::class);
        $this->at('16:05');
        $run->run();
        Carbon::setTestNow(Carbon::parse('2026-12-04 16:05:00', 'Asia/Bahrain'));
        $this->assertSame(1, $run->run()['people']);
        $this->assertSame(2, AbdullahMessage::query()->where('kind', 'duties')->count());
    }

    public function test_a_failing_check_does_not_stop_the_others(): void
    {
        $this->team();
        TeamDuty::query()->create(['user_id' => $this->prej->id, 'duty_key' => 'limo.driver_bills']);
        $this->receipt();
        \Illuminate\Support\Facades\Schema::table('limo_driver_bills', function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->dropIndex(['status']);
            $table->dropColumn('status');
        });

        $this->assertSame(1, app(TeamRun::class)->run()['seen']);
        Livewire::actingAs($this->prej)->test(MyTasks::class)->assertSeeHtml('data-my-tasks');
    }

    public function test_operations_close_the_trips_drivers_left_open(): void
    {
        $this->team();
        TeamDuty::query()->create(['user_id' => $this->ali->id, 'duty_key' => 'limo.trip_close']);
        TeamMember::query()->create(['user_id' => $this->ali->id]);
        $trip = function (string $time, float $hours, string $status = 'confirmed'): \Modules\Limousine\Models\LimoLeg {
            $booking = \Modules\Limousine\Models\LimoBooking::query()->create([
                'customer_id' => LimoCustomer::query()->create(['name' => 'Demo Co ' . uniqid(), 'type' => 'company'])->id, 'fare' => 20,
            ]);

            return $booking->legs()->create([
                'sequence' => 0, 'service_type' => 'transfer', 'status' => $status, 'from_location' => 'Airport', 'to_location' => 'Hotel',
                'start_at' => '2026-12-03 ' . $time . ':00', 'hours' => $hours, 'days' => 1, 'rate' => 20, 'rate_basis' => 'trip', 'net_amount' => 20,
            ]);
        };
        $neverStarted = $trip('09:00', 3);
        $started = $trip('10:00', 2);
        \Illuminate\Support\Facades\DB::table('limo_trip_runs')->insert(['leg_id' => $started->id, 'driver_id' => 1, 'started_at' => '2026-12-03 10:05:00', 'created_at' => now(), 'updated_at' => now()]);
        $trip('09:00', 3, 'completed');
        $stillRunning = $trip('13:00', 3);

        $this->at('15:00');
        $items = collect(app(TeamTasks::class)->for($this->ali))->keyBy('key');
        $this->assertSame('/app/limousine/booking/' . $neverStarted->legable_id, $items[(string) $neverStarted->id]->url);
        $this->assertSame('/app/limousine/trip-record/' . $started->id, $items[(string) $started->id]->url);
        $this->assertCount(2, $items);
        $this->assertArrayNotHasKey((string) $stillRunning->id, $items->all());

        // Operations ends it for the driver: it drops off the list.
        $neverStarted->forceFill(['status' => 'completed'])->save();
        $this->assertCount(1, app(TeamTasks::class)->for($this->ali));
    }

    public function test_the_team_page_warns_when_the_server_timer_is_off(): void
    {
        $this->actingAs($this->owner);
        \Illuminate\Support\Facades\Cache::store('file')->forget('scheduler:heartbeat');
        Livewire::test(TeamPage::class)->call('switchOn', true)->assertSeeHtml('data-timer-off');

        \App\Erp\Team\SchedulerHeartbeat::beat();
        Livewire::test(TeamPage::class)->assertDontSeeHtml('data-timer-off');
        $this->artisan('team:status')->expectsOutputToContain('Server timer on: yes')->assertSuccessful();

        Carbon::setTestNow(now()->addMinutes(20));
        $this->assertFalse(\App\Erp\Team\SchedulerHeartbeat::running());
    }

    public function test_the_team_page_shows_who_really_did_each_duty_and_work_nobody_owns(): void
    {
        $this->team();
        $done = $this->receipt();
        // Ali confirmed a payment, though the duty is Prej's.
        $done->forceFill(['confirmed_at' => now(), 'confirmed_by' => 'Ali Ops'])->save();
        app(\App\Erp\Activity\ActivityLogger::class)->logFor($done, 'updated', null, $this->prej);

        $insights = collect(app(\App\Erp\Team\TeamInsights::class)->duties(now(), null))->keyBy('duty');
        $this->assertSame([$this->ali->id => 1], $insights['limo.receipts_confirm']['doneBy']);
        $this->assertSame([$this->prej->id], $insights['limo.receipts_confirm']['owners']);
        $this->assertNull($insights['rental.web_bookings']['doneBy']);

        $this->actingAs($this->owner);
        Livewire::test(TeamPage::class)
            ->assertSeeHtml('data-insight="limo.receipts_confirm"')
            ->assertSeeHtml('data-done-by-others')
            ->assertSee('Done by: Ali Ops (1)')
            ->assertSee('Given to nobody')
            ->assertSee('What they did in the last 30 days')
            ->assertSee('Receipt · Updated');
    }
}
