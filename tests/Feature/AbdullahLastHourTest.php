<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Abdullah\Abdullah;
use App\Erp\Abdullah\AbdullahMail;
use App\Erp\Abdullah\Voice;
use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Erp\Settings\SettingManager;
use App\Livewire\Settings\AbdullahSettings;
use App\Models\AbdullahAlert;
use App\Models\AbdullahMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Modules\Limousine\AbdullahWeb\WebBooking;
use Modules\Limousine\AbdullahWeb\WebSettings;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\AbdullahTrips;
use Modules\WhatsApp\Models\AssistantConfiguration;
use Tests\TestCase;

/**
 * The last hour before a pick-up that still has no driver or car: the
 * reservations address is emailed (at once, then on the 15-minute timer) and,
 * at 20 minutes, the owner's own address, once. Neither is stopped by "I'm
 * handling it" or by the reminder limit, and both work across midnight.
 */
final class AbdullahLastHourTest extends TestCase
{
    use DatabaseMigrations;

    private const RESERVATION = Abdullah::DEFAULT_RESERVATION_EMAIL;

    private const OWNER = Abdullah::DEFAULT_OWNER_EMAIL;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        app(SettingManager::class)->flush();
        app(ModuleManager::class)->install('limousine');
        app(ModuleManager::class)->install('whatsapp');
        Mail::fake();
        $this->at('2026-11-21 12:00:00');

