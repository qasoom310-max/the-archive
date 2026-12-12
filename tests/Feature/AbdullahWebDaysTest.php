<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Office\OfficeTokens;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\Workspace;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Limousine\AbdullahWeb\WebBooking;
use Modules\Limousine\AbdullahWeb\WebDayStats;
use Modules\Limousine\AbdullahWeb\WebFollowUp;
use Modules\Limousine\Models\AbdullahWebChat;
use Modules\Limousine\Models\AbdullahWebDay;
use Modules\Limousine\Models\AbdullahWebMessage;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Tests\TestCase;

/**
 * Abdullah's website chats counted per day and kept for ever (owner,
 * 2026-12-12), and the office endpoint that reads them. The chats are still
 * wiped after 3 days; the counts carry nothing personal.
 */
final class AbdullahWebDaysTest extends TestCase
{
    use DatabaseMigrations;

    private const PRIVATE = ['Fatima Example', '33998877', 'fatima@example.test', 'Yousif Sample', '36001122', 'yousif@example.test', 'I want a car to the airport'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-12 10:00:00');
        app(ModuleManager::class)->install('limousine');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @param array<string, mixed> $attributes */
    private function chat(string $createdAt, array $attributes = []): AbdullahWebChat
    {
        $chat = AbdullahWebChat::query()->create($attributes + [
            'token' => Str::random(40),
            'customer_name' => 'Fatima Example',
            'customer_phone' => '33998877',
            'customer_email' => 'fatima@example.test',
            'customer_messages' => 1,
        ]);
        $chat->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->saveQuietly();
        $chat->say(AbdullahWebMessage::ROLE_CUSTOMER, 'I want a car to the airport');

        return $chat;
    }

    private function booking(AbdullahWebChat $chat, string $state, float $fare = 20.0, float $advance = 0.0): LimoBooking
    {
        $customer = LimoCustomer::query()->create(['name' => 'Yousif Sample', 'phone' => '36001122', 'email' => 'yousif@example.test']);
        $booking = LimoBooking::query()->create(['reference' => 'BK/' . $chat->id, 'customer_id' => $customer->id, 'pickup_at' => '2026-12-20 10:00:00', 'fare' => $fare, 'advance' => $advance]);
        $booking->forceFill(['abdullah_state' => $state, 'abdullah_chat_id' => $chat->id])->saveQuietly();
        $chat->forceFill(['booking_id' => $booking->id, 'status' => AbdullahWebChat::STATUS_BOOKED])->saveQuietly();

        return $booking;
    }

    private function day(string $date): AbdullahWebDay
    {
        return AbdullahWebDay::query()->where('date', $date)->firstOrFail();
    }

    // ── Counting ───────────────────────────────────────────────────

    public function test_yesterday_is_counted_from_its_chats(): void
    {
        $paid = $this->chat('2026-12-11 09:00:00', ['customer_messages' => 6, 'first_trip_given' => true]);
        $this->booking($paid, WebBooking::APPROVED, 20.0, 20.0);
        $approved = $this->chat('2026-12-11 13:00:00', ['customer_messages' => 4, 'extra_given' => true]);
        $this->booking($approved, WebBooking::APPROVED, 30.0, 0.0);
        $pending = $this->chat('2026-12-11 15:00:00', ['customer_messages' => 3]);
        $this->booking($pending, WebBooking::PENDING, 15.0, 15.0); // money alone is not "confirmed"
        $this->chat('2026-12-11 18:00:00', ['customer_messages' => 2, 'status' => AbdullahWebChat::STATUS_HANDED_OVER, 'handover_reason' => '  Self-drive rental. ']);
        $this->chat('2026-12-11 23:59:59', ['customer_messages' => 5, 'status' => AbdullahWebChat::STATUS_HANDED_OVER, 'handover_reason' => 'self-drive rental']);
        // Another day on each side, and today: not yesterday's.
        $this->chat('2026-12-10 23:59:59');
        $this->chat('2026-12-12 00:00:00');

        app(WebDayStats::class)->run();

        $day = $this->day('2026-12-11');
        $this->assertSame(5, $day->chats);
        $this->assertSame(20, $day->customer_messages);
        $this->assertSame(2, $day->handovers);
        $this->assertSame(['self-drive rental' => 2], $day->handover_reasons);
        $this->assertSame(3, $day->booking_requests);
        $this->assertSame(2, $day->bookings_confirmed);
        $this->assertSame(1, $day->bookings_paid);
        $this->assertSame(2, $day->discounts_given);
        $this->assertFalse($day->partial);

        $before = $this->day('2026-12-10');
        $this->assertSame(1, $before->chats);
        $this->assertSame(0, $before->handovers);

        // Today is never stored: it is not over yet.
        $this->assertNull(AbdullahWebDay::query()->where('date', '2026-12-12')->first());
    }

    public function test_counting_again_changes_nothing_and_follows_later_changes(): void
    {
        $chat = $this->chat('2026-12-11 09:00:00', ['customer_messages' => 2]);
        $booking = $this->booking($chat, WebBooking::PENDING);

        app(WebDayStats::class)->run();
        app(WebDayStats::class)->run();

        $this->assertSame(1, AbdullahWebDay::query()->where('date', '2026-12-11')->count());
        $this->assertSame(2, AbdullahWebDay::query()->count()); // yesterday and the day before, even with no chats
        $this->assertSame(0, $this->day('2026-12-10')->chats);
        $this->assertSame(0, $this->day('2026-12-11')->bookings_confirmed);

        // The team approves and the customer pays the next morning.
        $booking->forceFill(['abdullah_state' => WebBooking::APPROVED, 'advance' => 20.0])->saveQuietly();
        $chat->forceFill(['customer_messages' => 3])->saveQuietly();
        Carbon::setTestNow('2026-12-13 10:00:00');
        app(WebDayStats::class)->run();

        $day = $this->day('2026-12-11');
        $this->assertSame(3, $day->customer_messages);
        $this->assertSame(1, $day->bookings_confirmed);
        $this->assertSame(1, $day->bookings_paid);
        $this->assertSame(1, AbdullahWebDay::query()->where('date', '2026-12-11')->count());
    }

    public function test_the_first_run_fills_older_days_that_still_have_chats(): void
    {
        $this->chat('2026-12-05 10:00:00', ['saved' => true, 'customer_messages' => 7]);
        $this->chat('2026-12-09 22:00:00', ['customer_messages' => 2]);

        app(WebDayStats::class)->run();

        $this->assertTrue($this->day('2026-12-05')->partial);
        $this->assertSame(7, $this->day('2026-12-05')->customer_messages);
        $this->assertTrue($this->day('2026-12-09')->partial);
        // A day with no chat left is unknown, not zero: no row.
        $this->assertNull(AbdullahWebDay::query()->where('date', '2026-12-07')->first());

        // Once written, an older day is not counted again from what is left of its chats.
        AbdullahWebChat::query()->delete();
        app(WebDayStats::class)->run();
        $this->assertSame(7, $this->day('2026-12-05')->customer_messages);
    }

    public function test_older_days_follow_their_bookings_after_the_chats_are_wiped(): void
    {
        $chat = $this->chat('2026-12-11 09:00:00');
        $booking = $this->booking($chat, WebBooking::APPROVED, 40.0, 0.0);
        app(WebDayStats::class)->run();
        $this->assertSame(0, $this->day('2026-12-11')->bookings_paid);

        // Five days later the chat is gone, then the customer pays.
        Carbon::setTestNow('2026-12-16 10:00:00');
        app(WebFollowUp::class)->run();
        $this->assertNull(AbdullahWebChat::query()->find($chat->id));
        $booking->forceFill(['advance' => 40.0])->saveQuietly();

        app(WebDayStats::class)->run();

        $day = $this->day('2026-12-11');
        $this->assertSame(1, $day->chats);
        $this->assertSame(1, $day->bookings_confirmed);
        $this->assertSame(1, $day->bookings_paid);
    }

    public function test_the_three_day_wipe_still_clears_the_chats_and_keeps_the_counts(): void
    {
        $old = $this->chat('2026-12-11 09:00:00');
        $kept = $this->chat('2026-12-11 10:00:00', ['saved' => true]);
        app(WebDayStats::class)->run();

        Carbon::setTestNow('2026-12-15 10:00:00');
        app(WebFollowUp::class)->run();

        $this->assertNull(AbdullahWebChat::query()->find($old->id));
        $this->assertSame(0, AbdullahWebMessage::query()->where('chat_id', $old->id)->count());
        $this->assertNotNull(AbdullahWebChat::query()->find($kept->id));
        $this->assertSame(2, $this->day('2026-12-11')->chats);
    }

    public function test_nothing_personal_is_stored(): void
    {
        $chat = $this->chat('2026-12-11 09:00:00', [
            'status' => AbdullahWebChat::STATUS_HANDED_OVER,
            'handover_reason' => 'Complaint, call Fatima on +973 3399 8877 or fatima@example.test',
            'summary' => 'Fatima Example wants a car to the airport',
            'visitor_hash' => 'visitor-hash-abc',
        ]);
        $this->booking($chat, WebBooking::APPROVED);

        app(WebDayStats::class)->run();

        $this->assertSame(['complaint, call on or' => 1], $this->day('2026-12-11')->handover_reasons);
        $rows = (string) json_encode(DB::table('abdullah_web_days')->get());
        foreach ([...self::PRIVATE, '3399 8877', $chat->token, 'visitor-hash-abc', 'airport'] as $private) {
            $this->assertStringNotContainsStringIgnoringCase($private, $rows);
        }
        $this->assertSame([], array_diff(
            DB::getSchemaBuilder()->getColumnListing('abdullah_web_days'),
            ['id', 'date', 'chats', 'customer_messages', 'handovers', 'handover_reasons', 'booking_requests', 'bookings_confirmed', 'bookings_paid', 'discounts_given', 'booking_ids', 'partial', 'created_at', 'updated_at'],
        ));
    }

    public function test_reasons_are_cleaned_and_capped(): void
    {
        $this->assertSame('trips within 3 h', WebDayStats::reasonKey('Trips within 3 h.'));
        $this->assertSame('unspecified', WebDayStats::reasonKey('  33998877 '));
        $this->assertSame('asked for a person', WebDayStats::reasonKey("Asked  for a\nperson!"));

        for ($i = 0; $i < WebDayStats::MAX_REASONS + 5; $i++) {
            $this->chat('2026-12-11 09:00:00', ['handover_reason' => 'reason ' . chr(97 + intdiv($i, 26)) . chr(97 + $i % 26)]);
        }
        app(WebDayStats::class)->run();

        $reasons = $this->day('2026-12-11')->handover_reasons ?? [];
        $this->assertCount(WebDayStats::MAX_REASONS, $reasons);
        $this->assertSame(6, $reasons[WebDayStats::OTHER_REASON]);
        $this->assertSame(WebDayStats::MAX_REASONS + 5, array_sum($reasons));
    }

    public function test_the_hourly_count_is_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(static fn (Event $e): bool => $e->description === 'abdullah-web-days');
        $this->assertCount(1, $events);
        $this->assertSame('17 * * * *', $events->first()?->expression);
    }

