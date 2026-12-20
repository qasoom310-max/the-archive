<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Erp\Modules\ModuleManager;
use App\Erp\Settings\Setting;
use App\Erp\Tenancy\WorkspaceManager;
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
use Modules\Limousine\AbdullahWeb\WebPricing;
use Modules\Limousine\AbdullahWeb\WebTeamMail;
use Modules\Limousine\AbdullahWeb\WebTrip;
use Modules\Limousine\Livewire\AbdullahApprovals;
use Modules\Limousine\Models\AbdullahWebChat;
use Modules\Limousine\Models\AbdullahWebMessage;
use Modules\Limousine\Models\AbdullahWebQuestion;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Models\LimoPortalConfiguration;
use Modules\Limousine\Support\PortalSignature;
use Modules\WhatsApp\Assistant\Brain\Brain;
use Modules\WhatsApp\Assistant\Brain\BrainReply;
use Modules\WhatsApp\Models\AssistantConfiguration;
use Tests\TestCase;

/**
 * Abdullah on wanaan-bh.com. The AI is a scripted brain; what is under test
 * is everything the ERP decides: signing, limits, prices and discounts, the
 * pending booking, approval, the follow-up emails and the 3-day clean-up.
 */
final class AbdullahWebChatTest extends TestCase
{
    use DatabaseMigrations;

    private const SECRET = 'portal-secret';

    private string $path = '';

    private WebScriptedBrain $brain;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        app(ModuleManager::class)->install('limousine');
        app(ModuleManager::class)->install('whatsapp');
        Artisan::call('pricing:seed');

        $this->path = '/api/v1/workspaces/' . app(WorkspaceManager::class)->ensureMain()->id . '/abdullah/chat';
        $this->owner = User::factory()->create(['is_admin' => true, 'is_super_admin' => true, 'email' => 'owner@example.test']);

        LimoPortalConfiguration::query()->create(['portal_url' => 'https://wanaan-bh.com', 'shared_secret' => self::SECRET, 'enabled' => true]);
        AssistantConfiguration::query()->create(['ai_api_key' => 'sk-test', 'ai_model' => 'claude-opus-5', 'enabled' => true]);
        Setting::set('abdullah.web.enabled', true);
        // These are the daytime rules: a sale waits for a person. At night
        // Abdullah approves his own sale (AbdullahNightApprovalTest), so
        // with the night rule left on these tests failed whenever they ran
        // between midnight and 6 on the test clock, and stopped the upload.
        Setting::set('abdullah.web.night_approval', false);

        $this->brain = new WebScriptedBrain();
        $this->app->instance(Brain::class, $this->brain);