        $this->staff = User::factory()->create(['name' => 'Ali Ops', 'is_admin' => true, 'trip_reminders' => true]);
        $this->actingAs($this->staff);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $when): void
    {
        Carbon::setTestNow(Carbon::parse($when, config('app.timezone')));
    }

    private function trip(string $startAt = '2026-11-21 14:00:00', ?string $state = null): LimoLeg
    {
        $booking = LimoBooking::query()->create([
            'customer_id' => LimoCustomer::query()->create(['name' => 'Demo Co ' . uniqid(), 'type' => 'company'])->id,
            'fare' => 20,
            'prepared_by' => 'Ali Ops',
        ]);
        if ($state !== null) {
            $booking->forceFill(['abdullah_state' => $state])->save();
        }

        return $booking->legs()->create([
            'sequence' => 0, 'service_type' => 'transfer', 'status' => LimoLeg::STATUS_CONFIRMED,
            'from_location' => 'Airport', 'to_location' => 'Hotel',
            'start_at' => $startAt, 'days' => 1,
            'rate' => 20, 'rate_basis' => 'trip', 'net_amount' => 20,
        ]);
    }

    private function chase(): void
    {
        app(AbdullahTrips::class)->run();
    }

    private function sentTo(string $address): int
    {
        return Mail::sent(AbdullahMail::class, static fn (AbdullahMail $m): bool => $m->hasTo($address))->count();
    }

    public function test_reservations_are_emailed_from_sixty_minutes_and_again_on_the_timer(): void
    {
        $leg = $this->trip();

        // 61 minutes to go: not yet.
        $this->at('2026-11-21 12:59:00');
        $this->chase();
        $this->assertSame(0, $this->sentTo(self::RESERVATION));

        // 60 minutes to go: at once.
        $this->at('2026-11-21 13:00:00');
        $this->chase();
        $this->assertSame(1, $this->sentTo(self::RESERVATION));
        Mail::assertSent(AbdullahMail::class, static fn (AbdullahMail $m): bool => $m->hasTo(self::RESERVATION)
            && $m->rows[0]['reference'] === (string) $leg->reference
            && $m->rows[0]['time'] === '14:00'
            && str_contains($m->rows[0]['missing'], 'Car and driver')
            && str_contains($m->subjectLine, 'within the hour')
            && str_contains($m->text, (string) $leg->reference));

        // Every minute in between: nothing more, until the 15 minutes are up
        // (with the same minute's give as the day's reminders).
        foreach (['13:01', '13:07', '13:13'] as $time) {
            $this->at('2026-11-21 ' . $time . ':00');
            $this->chase();
        }
        $this->assertSame(1, $this->sentTo(self::RESERVATION));

        $this->at('2026-11-21 13:15:00');
        $this->chase();
        $this->assertSame(2, $this->sentTo(self::RESERVATION));

        $this->at('2026-11-21 13:30:00');
        $this->chase();
        $this->at('2026-11-21 13:45:00');
        $this->chase();
        $this->assertSame(4, $this->sentTo(self::RESERVATION));

        // The pick-up time has passed: he stops.
        $this->at('2026-11-21 14:00:00');
        $this->chase();
        $this->at('2026-11-21 14:15:00');
        $this->chase();
        $this->assertSame(4, $this->sentTo(self::RESERVATION));
        $this->assertNotNull(AbdullahAlert::query()->where('key', AbdullahTrips::urgentKey($leg))->value('resolved_at'));
    }

    public function test_the_owner_is_emailed_at_twenty_minutes_exactly_once(): void
    {
        $leg = $this->trip();

        $this->at('2026-11-21 13:39:00');
        $this->chase();
        $this->assertSame(0, $this->sentTo(self::OWNER), '21 minutes to go.');

        // Every minute of the last 20, as the scheduler runs it.
        for ($minute = 40; $minute <= 59; $minute++) {
            $this->at('2026-11-21 13:' . $minute . ':00');
            $this->chase();
        }
        $this->assertSame(1, $this->sentTo(self::OWNER));
        Mail::assertSent(AbdullahMail::class, static fn (AbdullahMail $m): bool => $m->hasTo(self::OWNER)
            && $m->rows[0]['reference'] === (string) $leg->reference
            && str_contains($m->subjectLine, 'URGENT')
            && str_contains($m->subjectLine, '20 minutes'));

        // Even a new run of the program (a restart) knows it was said: it is kept in the database.
        $this->app->forgetInstance(AbdullahTrips::class);
        $this->at('2026-11-21 13:59:30');
        $this->chase();
        $this->assertSame(1, $this->sentTo(self::OWNER));
        $this->assertSame(1, AbdullahAlert::query()->where('key', AbdullahTrips::ownerKey($leg))->value('sent_count'));
    }

    public function test_im_handling_it_and_the_reminder_limit_do_not_stop_either_email(): void
    {
        Setting::set('abdullah.trip_max', 1);
        $leg = $this->trip();

        // The day's reminders: one round, the limit is reached, and someone presses "I'm handling it".
        $this->chase();
        $alert = AbdullahAlert::query()->where('key', AbdullahTrips::key($leg))->firstOrFail();
        $this->assertSame(1, $alert->sent_count);
        $alert->forceFill(['acknowledged_at' => Carbon::now(), 'acknowledged_by' => $this->staff->id])->save();
        $opsBefore = $this->sentTo(Abdullah::DEFAULT_OPS_EMAIL);

        $this->at('2026-11-21 13:05:00');
        $this->chase();
        $this->assertSame(1, $this->sentTo(self::RESERVATION), 'Pressing the button is not assigning a driver.');

        $this->at('2026-11-21 13:41:00');
        $this->chase();
        $this->assertSame(1, $this->sentTo(self::OWNER));
        $this->assertGreaterThanOrEqual(2, $this->sentTo(self::RESERVATION));

        // The day's reminders themselves stay stopped, as before.
        $this->assertSame($opsBefore, $this->sentTo(Abdullah::DEFAULT_OPS_EMAIL));
        $this->assertNotNull($alert->refresh()->acknowledged_at);
    }

    public function test_a_trip_just_after_midnight_is_caught_the_night_before(): void
    {
        $leg = $this->trip('2026-11-22 00:15:00');

        // 23:14, 61 minutes before: nothing. The day's reminders never see it (it is tomorrow's).
        $this->at('2026-11-21 23:14:00');
        $this->chase();
        Mail::assertNothingSent();

        $this->at('2026-11-21 23:30:00');
        $this->chase();
        $this->assertSame(1, $this->sentTo(self::RESERVATION));
        Mail::assertSent(AbdullahMail::class, static fn (AbdullahMail $m): bool => $m->hasTo(self::RESERVATION) && $m->rows[0]['time'] === '00:15');
        $this->assertSame(0, $this->sentTo(self::OWNER));

        $this->at('2026-11-21 23:45:00');
        $this->chase();
        $this->at('2026-11-21 23:56:00');
        $this->chase();
        $this->assertSame(2, $this->sentTo(self::RESERVATION));
        $this->assertSame(1, $this->sentTo(self::OWNER));

        // Past midnight it is still chased until its time.
        $this->at('2026-11-22 00:00:00');
        $this->chase();
        $this->assertSame(3, $this->sentTo(self::RESERVATION));
        $this->assertSame(1, $this->sentTo(self::OWNER));
        $this->assertSame((string) $leg->reference, Mail::sent(AbdullahMail::class, static fn (AbdullahMail $m): bool => $m->hasTo(self::OWNER))->first()->rows[0]['reference']);
    }

    public function test_they_stop_once_the_trip_has_its_crew_or_is_cancelled(): void
    {
        $crewed = $this->trip('2026-11-21 14:00:00');
        $cancelled = $this->trip('2026-11-21 14:00:00');
        $bookingCancelled = $this->trip('2026-11-21 14:00:00');

        $this->at('2026-11-21 13:00:00');
        $this->chase();
        $this->assertSame(1, $this->sentTo(self::RESERVATION));
        $this->assertCount(3, Mail::sent(AbdullahMail::class, static fn (AbdullahMail $m): bool => $m->hasTo(self::RESERVATION))->first()->rows);

        $crewed->forceFill(['driver_id' => 1, 'car_id' => 1])->save();
        $cancelled->forceFill(['status' => LimoLeg::STATUS_CANCELLED])->save();
        $bookingCancelled->legable->forceFill(['status' => LimoBooking::STATUS_CANCELLED])->save();

        foreach (['13:15', '13:30', '13:41', '13:55'] as $time) {
            $this->at('2026-11-21 ' . $time . ':00');
            $this->chase();
        }
        $this->assertSame(1, $this->sentTo(self::RESERVATION));
        $this->assertSame(0, $this->sentTo(self::OWNER));
        $this->assertSame(0, AbdullahAlert::query()->where('kind', 'trip_urgent')->whereNull('resolved_at')->count());
    }

    public function test_a_car_from_outside_with_a_driver_counts_as_crewed_and_a_missing_driver_alone_does_not(): void
    {
        // The same meaning of "missing" as the day's reminders.
        $outside = $this->trip();
        $outside->forceFill(['driver_id' => 1, 'outside_company' => 'Partner Limo'])->save();
        $noDriver = $this->trip();
        $noDriver->forceFill(['car_id' => 1])->save();

        $this->at('2026-11-21 13:45:00');
        $this->chase();

        $mail = Mail::sent(AbdullahMail::class, static fn (AbdullahMail $m): bool => $m->hasTo(self::OWNER))->sole();
        $this->assertCount(1, $mail->rows);
        $this->assertSame((string) $noDriver->reference, $mail->rows[0]['reference']);
        $this->assertStringContainsString('Driver', $mail->rows[0]['missing']);
    }

    public function test_a_website_sale_still_waiting_for_the_team_is_not_a_trip_yet(): void
    {
        $pending = $this->trip('2026-11-21 14:00:00', WebBooking::PENDING);
        $rejected = $this->trip('2026-11-21 14:00:00', WebBooking::REJECTED);

        $this->at('2026-11-21 13:45:00');
        $this->chase();
        Mail::assertNothingSent();
        $this->assertSame(0, AbdullahAlert::query()->whereIn('kind', ['trip', 'trip_urgent', 'trip_owner'])->count());

        // Approved, it is a trip like any other.
        $pending->legable->forceFill(['abdullah_state' => WebBooking::APPROVED])->save();
        $this->chase();
        $this->assertSame(1, $this->sentTo(self::RESERVATION));
        $this->assertSame(1, $this->sentTo(self::OWNER));
        $this->assertSame(0, AbdullahAlert::query()->where('key', AbdullahTrips::urgentKey($rejected))->count());
    }

    public function test_all_trips_due_share_one_email_and_a_late_one_is_said_at_once(): void
    {
        $this->trip('2026-11-21 14:00:00');
        $this->trip('2026-11-21 13:50:00');

        $this->at('2026-11-21 13:00:00');
        $this->chase();
        $this->assertSame(1, $this->sentTo(self::RESERVATION));
        $this->assertCount(2, Mail::sent(AbdullahMail::class, static fn (AbdullahMail $m): bool => $m->hasTo(self::RESERVATION))->first()->rows);

        // A third trip comes inside its hour 5 minutes later: said at once, with the others, in ONE email.
        $third = $this->trip('2026-11-21 14:05:00');
        $this->at('2026-11-21 13:05:00');
        $this->chase();
        $this->assertSame(2, $this->sentTo(self::RESERVATION));
        $this->assertTrue(Mail::sent(AbdullahMail::class, static fn (AbdullahMail $m): bool => $m->hasTo(self::RESERVATION)
            && count($m->rows) === 3 && in_array((string) $third->reference, array_column($m->rows, 'reference'), true))->isNotEmpty());

        // Then they all share the one clock again: nothing until 13:20.
        $this->at('2026-11-21 13:15:00');
        $this->chase();
        $this->assertSame(2, $this->sentTo(self::RESERVATION));
        $this->at('2026-11-21 13:20:00');
        $this->chase();
        $this->assertSame(3, $this->sentTo(self::RESERVATION));

        // Two trips reaching 20 minutes in the same minute: one email to the owner for both.
        $this->trip('2026-11-21 13:50:00');
        $this->at('2026-11-21 13:30:00');
        $this->chase();
        $owner = Mail::sent(AbdullahMail::class, static fn (AbdullahMail $m): bool => $m->hasTo(self::OWNER));
        $this->assertCount(1, $owner);
        $this->assertCount(2, $owner->first()->rows);
    }

    public function test_a_trip_that_loses_its_driver_again_inside_the_hour_is_said_again(): void
    {
        $leg = $this->trip();
        $this->at('2026-11-21 13:42:00');
        $this->chase();
        $this->assertSame(1, $this->sentTo(self::OWNER));

        $leg->forceFill(['driver_id' => 1, 'car_id' => 1])->save();
        $this->at('2026-11-21 13:44:00');
        $this->chase();
        $leg->forceFill(['driver_id' => null])->save();
        $this->at('2026-11-21 13:46:00');
        $this->chase();

        $this->assertSame(2, $this->sentTo(self::OWNER));
        $this->at('2026-11-21 13:47:00');
        $this->chase();
        $this->assertSame(2, $this->sentTo(self::OWNER));
    }

    public function test_these_emails_are_plain_fixed_words_never_a_paid_ai_answer(): void
    {
        AssistantConfiguration::query()->create(['ai_api_key' => 'sk-test', 'enabled' => false]);
        $voice = new class implements Voice {
            /** @var list<string> */
            public array $kinds = [];

            public function write(string $apiKey, string $model, string $language, string $kind, array $facts, string $userName, array $history = [], ?string $userText = null): string
            {
                $this->kinds[] = $kind;

                return 'AI ' . $kind;
            }
        };
        app()->instance(Voice::class, $voice);
        $this->trip('2026-11-22 00:10:00');

        $this->at('2026-11-21 23:55:00');
        $this->chase();

        $this->assertSame(1, $this->sentTo(self::RESERVATION));
        $this->assertSame(1, $this->sentTo(self::OWNER));
        $this->assertSame([], $voice->kinds, 'Claude must not be asked for the urgent emails.');
        $this->assertSame(0, AbdullahMessage::query()->whereIn('kind', ['trip_urgent', 'trip_owner'])->where('by_ai', true)->count());
        $this->assertSame(2, AbdullahMessage::query()->whereIn('kind', ['trip_urgent', 'trip_owner'])->where('channel', 'email')->count());
        // Arabic and English in the one email.
        Mail::assertSent(AbdullahMail::class, static fn (AbdullahMail $m): bool => $m->hasTo(self::OWNER)
            && str_contains($m->text, 'Pick-up is within 20 minutes') && str_contains($m->text, 'الاستلام خلال 20 دقيقة'));
    }

    public function test_an_email_that_does_not_go_out_is_tried_again(): void
    {
        $this->trip();
        $this->at('2026-11-21 13:45:00');

        // The mail server is down for this run.
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $this->chase();
        $this->assertSame(0, AbdullahAlert::query()->where('kind', 'trip_owner')->value('sent_count'));
        $this->assertSame(0, AbdullahAlert::query()->where('kind', 'trip_urgent')->value('sent_count'));

        Mail::clearResolvedInstances();
        $this->app->forgetInstance('mail.manager');
        Mail::fake();
        $this->at('2026-11-21 13:46:00');
        $this->chase();
        $this->assertSame(1, $this->sentTo(self::OWNER));
        $this->assertSame(1, $this->sentTo(self::RESERVATION));
    }

    public function test_both_addresses_are_the_owners_settings_and_blank_means_nobody(): void
    {
        $this->assertSame('reservation@wanaan-bh.com', app(Abdullah::class)->reservationEmail());
        $this->assertSame('qassim@wanaan-bh.com', app(Abdullah::class)->ownerEmail());

        $owner = User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        Livewire::actingAs($owner)->test(AbdullahSettings::class)
            ->assertSet('reservationEmail', 'reservation@wanaan-bh.com')
            ->assertSet('ownerEmail', 'qassim@wanaan-bh.com')
            ->assertSet('nightApproval', true)
            ->set('reservationEmail', 'not-an-email')
            ->call('save')
            ->assertHasErrors('reservationEmail')
            ->set('reservationEmail', 'desk@example.test')
            ->set('ownerEmail', 'boss@example.test')
            ->set('nightApproval', false)
            ->call('save')
            ->assertHasNoErrors();
        app(SettingManager::class)->flush();
        $this->assertFalse(WebSettings::nightApproval());

        $this->trip();
        $this->at('2026-11-21 13:45:00');
        $this->chase();
        $this->assertSame(1, $this->sentTo('desk@example.test'));
        $this->assertSame(1, $this->sentTo('boss@example.test'));
        $this->assertSame(0, $this->sentTo(self::RESERVATION) + $this->sentTo(self::OWNER));

        // Blank: that email is off, the other still goes.
        Setting::set('abdullah.reservation_email', '');
        $this->trip('2026-11-21 14:30:00');
        $this->at('2026-11-21 14:15:00');
        $this->chase();
        $this->assertSame(1, $this->sentTo('desk@example.test'));
        $this->assertSame(2, $this->sentTo('boss@example.test'));
    }

    public function test_switched_off_abdullah_sends_nothing(): void
    {
        Setting::set('abdullah.enabled', false);
        $this->trip();
        $this->at('2026-11-21 13:45:00');

        $this->chase();

        Mail::assertNothingSent();
    }
}