    // ── The office endpoint ────────────────────────────────────────

    private function main(): Workspace
    {
        return app(WorkspaceManager::class)->ensureMain();
    }

    /** @return array<string, string> */
    private function headers(Workspace $workspace): array
    {
        [, $plain] = app(OfficeTokens::class)->issue('AI office', [(int) $workspace->id]);

        return ['Authorization' => 'Bearer ' . $plain, 'X-Workspace' => (string) $workspace->id, 'Accept' => 'application/json'];
    }

    public function test_the_office_reads_the_days_and_today_without_anything_personal(): void
    {
        $chat = $this->chat('2026-12-11 09:00:00', ['customer_messages' => 4, 'handover_reason' => 'no set price']);
        $this->booking($chat, WebBooking::APPROVED, 20.0, 20.0);
        $this->chat('2026-11-01 09:00:00', ['saved' => true]); // older than 30 days
        app(WebDayStats::class)->run();
        $this->chat('2026-12-12 08:00:00', ['customer_messages' => 3, 'extra_given' => true]);
        $headers = $this->headers($this->main());

        $response = $this->getJson('/api/office/v1/abdullah/web-stats', $headers)
            ->assertOk()
            ->assertJsonPath('from', '2026-11-13')
            ->assertJsonPath('to', '2026-12-12')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.date', '2026-12-10')
            ->assertJsonPath('data.0.chats', 0)
            ->assertJsonPath('data.1.date', '2026-12-11')
            ->assertJsonPath('data.1.chats', 1)
            ->assertJsonPath('data.1.customer_messages', 4)
            ->assertJsonPath('data.1.handovers', 1)
            ->assertJsonPath('data.1.handover_reasons', ['no set price' => 1])
            ->assertJsonPath('data.1.booking_requests', 1)
            ->assertJsonPath('data.1.bookings_confirmed', 1)
            ->assertJsonPath('data.1.bookings_paid', 1)
            ->assertJsonPath('data.1.discounts_given', 0)
            ->assertJsonPath('data.1.partial', false)
            ->assertJsonPath('today.date', '2026-12-12')
            ->assertJsonPath('today.chats', 1)
            ->assertJsonPath('today.customer_messages', 3)
            ->assertJsonPath('today.discounts_given', 1)
            ->assertJsonPath('as_of', Carbon::now()->toIso8601String());

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('booking_ids', $body);
        $this->assertStringContainsString('"handover_reasons":{}', $body); // an object, even when empty
        foreach ([...self::PRIVATE, $chat->token, 'BK/'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }

        $this->getJson('/api/office/v1/abdullah/web-stats?from=2026-11-01&to=2026-11-30', $headers)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.partial', true);
        $this->getJson('/api/office/v1/abdullah/web-stats?from=2026-12-11&to=2026-12-11', $headers)
            ->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_endpoint_checks_its_dates_and_its_key(): void
    {
        $main = $this->main();
        $headers = $this->headers($main);
        $url = '/api/office/v1/abdullah/web-stats';

        $this->getJson($url, ['X-Workspace' => (string) $main->id])->assertStatus(401);
        $this->getJson($url, ['Authorization' => 'Bearer office_wrong', 'X-Workspace' => (string) $main->id])->assertStatus(401);
        $this->getJson($url, ['Authorization' => $headers['Authorization']])->assertStatus(403);
        $this->postJson($url, [], $headers)->assertStatus(405);

        foreach (['from=2026-13-01', 'to=12-12-2026', 'from=2026-02-30', 'from[]=2026-12-01'] as $bad) {
            $this->getJson($url . '?' . $bad, $headers)->assertStatus(422)->assertJsonStructure(['error']);
        }
        $this->getJson($url . '?from=2026-12-10&to=2026-12-01', $headers)->assertStatus(422);
        $this->getJson($url . '?from=2026-09-01&to=2026-12-01', $headers)->assertOk();          // 92 days: the most
        $this->getJson($url . '?from=2026-09-01&to=2026-12-02', $headers)->assertStatus(422); // 93 days
        $this->getJson($url . '?to=2026-12-01', $headers)->assertOk()->assertJsonPath('from', '2026-11-02');
    }

    public function test_a_workspace_without_the_chat_says_so(): void
    {
        $main = $this->main();
        $headers = $this->headers($main);
        DB::getSchemaBuilder()->drop('abdullah_web_days');

        $this->getJson('/api/office/v1/abdullah/web-stats', $headers)->assertStatus(404)->assertJsonStructure(['error']);
    }
}