        Mail::fake();
        Http::fake(['wanaan-bh.com/*' => Http::response(['url' => 'https://wanaan-bh.com/service-order/tok123', 'token' => 'tok123'])]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function chat(array $body, ?string $secret = null): \Illuminate\Testing\TestResponse
    {
        $raw = (string) json_encode($body);
        $ts = (string) time();

        return $this->call('POST', $this->path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_' . str_replace('-', '_', strtoupper(PortalSignature::TIMESTAMP_HEADER)) => $ts,
            'HTTP_' . str_replace('-', '_', strtoupper(PortalSignature::SIGNATURE_HEADER)) => PortalSignature::signRequest('POST', $this->path, $raw, $ts, $secret ?? self::SECRET),
        ], $raw);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function tool(string $name, array $input, string $id = 't1'): BrainReply
    {
        return new BrainReply('tool_use', '', [['id' => $id, 'name' => $name, 'input' => $input]], [['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function khobarRoundTrip(): array
    {
        $at = CarbonImmutable::now('Asia/Bahrain')->addDays(2)->setTime(9, 0);

        return [
            'service' => 'ksa', 'car' => 'sedan', 'option' => 'khobar', 'round_trip' => true,
            'pickup_at' => $at->format('Y-m-d\TH:i'), 'return_at' => $at->addDay()->format('Y-m-d\TH:i'),
            'from' => 'Bahrain airport', 'to' => 'Hilton Khobar', 'notes' => '2 passengers, 2 bags',
        ];
    }

    public function test_only_a_signed_request_from_the_website_is_answered(): void
    {
        $this->chat(['message' => 'hi'], 'wrong-secret')->assertStatus(401);
        $this->postJson($this->path, ['message' => 'hi'])->assertStatus(401);

        $other = str_replace('/workspaces/', '/workspaces/9', $this->path);
        $this->postJson($other, ['message' => 'hi'])->assertStatus(401);

        $this->assertSame(0, $this->brain->calls);
    }

    public function test_switched_off_it_only_offers_whatsapp(): void
    {
        Setting::set('abdullah.web.enabled', false);

        $json = $this->chat(['message' => 'How much to Khobar?'])->assertOk()->json();

        $this->assertSame('off', $json['status']);
        $this->assertStringContainsString('wa.me/97339991869', (string) $json['messages'][0]['link']);
        $this->assertSame(0, $this->brain->calls);
    }

    public function test_prices_follow_the_owners_ladder(): void
    {
        $pricing = app(WebPricing::class);
        $oneWay = WebTrip::fromInput(['service' => 'ksa', 'car' => 'sedan', 'option' => 'khobar']);
        $round = WebTrip::fromInput(['service' => 'ksa', 'car' => 'sedan', 'option' => 'khobar', 'round_trip' => true]);
        $chauffeur = WebTrip::fromInput(['service' => 'chauffeur', 'car' => 'sedan', 'option' => 'h8', 'extra_hours' => 2]);

        $this->assertSame(40.0, $pricing->price([$oneWay], false, false)['total']);
        // Saudi routes carry the round-trip discount in the fare table: 40 × 1.8.
        $this->assertSame(72.0, $pricing->price([$round], false, false)['total']);
        $this->assertSame(8.0, $pricing->price([$round], false, false)['round_trip_saving']);
        // First trip: another 10% → 64.8.
        $this->assertSame(64.8, $pricing->price([$round], true, false)['total']);

        // Chauffeur 8 h (90) + 2 extra hours at the ERP rate (12) = 114.
        $plain = $pricing->price([$chauffeur], false, false);
        $this->assertSame(114.0, $plain['total']);
        // The one extra step: extra hours drop to the owner's floor (10) and 10% off the rest.
        $extra = $pricing->price([$chauffeur], false, true);
        $this->assertSame(round(114 - 4 - 11.0, 3), $extra['total']);

        // Several trips are priced together; a trip with no fare blocks the price.
        $this->assertSame(154.0, $pricing->price([$oneWay, $chauffeur], false, false)['total']);
        $this->assertFalse($pricing->price([WebTrip::fromInput(['service' => 'ksa', 'car' => 'sedan', 'option' => 'mars'])], false, false)['ok']);
    }

    public function test_a_chat_registers_a_round_trip_waiting_for_the_team(): void
    {
        $trip = $this->khobarRoundTrip();
        $this->brain->queue($this->tool('get_price', ['trips' => [$trip]]));
        $this->brain->queue(new BrainReply('end_turn', 'Sedan BD 72 for both ways.', [], []));
        $first = $this->chat(['message' => 'Airport to Khobar and back please', 'visitor' => 'v1'])->assertOk()->json();
        $this->assertStringContainsString('72', (string) json_encode($this->brain->toolResults));

        $this->brain->queue($this->tool('register_booking', [
            'trips' => [$trip], 'customer_name' => 'Sara Ali', 'customer_phone' => '+973 3300 1122',
            'customer_email' => 'sara@example.test', 'summary' => 'Round trip airport ⇄ Khobar, sedan, BD 72.',
        ]));
        $this->brain->queue(new BrainReply('end_turn', 'Registered! The team confirms shortly.', [], []));
        $this->chat(['token' => $first['token'], 'message' => 'Yes book it. Sara Ali, +973 3300 1122, sara@example.test', 'visitor' => 'v1'])->assertOk();

        $booking = LimoBooking::query()->where('abdullah_state', WebBooking::PENDING)->firstOrFail();
        $this->assertSame(72.0, round((float) $booking->amount, 3));
        $legs = $booking->legs()->orderBy('sequence')->get();
        $this->assertCount(2, $legs);
        $this->assertSame('Hilton Khobar', $legs[1]->from_location);
        $this->assertSame('Bahrain airport', $legs[1]->to_location);
        $this->assertSame(0, $booking->invoices()->count(), 'No invoice until the team approves.');
        Mail::assertSent(WebTeamMail::class, fn (WebTeamMail $m): bool => $m->hasTo('info@wanaanbahrain.com') && str_contains($m->summary, 'Khobar'));

        $chat = AbdullahWebChat::query()->firstOrFail();
        $this->assertSame(AbdullahWebChat::STATUS_BOOKED, $chat->status);
    }

    public function test_approval_sends_the_link_then_emails_then_chases_the_team(): void
    {
        $booking = $this->pendingBooking();

        Livewire::actingAs($this->owner)->test(AbdullahApprovals::class)
            ->assertSee("Abdullah's sale")
            ->call('approve', $booking->id)
            ->assertSee('payment link was sent');

        $booking->refresh();
        $this->assertSame(WebBooking::APPROVED, $booking->getAttribute('abdullah_state'));
        $this->assertSame(1, LimoPaymentLink::query()->where('booking_id', $booking->id)->count());
        $chat = AbdullahWebChat::query()->firstOrFail();
        $this->assertTrue($chat->messages()->where('role', AbdullahWebMessage::ROLE_TEAM)->where('link', 'like', 'https://wanaan-bh.com/service-order/%')->exists());

        Carbon::setTestNow(Carbon::now()->addMinutes(4));
        app(WebFollowUp::class)->run();
        Mail::assertNotSent(WebCustomerMail::class);

        Carbon::setTestNow(Carbon::now()->addMinutes(2));
        app(WebFollowUp::class)->run();
        Mail::assertSent(WebCustomerMail::class, fn (WebCustomerMail $m): bool => $m->hasTo('sara@example.test') && $m->link !== '');

        Carbon::setTestNow(Carbon::now()->addMinutes(60));
        app(WebFollowUp::class)->run();
        app(WebFollowUp::class)->run();
        Mail::assertSent(WebTeamMail::class, fn (WebTeamMail $m): bool => str_contains($m->subjectLine, 'not paid after 1 hour'));
        $this->assertSame(1, Mail::sent(WebTeamMail::class, fn (WebTeamMail $m): bool => str_contains($m->subjectLine, 'not paid'))->count());
        Carbon::setTestNow();
    }

    public function test_declining_cancels_the_trips_and_tells_the_customer(): void
    {
        $booking = $this->pendingBooking();

        Livewire::actingAs($this->owner)->test(AbdullahApprovals::class)
            ->call('startDecline', $booking->id)
            ->set('reason', 'no car that day')
            ->call('decline');

        $this->assertSame(WebBooking::REJECTED, $booking->refresh()->getAttribute('abdullah_state'));
        $this->assertSame(0, $booking->legs()->where('status', '!=', LimoLeg::STATUS_CANCELLED)->count());
        $this->assertTrue(AbdullahWebMessage::query()->where('body', 'like', '%no car that day%')->where('link', 'like', '%wa.me%')->exists());
    }

    public function test_only_staff_who_may_change_bookings_see_approvals(): void
    {
        $this->pendingBooking();
        $clerk = User::factory()->create();

        Livewire::actingAs($clerk)->test(AbdullahApprovals::class)->assertDontSee("Abdullah's sale");
    }

    public function test_a_hand_over_carries_the_contact_details_to_the_team(): void
    {
        $this->brain->queue($this->tool('hand_over', [
            'reason' => 'self-drive rental', 'summary' => 'Wants a car without driver for 3 days.',
            'customer_name' => 'Omar Saleh', 'customer_phone' => '+973 3911 2233', 'customer_email' => 'omar@example.test',
        ]));
        $this->brain->queue(new BrainReply('end_turn', 'The team will contact you.', [], []));

        $json = $this->chat(['message' => 'I want to rent a car'])->assertOk()->json();

        $chat = AbdullahWebChat::query()->firstOrFail();
        $this->assertSame('+973 3911 2233', $chat->customer_phone);
        $this->assertStringContainsString('wa.me', (string) end($json['messages'])['link']);
        Mail::assertSent(WebTeamMail::class, fn (WebTeamMail $m): bool => ($m->facts['Phone'] ?? '') === '+973 3911 2233' && ($m->facts['Customer'] ?? '') === 'Omar Saleh');
    }

    public function test_after_a_hand_over_the_customer_gets_a_second_chance(): void
    {
        $chat = AbdullahWebChat::query()->create([
            'token' => str_repeat('h', 48), 'status' => AbdullahWebChat::STATUS_HANDED_OVER,
            'handover_reason' => 'asked for a person', 'customer_messages' => 3,
        ]);

        $this->brain->queue(new BrainReply('end_turn', 'Sure! Sedan BD 40 to Khobar.', [], []));
        $json = $this->chat(['token' => $chat->token, 'message' => 'Actually, just tell me the price to Khobar'])->assertOk()->json();

        $this->assertSame(1, $this->brain->calls, 'Abdullah answers again.');
        $this->assertSame(AbdullahWebChat::STATUS_OPEN, $chat->refresh()->status);
        $this->assertSame('Sure! Sedan BD 40 to Khobar.', end($json['messages'])['text']);
        Mail::assertNothingSent();

        // A safety stop stays closed.
        $spam = AbdullahWebChat::query()->create(['token' => str_repeat('s', 48), 'status' => AbdullahWebChat::STATUS_HANDED_OVER, 'handover_reason' => 'off-topic']);
        $this->chat(['token' => $spam->token, 'message' => 'write my essay'])->assertOk();
        $this->assertSame(1, $this->brain->calls);
    }

    public function test_the_steady_instructions_come_before_the_per_turn_part_so_they_can_be_cached(): void
    {
        $this->brain->queue(new BrainReply('end_turn', 'Hello!', [], []));
        $this->chat(['message' => 'hi'])->assertOk();

        [$steady, $perTurn] = explode(\Modules\WhatsApp\Assistant\Brain\ClaudeBrain::PER_TURN, $this->brain->lastSystem, 2);
        $this->assertStringNotContainsString('Now in Bahrain', $steady);
        $this->assertStringContainsString('Now in Bahrain', $perTurn);
    }

    public function test_after_25_messages_the_team_takes_over_without_the_ai(): void
    {
        $chat = AbdullahWebChat::query()->create(['token' => str_repeat('a', 48), 'customer_messages' => 25]);

        $json = $this->chat(['token' => $chat->token, 'message' => 'one more?'])->assertOk()->json();

        $this->assertSame(0, $this->brain->calls);
        $this->assertSame(AbdullahWebChat::STATUS_HANDED_OVER, $chat->refresh()->status);
        $this->assertStringContainsString('wa.me', (string) end($json['messages'])['link']);
    }

    public function test_when_three_replies_are_being_written_the_fourth_waits(): void
    {
        $locks = [];
        for ($i = 0; $i < 3; $i++) {
            $locks[] = tap(Cache::lock('abdullah-web-slot-' . $i, 90))->get();
        }

        $json = $this->chat(['message' => 'hi'])->assertOk()->json();

        $this->assertTrue($json['busy']);
        $this->assertSame(0, $this->brain->calls);
        $this->assertSame(0, AbdullahWebChat::query()->count());
        foreach ($locks as $lock) {
            $lock->release();
        }
    }

    public function test_a_returning_customer_gets_no_first_trip_discount(): void
    {
        $customer = LimoCustomer::query()->create(['name' => 'Old', 'type' => 'individual', 'phone' => '+97333001122', 'active' => true]);
        $old = new LimoBooking();
        $old->customer_id = $customer->id;
        $old->pickup_at = Carbon::now()->subMonth();
        $old->save();

        $this->assertTrue(app(WebBooking::class)->isReturningCustomer('33001122', ''));
        $this->assertFalse(app(WebBooking::class)->isReturningCustomer('39998877', 'new@example.test'));
    }

    public function test_a_reviewer_answers_his_question_straight_from_the_abdullah_box(): void
    {
        $mac = User::factory()->create(['name' => 'Mac Santos']);
        $via = User::factory()->create(['name' => 'Via Cruz']);
        $other = User::factory()->create(['name' => 'Ali Hasan']);

        $this->brain->queue($this->tool('ask_the_team', ['question' => 'Do you have a baby seat for a 1-year-old?']));
        $this->brain->queue(new BrainReply('end_turn', 'The team will confirm that for you.', [], []));
        $this->chat(['message' => 'Baby seat for my 1 year old?'])->assertOk();

        $question = AbdullahWebQuestion::query()->firstOrFail();
        // The owner, Mac and Via are asked in their box; nobody else.
        foreach ([$this->owner, $mac, $via] as $reviewer) {
            $this->assertTrue(\App\Models\AbdullahMessage::query()->where('user_id', $reviewer->id)->where('kind', 'web_question')->exists());
        }
        $this->assertFalse(\App\Models\AbdullahMessage::query()->where('user_id', $other->id)->where('kind', 'web_question')->exists());

        $message = \App\Models\AbdullahMessage::query()->where('user_id', $mac->id)->where('kind', 'web_question')->firstOrFail();
        $message->forceFill(['body' => 'A customer asked: baby seat?'])->save();
        Livewire::actingAs($mac)->test(\App\Livewire\Abdullah\Box::class)
            ->set('open', true)
            ->assertSee('Teach Abdullah')
            ->set('answers.' . $message->id, 'Yes, free, for ages 0-4.')
            ->call('answerQuestion', $message->id);

        $this->assertSame('Yes, free, for ages 0-4.', $question->refresh()->answer);
        $this->assertSame($mac->id, $question->answered_by);

        $this->brain->queue(new BrainReply('end_turn', 'Yes!', [], []));
        $this->chat(['message' => 'baby seat?'])->assertOk();
        $this->assertStringContainsString('Yes, free, for ages 0-4', $this->brain->lastSystem);
    }

    public function test_a_reviewers_comment_becomes_a_lesson_he_follows(): void
    {
        $via = User::factory()->create(['name' => 'Via Cruz']);
        $chat = AbdullahWebChat::query()->create(['token' => str_repeat('c', 48), 'customer_name' => 'Sara']);
        $chat->say('customer', 'Vito for 2 people to Dammam?');

        Livewire::actingAs($via)->test(\Modules\Limousine\Livewire\AbdullahReview::class)
            ->assertSee('Sara')
            ->set('comments.' . $chat->id, 'For 2 people offer the sedan first, then the Vito.')
            ->call('comment', $chat->id);

        $lesson = \Modules\Limousine\Models\AbdullahWebLesson::query()->firstOrFail();
        $this->assertSame($via->id, $lesson->author_id);
        $this->assertTrue($chat->refresh()->saved, 'A chat with a lesson is kept.');

        $this->brain->queue(new BrainReply('end_turn', 'Hello!', [], []));
        $this->chat(['message' => 'hi'])->assertOk();
        $this->assertStringContainsString('offer the sedan first', $this->brain->lastSystem);

        Livewire::actingAs($via)->test(\Modules\Limousine\Livewire\AbdullahReview::class)->call('toggleLesson', $lesson->id);
        $this->brain->queue(new BrainReply('end_turn', 'Hello!', [], []));
        $this->chat(['message' => 'hi again'])->assertOk();
        $this->assertStringNotContainsString('offer the sedan first', $this->brain->lastSystem);
    }

    public function test_the_chat_list_shows_the_last_message_time_not_the_box_checking_for_news(): void
    {
        $this->travelTo(now()->subHours(3));
        $quiet = AbdullahWebChat::query()->create(['token' => str_repeat('q', 48), 'customer_name' => 'Quiet visitor']);
        $quiet->say('customer', 'Price to Khobar?');
        $this->travelBack();

        $recent = AbdullahWebChat::query()->create(['token' => str_repeat('r', 48), 'customer_name' => 'Recent visitor']);
        $recent->say('customer', 'Airport pickup tonight?');

        // The quiet visitor left the page open: the box keeps asking "anything new?".
        $before = $quiet->refresh()->updated_at;
        $this->travel(5)->minutes();
        $this->chat(['token' => str_repeat('q', 48), 'message' => ''])->assertOk();
        $this->assertTrue($quiet->refresh()->updated_at->equalTo($before), 'Checking for news is not an update.');
        $this->assertNotNull($quiet->last_seen_at);

        Livewire::actingAs(User::factory()->create(['name' => 'Via Cruz']))->test(\Modules\Limousine\Livewire\AbdullahReview::class)
            ->assertSeeInOrder(['Recent visitor', 'Quiet visitor'])
            ->assertSee('3 hours ago');
    }

    public function test_only_the_reviewers_open_abdullahs_chats(): void
    {
        // Installing a module inside a test does not load its routes.
        \Illuminate\Support\Facades\Route::middleware('web')->group(base_path('Modules/Limousine/routes/web.php'));
        $clerk = User::factory()->create(['name' => 'Ali Hasan', 'is_admin' => true]);
        $this->actingAs($clerk)->get('/app/limousine/abdullah')->assertForbidden();
        $this->actingAs($this->owner)->get('/app/limousine/abdullah')->assertOk();

        // The owner can change who reviews; then Ali gets in.
        Livewire::actingAs($this->owner)->test(\App\Livewire\Settings\AbdullahWebsite::class)
            ->set('reviewers', [(string) $clerk->id])
            ->call('saveReviewers');
        $this->actingAs($clerk)->get('/app/limousine/abdullah')->assertOk();
        $this->actingAs(User::factory()->create(['is_admin' => true]))->get('/app/settings/abdullah/website')->assertForbidden();
    }

    public function test_the_owner_sees_what_the_website_chats_cost(): void
    {
        $this->brain->queue(new BrainReply('end_turn', 'Hello!', [], []));
        $this->chat(['message' => 'hi'])->assertOk();
        \Illuminate\Support\Facades\DB::table('ai_usage')->insert([
            'feature' => 'website', 'model' => 'claude-opus-5', 'input_tokens' => 1000, 'output_tokens' => 100,
            'cache_write_tokens' => 0, 'cache_read_tokens' => 0, 'cost_usd' => 0.5, 'created_at' => Carbon::now(),
        ]);

        Livewire::actingAs($this->owner)->test(\App\Livewire\Settings\AbdullahWebsite::class)
            ->assertSee('What Abdullah costs on the website')
            ->assertSeeHtml('data-cost-today')
            ->assertSee('0.188 BD');
        $this->assertSame(1, \Modules\Limousine\AbdullahWeb\WebSettings::chatsThisMonth());
    }

    public function test_chats_are_cleared_after_three_days_unless_saved(): void
    {
        $old = AbdullahWebChat::query()->create(['token' => str_repeat('o', 48)]);
        $kept = AbdullahWebChat::query()->create(['token' => str_repeat('k', 48), 'saved' => true]);
        $old->say('customer', 'hello');
        AbdullahWebChat::query()->whereKey([$old->id, $kept->id])->update(['updated_at' => Carbon::now()->subDays(4)]);

        app(WebFollowUp::class)->run();

        $this->assertNull(AbdullahWebChat::query()->find($old->id));
        $this->assertSame(0, AbdullahWebMessage::query()->where('chat_id', $old->id)->count());
        $this->assertNotNull(AbdullahWebChat::query()->find($kept->id));
    }

    public function test_driver_reminders_skip_a_sale_still_waiting_for_the_team(): void
    {
        $booking = $this->pendingBooking(CarbonImmutable::now('Asia/Bahrain')->addHours(4));
        \App\Models\AbdullahAlert::query()->delete();

        app(\Modules\Limousine\Services\AbdullahTrips::class)->run();

        $this->assertSame(0, \App\Models\AbdullahAlert::query()->where('kind', 'trip')->count(), 'Pending sale ' . $booking->reference . ' must not be chased.');
    }

    private function pendingBooking(?CarbonImmutable $at = null): LimoBooking
    {
        $chat = AbdullahWebChat::query()->create(['token' => str_repeat('p', 48), 'language' => 'en', 'last_customer_at' => Carbon::now()->subMinute()]);
        $trip = $this->khobarRoundTrip();
        if ($at !== null) {
            $trip['pickup_at'] = $at->format('Y-m-d\TH:i');
            $trip['return_at'] = $at->addDay()->format('Y-m-d\TH:i');
        }

        $result = app(WebBooking::class)->register($chat, [WebTrip::fromInput($trip)], 'Sara Ali', '+973 3300 1122', 'sara@example.test', 'Round trip to Khobar.');
        $this->assertTrue($result['ok']);

        return $result['booking'];
    }
}

/** Answers from a script and remembers what it was given. */
final class WebScriptedBrain implements Brain
{
    public int $calls = 0;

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
        $this->calls++;
        $this->lastSystem = $system;
        $last = end($messages);
        if (is_array($last) && is_array($last['content'] ?? null)) {
            $this->toolResults[] = $last['content'];
        }

        return array_shift($this->script) ?? new BrainReply('end_turn', 'OK', [], []);
    }
}
