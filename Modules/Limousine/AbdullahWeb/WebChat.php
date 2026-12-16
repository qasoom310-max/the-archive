<?php

declare(strict_types=1);

namespace Modules\Limousine\AbdullahWeb;

use App\Erp\Abdullah\Abdullah;
use App\Erp\Ai\AiUsage;
use App\Erp\Pricing\FareCalculator;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Limousine\Models\AbdullahWebChat;
use Modules\Limousine\Models\AbdullahWebMessage;
use Modules\WhatsApp\Assistant\Brain\Brain;
use Modules\WhatsApp\Assistant\Brain\ClaudeBrain;
use Modules\WhatsApp\Models\AssistantConfiguration;
use Throwable;

/**
 * One turn of a website chat. The order of the checks is the safety model:
 * switched off → a slot free (at most {@see WebSettings::MAX_AT_ONCE} AI
 * replies at once, so staff screens never wait) → the chat already with the
 * team → the per-customer message limit → the whole-site daily cap → the AI.
 */
final class WebChat
{
    private const MAX_TOOL_ROUNDS = 6;

    private const HISTORY = 24;

    /** Hand-overs that stay closed: the safety stops. Every other one reopens when the customer writes again. */
    private const FINAL_HANDOVERS = ['message limit reached', 'daily AI cap reached', 'AI not set up', 'spam', 'off-topic'];

    public function __construct(
        private readonly FareCalculator $fares,
        private readonly WebPricing $pricing,
        private readonly WebBooking $bookings,
    ) {}

    /**
     * @return array{busy: bool, token: string, status: string, messages: list<array<string, mixed>>}
     */
    public function handle(string $token, string $text, string $visitor, int $after = 0): array
    {
        $text = trim(mb_substr($text, 0, 1500));

        $chat = $token !== '' ? AbdullahWebChat::query()->where('token', $token)->first() : null;

        // Only looking for new lines (the payment link after approval).
        if ($text === '') {
            if ($chat !== null) {
                // Not an update to the chat: the box asks "anything new?" every few seconds.
                AbdullahWebChat::withoutTimestamps(fn () => $chat->forceFill(['last_seen_at' => Carbon::now()])->save());
            }

            return $this->answer($chat, $after);
        }

        if (! WebSettings::enabled()) {
            return ['busy' => false, 'token' => $chat->token ?? '', 'status' => 'off', 'messages' => [[
                'id' => 0, 'role' => AbdullahWebMessage::ROLE_ABDULLAH,
                'text' => $this->isArabic($text) ? 'هلا! كلمنا على واتساب ونخدمك على طول.' : 'Hello! Please message us on WhatsApp and we will help you right away.',
                'link' => WebSettings::whatsappLink(),
            ]]];
        }

        $slot = $this->takeSlot();
        if ($slot === null) {
            return ['busy' => true, 'token' => $chat->token ?? $token, 'status' => 'busy', 'messages' => []];
        }

        try {
            if ($chat === null) {
                $chat = AbdullahWebChat::query()->create([
                    'token' => Str::random(48),
                    'status' => AbdullahWebChat::STATUS_OPEN,
                    'customer_messages' => 0,
                    'first_trip_given' => false,
                    'extra_given' => false,
                    'saved' => false,
                    'language' => $this->isArabic($text) ? 'ar' : 'en',
                    'visitor_hash' => $visitor !== '' ? hash('sha256', $visitor) : null,
                ]);
                WebSettings::countChat();
            }

            $before = $this->lastId($chat);
            $chat->say(AbdullahWebMessage::ROLE_CUSTOMER, $text);
            $chat->forceFill([
                'language' => $this->isArabic($text) ? 'ar' : 'en',
                'customer_messages' => $chat->customer_messages + 1,
                'last_customer_at' => Carbon::now(),
                'last_seen_at' => Carbon::now(),
            ])->save();

            $this->turn($chat);

            return $this->answer($chat, max($after, $before));
        } finally {
            $slot->release();
        }
    }

