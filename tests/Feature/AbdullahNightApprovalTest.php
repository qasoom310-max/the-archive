<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Abdullah\Abdullah;
use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\CompanyTimezone;
use App\Erp\Settings\Setting;
use App\Erp\Settings\SettingManager;
use App\Erp\Tenancy\WorkspaceManager;
use App\Models\AbdullahMessage;
use App\Models\ActivityLog;
use App\Models\Pricing\PricingOffer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Modules\Limousine\AbdullahWeb\WebBooking;
use Modules\Limousine\AbdullahWeb\WebCustomerMail;
use Modules\Limousine\AbdullahWeb\WebFollowUp;
use Modules\Limousine\AbdullahWeb\WebTeamMail;
use Modules\Limousine\AbdullahWeb\WebTrip;
use Modules\Limousine\Livewire\AbdullahApprovals;
use Modules\Limousine\Models\AbdullahWebChat;
use Modules\Limousine\Models\AbdullahWebMessage;
use Modules\Limousine\Models\AbdullahWebQuestion;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Models\LimoPortalConfiguration;
use Modules\Limousine\Support\PortalSignature;
use Modules\WhatsApp\Assistant\Brain\Brain;
use Modules\WhatsApp\Assistant\Brain\BrainReply;
use Modules\WhatsApp\Models\AssistantConfiguration;
use RuntimeException;
use Tests\TestCase;

/**
 * At night nobody is awake to approve Abdullah's website sale, so from 00:00
 * up to 06:00 COMPANY time he approves it himself, but only at the normal
 * price-list price. Anything else, and any approval that fails half-way,
 * waits for a person and the team is told. The server here runs on UTC and
 * the company on Bahrain time (UTC+3), so the two can be told apart.
 */
final class AbdullahNightApprovalTest extends TestCase
{
    use DatabaseMigrations;

    private const SECRET = 'portal-secret';

    private User $owner;

    private int $chats = 0;

    protected function setUp(): void
    {
        parent::setUp();

        app(SettingManager::class)->flush();
        app(ModuleManager::class)->install('limousine');
        app(ModuleManager::class)->install('whatsapp');
        Artisan::call('pricing:seed');

        Setting::set('company.timezone', 'Asia/Bahrain');
        CompanyTimezone::apply();

        $this->owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'email' => 'owner@example.test']);

        LimoPortalConfiguration::query()->create(['portal_url' => 'https://wanaan-bh.com', 'shared_secret' => self::SECRET, 'enabled' => true]);
        AssistantConfiguration::query()->create(['ai_api_key' => 'sk-test', 'ai_model' => 'claude-opus-5', 'enabled' => true]);
        Setting::set('abdullah.web.enabled', true);

        Mail::fake();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    private function portalUp(): void
    {
        // Every link gets its own address, as on the real website.
        Http::fake(['wanaan-bh.com/*' => static function () {
            $token = 'tok' . bin2hex(random_bytes(6));

            return Http::response(['url' => 'https://wanaan-bh.com/service-order/' . $token, 'token' => $token]);
        }]);
    }

    /** The moment, given as the clock on the wall in Bahrain. */
    private function bahrainTime(string $time): void
    {
        // Set as a UTC instant on purpose: the night is the company's, not the server's.
        $now = Carbon::parse('2026-12-20 ' . $time, 'Asia/Bahrain')->setTimezone('UTC');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
    }

    /**
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    private function khobarOneWay(array $over = []): array
    {
        $at = CarbonImmutable::now('Asia/Bahrain')->addDays(2)->setTime(9, 0);

        return array_merge([
            'service' => 'ksa', 'car' => 'sedan', 'option' => 'khobar', 'round_trip' => false,
            'pickup_at' => $at->format('Y-m-d\TH:i'), 'return_at' => $at->addDay()->format('Y-m-d\TH:i'),
            'from' => 'Bahrain airport', 'to' => 'Hilton Khobar', 'notes' => '2 passengers',
        ], $over);
    }

    /**
     * @param  array<string, mixed>  $chat
     */
    private function newChat(array $chat = []): AbdullahWebChat
    {
        $this->chats++;

        return AbdullahWebChat::query()->create(array_merge([
            'token' => str_pad((string) $this->chats, 48, 'n', STR_PAD_LEFT),
            'language' => 'en',
            'last_customer_at' => Carbon::now()->subMinute(),
        ], $chat));
    }

    /**
     * @param  array<string, mixed>  $trip
     * @param  array<string, mixed>  $chat
     * @return array{ok: bool, problem: string, booking: ?LimoBooking, priced: array<string, mixed>, approved: bool}
     */
    private function sale(array $trip = [], array $chat = []): array
    {
        $result = app(WebBooking::class)->register($this->newChat($chat), [WebTrip::fromInput($this->khobarOneWay($trip))], 'Sara Ali', '+973 3300 1122', 'sara@example.test', 'One way to Khobar, sedan.');
        $this->assertTrue($result['ok']);
        $this->assertInstanceOf(LimoBooking::class, $result['booking']);

        return $result;
    }

    private function state(LimoBooking $booking): ?string
    {
        $state = $booking->refresh()->getAttribute('abdullah_state');

        return is_string($state) ? $state : null;
    }

    public function test_the_night_is_midnight_up_to_six_in_company_time_not_server_time(): void
    {
        // 23:59:59, 00:00, 05:59:59 and 06:00 in Bahrain, given as UTC instants.
        $this->assertFalse(WebBooking::isNight(Carbon::parse('2026-12-19 20:59:59', 'UTC')));
        $this->assertTrue(WebBooking::isNight(Carbon::parse('2026-12-19 21:00:00', 'UTC')));
        $this->assertTrue(WebBooking::isNight(Carbon::parse('2026-12-20 02:59:59', 'UTC')));
        $this->assertFalse(WebBooking::isNight(Carbon::parse('2026-12-20 03:00:00', 'UTC')));
        // Noon in Bahrain is 09:00 UTC; 03:00 in Bahrain is midnight UTC.
        $this->assertFalse(WebBooking::isNight(Carbon::parse('2026-12-20 12:00:00', 'Asia/Bahrain')));
        $this->assertTrue(WebBooking::isNight(Carbon::parse('2026-12-20 00:00:00', 'UTC')));
    }

    public function test_a_normal_price_sale_is_approved_only_inside_the_night_window(): void
    {
        $this->portalUp();

        $expected = ['23:59' => WebBooking::PENDING, '00:00' => WebBooking::APPROVED, '05:59' => WebBooking::APPROVED, '06:00' => WebBooking::PENDING, '14:30' => WebBooking::PENDING];
        foreach ($expected as $time => $state) {
            $this->bahrainTime($time . ':00');
            $result = $this->sale();

            $this->assertSame(40.0, (float) $result['priced']['total']);
            $this->assertSame($state, $this->state($result['booking']), 'A normal-price sale at ' . $time . ' Bahrain time.');
            $this->assertSame($state === WebBooking::APPROVED, $result['approved']);
        }
    }

    public function test_only_the_plain_list_price_is_approved_at_night(): void
    {
        $this->portalUp();
        $this->bahrainTime('02:00:00');

        // The plain list fare, extra hours at the list rate included: approved.
        $this->assertSame(WebBooking::APPROVED, $this->state($this->sale()['booking']));
        $chauffeur = $this->sale(['service' => 'chauffeur', 'option' => 'h8', 'extra_hours' => 2, 'to' => '']);
        $this->assertSame(114.0, (float) $chauffeur['priced']['total']);
        $this->assertSame(WebBooking::APPROVED, $this->state($chauffeur['booking']));

        // Every price that is not the plain list price waits for a person.
        $round = $this->sale(['round_trip' => true]);
        $this->assertSame(72.0, (float) $round['priced']['total']);
        $this->assertSame(WebBooking::PENDING, $this->state($round['booking']), 'The round-trip price is a discounted price.');

        $first = $this->sale([], ['first_trip_given' => true]);
        $this->assertSame(36.0, (float) $first['priced']['total']);
        $this->assertSame(WebBooking::PENDING, $this->state($first['booking']), 'The first-trip 10%.');

        $extra = $this->sale([], ['extra_given' => true]);
        $this->assertSame(WebBooking::PENDING, $this->state($extra['booking']), 'The extra step.');
        $this->assertFalse($extra['approved']);

        // Something in the chat was not routine: he asked the team, or passed it on before.
        $asking = $this->newChat();
        AbdullahWebQuestion::query()->create(['chat_id' => $asking->id, 'question' => 'Can a name sign be added?']);
        $asked = app(WebBooking::class)->register($asking, [WebTrip::fromInput($this->khobarOneWay())], 'Sara Ali', '+973 3300 1122', 'sara@example.test', 'One way.');
        $this->assertSame(WebBooking::PENDING, $this->state($asked['booking']), 'He asked the team something in this chat.');

        $handed = $this->sale([], ['handover_reason' => 'extra stop']);
        $this->assertSame(WebBooking::PENDING, $this->state($handed['booking']), 'The chat was passed to the team before.');

        // A website offer on the service is a discounted price too.
        PricingOffer::query()->updateOrCreate(['service_id' => 'ksa'], ['active' => true, 'percent' => 10]);
        $offer = $this->sale();
        $this->assertLessThan(40.0, (float) $offer['priced']['total'], 'The offer must have changed the price for this check to mean anything.');
        $this->assertSame(WebBooking::PENDING, $this->state($offer['booking']), 'A website offer.');
    }

    public function test_his_own_approval_does_everything_a_persons_does_and_is_recorded_as_his(): void
    {
        $this->portalUp();
        $this->bahrainTime('01:15:00');

        $booking = $this->sale()['booking'];
        $this->assertSame(WebBooking::APPROVED, $this->state($booking));

        // The booking is a real trip now: invoice, payment link, the customer's message.
        $this->assertSame(1, $booking->invoices()->count());
        $link = LimoPaymentLink::query()->where('booking_id', $booking->id)->sole();
        $this->assertNull($link->created_by_user_id, 'No person made this link, and no user row is faked.');
        $this->assertSame(40.0, round((float) $link->amount, 3));

        $chat = AbdullahWebChat::query()->findOrFail($booking->getAttribute('abdullah_chat_id'));
        $this->assertNotNull($chat->link_sent_at);
        $said = $chat->messages()->where('role', AbdullahWebMessage::ROLE_TEAM)->sole();
        $this->assertStringContainsString('approved', (string) $said->body);
        $this->assertStringContainsString('service-order/', (string) $said->link);

        // Recorded as Abdullah's, by nobody's user.
        $this->assertSame('Abdullah (website)', $booking->prepared_by);
        $this->assertStringContainsString('APPROVED BY ABDULLAH AT NIGHT', (string) $booking->notes);
        $this->assertStringNotContainsString('waiting for team approval', (string) $booking->notes);
        $log = ActivityLog::query()->where('subject_id', $booking->id)->where('description', 'like', '%approved by Abdullah at night%')->sole();
        $this->assertNull($log->user_id);

        // The chasing of an unpaid link applies as for any approved sale.
        Carbon::setTestNow(Carbon::now()->addMinutes(6));
        app(WebFollowUp::class)->run();
        Mail::assertSent(WebCustomerMail::class, fn (WebCustomerMail $m): bool => $m->hasTo('sara@example.test') && $m->link !== '');
    }

    public function test_operations_are_told_at_once_by_email_and_in_the_box(): void
    {
        $this->portalUp();
        $ops = User::factory()->create(['name' => 'Ali Ops', 'trip_reminders' => true]);
        $outsider = User::factory()->create(['name' => 'Cashier']);
        $this->bahrainTime('03:00:00');

        $booking = $this->sale()['booking'];

        Mail::assertSent(WebTeamMail::class, 1);
        Mail::assertSent(WebTeamMail::class, fn (WebTeamMail $m): bool => $m->hasTo(Abdullah::DEFAULT_OPS_EMAIL)
            && $m->hasCc('info@wanaanbahrain.com')
            && str_contains($m->subjectLine, 'Abdullah approved booking ' . $booking->reference . ' at night')
            && str_contains($m->subjectLine, 'assign a driver and car')
            && str_contains($m->url, '/app/limousine/booking/' . $booking->id));
        Mail::assertNotSent(WebTeamMail::class, fn (WebTeamMail $m): bool => str_contains($m->subjectLine, 'please approve'));

        foreach ([$this->owner, $ops] as $user) {
            $message = AbdullahMessage::query()->where('user_id', $user->id)->where('kind', 'web_night')->sole();
            $this->assertSame((string) $booking->reference, $message->facts['reference']);
        }
        $this->assertSame(0, AbdullahMessage::query()->where('user_id', $outsider->id)->count());
        $this->assertSame(0, AbdullahMessage::query()->where('kind', 'web_booking')->count(), 'Nobody is asked to approve what is already approved.');

        // The box words say what to do, in plain sentences when Claude is not used.
        $text = app(\App\Erp\Abdullah\TemplateVoice::class)->write('en', 'web_night', ['reference' => 'LB/1', 'customer' => 'Sara', 'amount' => 'BD 40'], 'Ali');
        $this->assertStringContainsString('assign a driver and a car', $text);
    }

    public function test_the_operations_address_is_the_owners_setting(): void
    {
        $this->portalUp();
        Setting::set('abdullah.ops_email', 'night-desk@example.test');
        $this->bahrainTime('03:00:00');

        $this->sale();

        Mail::assertSent(WebTeamMail::class, fn (WebTeamMail $m): bool => $m->hasTo('night-desk@example.test') && str_contains($m->subjectLine, 'at night'));
    }

    public function test_a_night_approval_that_fails_stays_pending_and_the_team_is_told(): void
    {
        // The website does not answer: the payment link cannot be made.
        Http::fake(['wanaan-bh.com/*' => static fn () => throw new RuntimeException('portal down')]);
        $this->bahrainTime('02:30:00');

        $result = $this->sale();
        $booking = $result['booking'];

        $this->assertFalse($result['approved']);
        $this->assertSame(WebBooking::PENDING, $this->state($booking));
        // Nothing half-done is left behind.
        $this->assertSame(0, $booking->invoices()->count());
        $this->assertSame(0, LimoPaymentLink::query()->where('booking_id', $booking->id)->count());
        $this->assertStringContainsString('waiting for team approval', (string) $booking->notes);
        $chat = AbdullahWebChat::query()->findOrFail($booking->getAttribute('abdullah_chat_id'));
        $this->assertNull($chat->link_sent_at);
        $this->assertSame(0, $chat->messages()->where('role', AbdullahWebMessage::ROLE_TEAM)->count(), 'The customer is not told it is approved.');

        // The team is told it is still waiting, and why.
        Mail::assertSent(WebTeamMail::class, 1);
        Mail::assertSent(WebTeamMail::class, fn (WebTeamMail $m): bool => $m->hasTo('info@wanaanbahrain.com')
            && str_contains($m->subjectLine, 'please approve')
            && str_contains($m->subjectLine, 'could not approve it himself tonight')
            && str_contains($m->intro, 'STILL WAITING')
            && str_contains($m->intro, 'payment link could not be created'));
        $this->assertSame(1, AbdullahMessage::query()->where('user_id', $this->owner->id)->where('kind', 'web_booking')->count());
        $this->assertSame(0, AbdullahMessage::query()->where('kind', 'web_night')->count());
        $this->assertTrue(ActivityLog::query()->where('subject_id', $booking->id)->where('description', 'like', '%could not approve his sale at night%')->exists());

        // It is on the approvals list for a person, and a person can still approve it.
        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->portalUp();
        Livewire::actingAs($this->owner)->test(AbdullahApprovals::class)->call('approve', $booking->id)->assertSee('payment link was sent');
        $this->assertSame(WebBooking::APPROVED, $this->state($booking));
        $this->assertSame(1, LimoPaymentLink::query()->where('booking_id', $booking->id)->count());
    }

    public function test_a_website_that_refuses_the_link_also_leaves_it_pending(): void
    {
        Http::fake(['wanaan-bh.com/*' => Http::response(['error' => 'no'], 500)]);
        $this->bahrainTime('04:00:00');

        $result = $this->sale();

        $this->assertFalse($result['approved']);
        $this->assertSame(WebBooking::PENDING, $this->state($result['booking']));
        $this->assertSame(0, LimoPaymentLink::query()->count());
        Mail::assertSent(WebTeamMail::class, fn (WebTeamMail $m): bool => str_contains($m->subjectLine, 'could not approve it himself tonight'));
    }

    public function test_a_person_and_abdullah_cannot_both_approve_the_same_sale(): void
    {
        $this->portalUp();
        $this->bahrainTime('01:00:00');
        $booking = $this->sale()['booking'];
        $this->assertSame(WebBooking::APPROVED, $this->state($booking));

        // A person presses Approve on a copy of the booking read while it was still waiting.
        $stale = LimoBooking::query()->findOrFail($booking->id);
        $stale->setRawAttributes(array_merge($stale->getAttributes(), ['abdullah_state' => WebBooking::PENDING]), true);
        $again = app(WebBooking::class)->approve($stale, $this->owner);
        $this->assertFalse($again['ok']);
        $this->assertFalse(app(WebBooking::class)->approveByAbdullah($stale)['ok']);
        $this->assertFalse(app(WebBooking::class)->reject($stale, $this->owner, 'too late'));

        $this->assertSame(WebBooking::APPROVED, $this->state($booking));
        $this->assertSame(1, LimoPaymentLink::query()->where('booking_id', $booking->id)->count());
        $this->assertSame(1, $booking->invoices()->count());
        $this->assertSame(1, AbdullahWebMessage::query()->where('role', AbdullahWebMessage::ROLE_TEAM)->count());
        $this->assertSame(0, $booking->legs()->where('status', \Modules\Limousine\Models\LimoLeg::STATUS_CANCELLED)->count());
    }

    public function test_the_owner_can_switch_the_night_approval_off(): void
    {
        $this->portalUp();
        Setting::set('abdullah.web.night_approval', false);
        $this->bahrainTime('02:00:00');

        $result = $this->sale();

        $this->assertSame(WebBooking::PENDING, $this->state($result['booking']));
        Mail::assertSent(WebTeamMail::class, fn (WebTeamMail $m): bool => str_ends_with($m->subjectLine, 'please approve'));
    }

    public function test_a_flood_of_night_sales_stops_at_the_nightly_limit(): void
    {
        $this->portalUp();
        $this->bahrainTime('02:00:00');

        for ($i = 0; $i < WebBooking::NIGHT_MAX_APPROVALS; $i++) {
            $this->assertTrue($this->sale()['approved']);
        }

        $over = $this->sale();
        $this->assertFalse($over['approved']);
        $this->assertSame(WebBooking::PENDING, $this->state($over['booking']));
        Mail::assertSent(WebTeamMail::class, fn (WebTeamMail $m): bool => str_contains($m->intro, 'limit of ' . WebBooking::NIGHT_MAX_APPROVALS));
    }

    public function test_the_customer_is_told_confirmed_only_when_it_really_is(): void
    {
        $this->portalUp();
        $brain = new NightScriptedBrain();
        $this->app->instance(Brain::class, $brain);
        $path = '/api/v1/workspaces/' . app(WorkspaceManager::class)->ensureMain()->id . '/abdullah/chat';

        $book = function (string $visitor) use ($brain, $path): array {
            $input = [
                'trips' => [$this->khobarOneWay()], 'customer_name' => 'Sara Ali', 'customer_phone' => '+973 3300 1122',
                'customer_email' => 'sara@example.test', 'summary' => 'One way airport to Khobar, sedan, BD 40.',
            ];
            $brain->toolResults = [];
            $brain->queue(new BrainReply('tool_use', '', [['id' => 't1', 'name' => 'register_booking', 'input' => $input]], [['type' => 'tool_use', 'id' => 't1', 'name' => 'register_booking', 'input' => $input]]));
            $brain->queue(new BrainReply('end_turn', 'Done.', [], []));

            $raw = (string) json_encode(['message' => 'Yes book it', 'visitor' => $visitor]);
            $ts = (string) time();
            $json = $this->call('POST', $path, [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_' . str_replace('-', '_', strtoupper(PortalSignature::TIMESTAMP_HEADER)) => $ts,
                'HTTP_' . str_replace('-', '_', strtoupper(PortalSignature::SIGNATURE_HEADER)) => PortalSignature::signRequest('POST', $path, $raw, $ts, self::SECRET),
            ], $raw)->assertOk()->json();

            return ['json' => $json, 'tool' => (string) json_encode($brain->toolResults)];
        };

        // In the day: registered, waiting for the team, no link in the chat.
        $this->bahrainTime('15:00:00');
        $day = $book('day');
        $this->assertStringContainsString('waiting_for_the_team', $day['tool']);
        $this->assertStringContainsString('NOT confirmed yet', $day['tool']);
        $this->assertStringNotContainsString('AND CONFIRMED', $day['tool']);
        $this->assertSame([], array_values(array_filter($day['json']['messages'], static fn (array $m): bool => ($m['link'] ?? null) !== null)));

        // At night: confirmed, and the payment link is in the same answer, before his words.
        $this->bahrainTime('02:00:00');
        $night = $book('night');
        $this->assertStringContainsString('"status":"confirmed"', str_replace('\\"', '"', $night['tool']));
        $this->assertStringContainsString('AND CONFIRMED', $night['tool']);
        $this->assertStringNotContainsString('waiting_for_the_team', $night['tool']);
        $roles = array_column($night['json']['messages'], 'role');
        $this->assertSame([AbdullahWebMessage::ROLE_TEAM, AbdullahWebMessage::ROLE_ABDULLAH], $roles);
        $this->assertStringContainsString('service-order/', (string) $night['json']['messages'][0]['link']);

        // At night but the link fails: he must NOT be told it is confirmed.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['wanaan-bh.com/*' => Http::response([], 500)]);
        $failed = $book('night-failed');
        $this->assertStringContainsString('waiting_for_the_team', $failed['tool']);
        $this->assertStringNotContainsString('AND CONFIRMED', $failed['tool']);

        // His standing instructions allow "confirmed" only on that answer.
        $this->assertStringContainsString('unless register_booking answered with status confirmed', $brain->lastSystem);
    }
}

/** Answers from a script and remembers what the tools told it. */
final class NightScriptedBrain implements Brain
{
    public string $lastSystem = '';

    /** @var list<mixed> */
    public array $toolResults = [];

    /** @var list<BrainReply> */
    private array $script = [];

    public function queue(BrainReply $reply): void
    {
        $this->script[] = $reply;
    }

    public function respond(string $apiKey, string $model, string $system, array $messages, array $tools): BrainReply
    {
        $this->lastSystem = $system;
        $last = end($messages);
        if (is_array($last) && is_array($last['content'] ?? null)) {
            $this->toolResults[] = $last['content'];
        }

        return array_shift($this->script) ?? new BrainReply('end_turn', 'OK', [], []);
    }
}