    private function turn(AbdullahWebChat $chat): void
    {
        // A customer who writes again after a hand-over gets a second chance:
        // Abdullah picks the chat back up (owner's call — they may still book).
        // Only the safety stops stay closed.
        if ($chat->status === AbdullahWebChat::STATUS_HANDED_OVER) {
            if (in_array($chat->handover_reason, self::FINAL_HANDOVERS, true)) {
                $chat->say(AbdullahWebMessage::ROLE_ABDULLAH, $chat->language === 'ar'
                    ? 'الفريق بيكمل وياك على واتساب، اضغط هنا 👇'
                    : 'The team will continue with you on WhatsApp — tap here 👇', WebSettings::whatsappLink());

                return;
            }
            $chat->forceFill(['status' => $chat->booking_id !== null ? AbdullahWebChat::STATUS_BOOKED : AbdullahWebChat::STATUS_OPEN])->save();
        }

        if ($chat->customer_messages > WebSettings::maxMessages()) {
            $this->handOver($chat, 'message limit reached', '');

            return;
        }

        $abdullah = app(Abdullah::class);
        if ($abdullah->apiKey() === '' || $this->spentTodayBhd() >= WebSettings::dailyCapBhd()) {
            $this->handOver($chat, $abdullah->apiKey() === '' ? 'AI not set up' : 'daily AI cap reached', '');

            return;
        }

        try {
            $this->think($chat, $abdullah->apiKey());
        } catch (Throwable $e) {
            Log::warning('Abdullah web: AI turn failed', ['chat' => $chat->id, 'error' => $e->getMessage()]);
            $this->handOver($chat, 'Abdullah could not answer', '');
        }

        $this->warnOwnerAtHalfCap();
    }

    private function think(AbdullahWebChat $chat, string $apiKey): void
    {
        $brain = app()->bound(Brain::class) ? app(Brain::class) : new ClaudeBrain();
        if ($brain instanceof ClaudeBrain) {
            $brain = $brain->forFeature('website');
        }

        $model = class_exists(AssistantConfiguration::class) ? AssistantConfiguration::current()->model() : 'claude-opus-5';
        $system = WebTools::systemPrompt(
            '+' . WebSettings::whatsapp(),
            \Modules\Limousine\Models\AbdullahWebQuestion::knowledge(),
            \Illuminate\Support\Facades\Schema::hasTable('abdullah_web_lessons') ? \Modules\Limousine\Models\AbdullahWebLesson::knowledge() : '',
        )
            // Everything above is the same for every customer this minute, so
            // it is cached; the time and the counter come after the marker.
            . ClaudeBrain::PER_TURN
            . WebTools::perTurn(
                CarbonImmutable::now('Asia/Bahrain')->format('l j F Y, H:i'),
                max(0, WebSettings::maxMessages() - $chat->customer_messages),
            );
        $messages = $this->history($chat);

        for ($round = 0; $round < self::MAX_TOOL_ROUNDS; $round++) {
            $reply = $brain->respond($apiKey, $model, $system, $messages, WebTools::definitions());

            if (! $reply->wantsTools()) {
                $chat->refresh();
                $text = $reply->text !== '' ? $reply->text : ($chat->language === 'ar' ? 'لحظة وأرجع لك.' : 'One moment please.');
                $link = $chat->status === AbdullahWebChat::STATUS_HANDED_OVER ? WebSettings::whatsappLink() : null;
                $chat->say(AbdullahWebMessage::ROLE_ABDULLAH, $text, $link);

                return;
            }

            $messages[] = ['role' => 'assistant', 'content' => $reply->content];
            $results = [];
            foreach ($reply->toolCalls as $call) {
                $results[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $call['id'],
                    'content' => json_encode($this->tool($chat, $call['name'], $call['input']), JSON_UNESCAPED_UNICODE) ?: '{}',
                ];
            }
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        $this->handOver($chat, 'Abdullah went round in circles', '');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function tool(AbdullahWebChat $chat, string $name, array $input): array
    {
        switch ($name) {
            case 'get_services':
                return ['services' => $this->fares->catalogue()];

            case 'get_price':
                return WebPricing::forModel($this->pricing->price(
                    WebTrip::listFrom($input['trips'] ?? []),
                    (bool) $chat->first_trip_given,
                    (bool) $chat->extra_given,
                ));

            case 'check_first_trip':
                $phone = is_scalar($input['phone'] ?? null) ? (string) $input['phone'] : '';
                $email = is_scalar($input['email'] ?? null) ? (string) $input['email'] : '';
                if (strlen(preg_replace('/\D+/', '', $phone) ?? '') < 7) {
                    return ['ok' => false, 'say' => 'Ask for the full phone number first.'];
                }
                $first = ! $this->bookings->isReturningCustomer($phone, $email);
                $chat->forceFill(['first_trip_given' => $first, 'customer_phone' => $phone, 'customer_email' => $email !== '' ? $email : $chat->customer_email])->save();

                return ['first_trip' => $first, 'say' => $first
                    ? 'First trip: 10% off is now included in get_price.'
                    : 'Not their first trip: no first-trip discount. Do not tell them anything else about their history.'];

            case 'give_extra_discount':
                if ((bool) $chat->extra_given) {
                    return ['ok' => false, 'say' => 'Already given once. The price is final.'];
                }
                $chat->forceFill(['extra_given' => true])->save();

                return ['ok' => true, 'say' => 'Extra discount added. Call get_price again for the new total. This was the last step.'];

            case 'register_booking':
                return $this->registerBooking($chat, $input);

            case 'ask_the_team':
                $question = is_scalar($input['question'] ?? null) ? trim(mb_substr((string) $input['question'], 0, 500)) : '';
                if ($question === '') {
                    return ['ok' => false];
                }
                $open = \Modules\Limousine\Models\AbdullahWebQuestion::query()->whereNull('answer')->count();
                if ($open < 200) {
                    $q = \Modules\Limousine\Models\AbdullahWebQuestion::query()->create(['chat_id' => $chat->id, 'question' => $question]);
                    try {
                        foreach (WebSettings::reviewers() as $reviewer) {
                            app(Abdullah::class)->tell($reviewer, 'web_question', ['question' => $question, 'question_id' => $q->id], 'web:question:' . $q->id);
                        }
                    } catch (Throwable) {
                    }
                }

                return ['ok' => true, 'say' => 'Written down for the owner. Tell the customer the team will confirm this, and carry on with the booking if you can.'];

            case 'hand_over':
                $contact = [];
                foreach (['customer_name' => 120, 'customer_phone' => 40, 'customer_email' => 190] as $field => $max) {
                    $value = is_scalar($input[$field] ?? null) ? trim(mb_substr((string) $input[$field], 0, $max)) : '';
                    if ($field === 'customer_email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                        $value = '';
                    }
                    if ($value !== '') {
                        $contact[$field] = $value;
                    }
                }
                if ($contact !== []) {
                    $chat->forceFill($contact)->save();
                }
                $this->handOver(
                    $chat,
                    is_scalar($input['reason'] ?? null) ? mb_substr((string) $input['reason'], 0, 190) : 'handed over',
                    is_scalar($input['summary'] ?? null) ? mb_substr((string) $input['summary'], 0, 1000) : '',
                    say: false,
                );

                return ['ok' => true, 'say' => 'Done. Tell the customer the team continues on WhatsApp; the WhatsApp button is shown under your message.'];
        }

        return ['error' => 'unknown tool'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function registerBooking(AbdullahWebChat $chat, array $input): array
    {
        if ($chat->booking_id !== null) {
            return ['ok' => false, 'say' => 'A booking is already registered in this chat and is with the team. For changes, hand over.'];
        }

        $s = static fn (string $k): string => is_scalar($input[$k] ?? null) ? trim((string) $input[$k]) : '';
        $name = mb_substr($s('customer_name'), 0, 120);
        $phone = mb_substr($s('customer_phone'), 0, 40);
        $email = mb_substr($s('customer_email'), 0, 190);
        $trips = WebTrip::listFrom($input['trips'] ?? []);

        $missing = [];
        if ($name === '') {
            $missing[] = 'full name';
        }
        if (strlen(preg_replace('/\D+/', '', $phone) ?? '') < 7) {
            $missing[] = 'phone number';
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $missing[] = 'a valid email';
        }
        if ($trips === []) {
            $missing[] = 'the trips';
        }
        foreach ($trips as $i => $trip) {
            foreach ($trip->problems() as $problem) {
                $missing[] = 'trip ' . ($i + 1) . ': ' . str_replace('_', ' ', $problem);
            }
            if ($trip->pickupAt !== null && $trip->pickupAt->lessThan(CarbonImmutable::now('Asia/Bahrain')->addHours(3))) {
                return ['ok' => false, 'say' => 'Trip ' . ($i + 1) . ' starts within 3 hours: hand over so the team checks a driver now.'];
            }
        }
        if ($missing !== []) {
            return ['ok' => false, 'missing' => $missing, 'say' => 'Ask the customer for what is missing, then try again.'];
        }

        $result = $this->bookings->register($chat, $trips, $name, $phone, $email, mb_substr($s('summary'), 0, 1000));
        if (! $result['ok'] || $result['booking'] === null) {
            return ['ok' => false, 'problem' => $result['problem'], 'say' => 'No set price for one of the trips: hand over.'];
        }

        // What the customer is told follows the record, never a guess: only a
        // booking that really is approved, with its link already in the chat,
        // is called confirmed.
        $confirmed = $result['approved'] && $result['booking']->getAttribute('abdullah_state') === WebBooking::APPROVED;

        return [
            'ok' => true,
            'booking' => (string) $result['booking']->reference,
            'total' => WebPricing::money((float) $result['priced']['total']),
            'status' => $confirmed ? 'confirmed' : 'waiting_for_the_team',
            'say' => $confirmed
                ? 'Registered AND CONFIRMED: this booking is approved. The Tap payment link has just been posted to the customer in this chat, right above your next message. Tell the customer the reference and the total, that the booking is confirmed, and to pay with the link above to secure it (it also comes by email). Do NOT say the team still has to confirm it. Driver details are sent the evening before the trip.'
                : 'Registered, NOT confirmed yet: it is waiting for the team. Tell the customer the reference, the total, that the team will confirm very soon, and the Tap payment link will come here and by email. Do NOT say it is confirmed or booked for sure.',
        ];
    }

    public function handOver(AbdullahWebChat $chat, string $reason, string $summary, bool $say = true): void
    {
        // One email to the team per chat, however often it is handed over.
        $first = $chat->handover_reason === null;
        $chat->forceFill([
            'status' => AbdullahWebChat::STATUS_HANDED_OVER,
            'handover_reason' => $reason,
            'summary' => $summary !== '' ? $summary : $chat->summary,
        ])->save();

        if ($say) {
            $chat->say(AbdullahWebMessage::ROLE_ABDULLAH, $chat->language === 'ar'
                ? 'خلني أحوّلك على الفريق، بيكملون وياك على واتساب الحين 👇'
                : 'Let me pass you to the team — they will continue with you on WhatsApp now 👇', WebSettings::whatsappLink());
        }

        $to = WebSettings::teamEmail();
        if (! $first || $to === '' || in_array($reason, ['spam', 'off-topic'], true) || ! WebSettings::mayEmailTeam()) {
            return;
        }

        try {
            Mail::to($to)->send(new WebTeamMail(
                subjectLine: 'Website customer for the team — ' . $reason,
                intro: 'Abdullah passed a website customer to the team on WhatsApp (+' . WebSettings::whatsapp() . '). They may message you there.',
                summary: $chat->summary ?? '',
                facts: [
                    'Reason' => $reason,
                    'Customer' => (string) ($chat->customer_name ?? ''),
                    'Phone' => (string) ($chat->customer_phone ?? ''),
                    'Email' => (string) ($chat->customer_email ?? ''),
                    'Language' => $chat->language === 'ar' ? 'Arabic' : 'English',
                ],
            ));
        } catch (Throwable $e) {
            Log::warning('Abdullah web: hand-over email failed', ['chat' => $chat->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The chat as the model sees it: text only, last lines, roles alternating.
     *
     * @return list<array{role: string, content: string}>
     */
    private function history(AbdullahWebChat $chat): array
    {
        $lines = AbdullahWebMessage::query()->where('chat_id', $chat->id)->orderByDesc('id')->limit(self::HISTORY)->get()->reverse();

        $out = [];
        foreach ($lines as $line) {
            $role = $line->role === AbdullahWebMessage::ROLE_CUSTOMER ? 'user' : 'assistant';
            $body = $line->role === AbdullahWebMessage::ROLE_TEAM ? '[Message from the Wanaan team] ' . $line->body : $line->body;
            if ($out !== [] && $out[count($out) - 1]['role'] === $role) {
                $out[count($out) - 1]['content'] .= "\n" . $body;
            } else {
                $out[] = ['role' => $role, 'content' => $body];
            }
        }
        while ($out !== [] && $out[0]['role'] !== 'user') {
            array_shift($out);
        }

        return $out;
    }

    /**
     * @return array{busy: bool, token: string, status: string, messages: list<array<string, mixed>>}
     */
    private function answer(?AbdullahWebChat $chat, int $after): array
    {
        if ($chat === null) {
            return ['busy' => false, 'token' => '', 'status' => 'new', 'messages' => []];
        }

        $messages = AbdullahWebMessage::query()
            ->where('chat_id', $chat->id)
            ->where('id', '>', $after)
            ->where('role', '!=', AbdullahWebMessage::ROLE_CUSTOMER)
            ->orderBy('id')
            ->get()
            ->map(static fn (AbdullahWebMessage $m): array => ['id' => $m->id, 'role' => $m->role, 'text' => $m->body, 'link' => $m->link])
            ->values()
            ->all();

        return ['busy' => false, 'token' => $chat->token, 'status' => $chat->status, 'messages' => $messages];
    }

    private function lastId(AbdullahWebChat $chat): int
    {
        return (int) AbdullahWebMessage::query()->where('chat_id', $chat->id)->max('id');
    }

    private function takeSlot(): ?\Illuminate\Contracts\Cache\Lock
    {
        for ($i = 0; $i < WebSettings::MAX_AT_ONCE; $i++) {
            $lock = Cache::lock('abdullah-web-slot-' . $i, 90);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    private function spentTodayBhd(): float
    {
        $today = AiUsage::between(Carbon::now()->startOfDay(), Carbon::now());

        return (float) ($today['features']['website']['cost'] ?? 0.0) * AiUsage::BHD_PER_USD;
    }

    /** Once a day, tell the owner when half the safety cap is gone. */
    private function warnOwnerAtHalfCap(): void
    {
        $cap = WebSettings::dailyCapBhd();
        if ($this->spentTodayBhd() < $cap / 2 || ! Cache::add('abdullah-web-half-cap-' . Carbon::now()->toDateString(), 1, 86400)) {
            return;
        }

        try {
            foreach (User::query()->where('is_super_admin', true)->whereNotNull('email')->pluck('email') as $email) {
                Mail::to((string) $email)->send(new WebTeamMail(
                    subjectLine: 'Abdullah on the website: half of today\'s AI cap used',
                    intro: 'Abdullah\'s website chats have used half of today\'s safety cap (' . WebPricing::money($cap) . '). Normal days use far less — this may be spam. If it reaches the cap, Abdullah passes every new customer to WhatsApp until tomorrow.',
                    summary: '',
                    facts: ['Cap' => WebPricing::money($cap), 'Used today' => WebPricing::money(round($this->spentTodayBhd(), 3))],
                ));
            }
        } catch (Throwable $e) {
            Log::warning('Abdullah web: half-cap email failed', ['error' => $e->getMessage()]);
        }
    }

    private function isArabic(string $text): bool
    {
        return preg_match('/\p{Arabic}/u', $text) === 1;
    }
}
