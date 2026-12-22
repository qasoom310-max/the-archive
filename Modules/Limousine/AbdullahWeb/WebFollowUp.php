<?php

declare(strict_types=1);

namespace Modules\Limousine\AbdullahWeb;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Limousine\Models\AbdullahWebChat;
use Modules\Limousine\Models\AbdullahWebMessage;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoLeg;
use Throwable;

/**
 * Every minute (owner's flow, 2026-12-02), for each approved website booking:
 *  - no reply in the chat 5 minutes after the payment link → the link and the
 *    booking go to the customer's email;
 *  - still unpaid 1 hour after approval → an email asks the team to contact
 *    the customer.
 * Paying stops both. Also clears website chats older than 3 days unless the
 * owner saved them or their booking is still waiting for the team.
 */
final class WebFollowUp
{
    public const EMAIL_AFTER_MINUTES = 5;

    public const CHASE_TEAM_AFTER_MINUTES = 60;

    public function __construct(private readonly WebBooking $bookings) {}

    public function run(): void
    {
        $now = Carbon::now();

        $chats = AbdullahWebChat::query()
            ->whereNotNull('link_sent_at')
            ->whereNotNull('booking_id')
            ->where(static fn ($q) => $q->whereNull('link_emailed_at')->orWhereNull('team_chased_at'))
            ->where('link_sent_at', '>=', $now->copy()->subDays(2))
            ->get();

        foreach ($chats as $chat) {
            try {
                $this->follow($chat, $now);
            } catch (Throwable $e) {
                Log::warning('Abdullah web follow-up failed', ['chat' => $chat->id, 'error' => $e->getMessage()]);
            }
        }

        $this->purge($now);
    }

    private function follow(AbdullahWebChat $chat, Carbon $now): void
    {
        $booking = LimoBooking::query()->with('legs')->find($chat->booking_id);
        if ($booking === null || $booking->getAttribute('abdullah_state') !== WebBooking::APPROVED) {
            return;
        }

        if ($booking->balanceDue() <= 0.0005) {
            $chat->forceFill(['link_emailed_at' => $chat->link_emailed_at ?? $now, 'team_chased_at' => $chat->team_chased_at ?? $now])->save();

            return;
        }

        $sent = $chat->link_sent_at ?? $now;
        $replied = $chat->last_customer_at !== null && $chat->last_customer_at->greaterThan($sent);

        if ($chat->link_emailed_at === null && ! $replied && $sent->lessThanOrEqualTo($now->copy()->subMinutes(self::EMAIL_AFTER_MINUTES))) {
            $this->emailCustomer($chat, $booking);
            $chat->forceFill(['link_emailed_at' => $now])->save();
        }

        if ($chat->team_chased_at === null && $sent->lessThanOrEqualTo($now->copy()->subMinutes(self::CHASE_TEAM_AFTER_MINUTES))) {
            $to = WebSettings::teamEmail();
            if ($to !== '' && WebSettings::mayEmailTeam()) {
                Mail::to($to)->send(new WebTeamMail(
                    subjectLine: "Abdullah's sale " . $booking->reference . ' — not paid after 1 hour, please call the customer',
                    intro: 'The customer has not paid the Tap link for an hour. Please contact them to close the booking.',
                    summary: (string) ($chat->summary ?? ''),
                    facts: [
                        'Booking' => (string) $booking->reference,
                        'Customer' => (string) ($chat->customer_name ?? ''),
                        'Phone' => (string) ($chat->customer_phone ?? ''),
                        'Email' => (string) ($chat->customer_email ?? ''),
                        'Still to pay' => WebPricing::money($booking->balanceDue()),
                    ],
                    url: url('/app/limousine/booking/' . $booking->id),
                ));
            }
            $chat->forceFill(['team_chased_at' => $now])->save();
        }
    }

    private function emailCustomer(AbdullahWebChat $chat, LimoBooking $booking): void
    {
        $email = (string) ($chat->customer_email ?? '');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }

        // A database that holds its customer emails sends this one neither.
        if (app(\App\Erp\Mail\CustomerMailer::class)->held()) {
            return;
        }

        $link = $this->bookings->linkOf($booking);
        $url = $link !== null ? (string) $link->url : '';
        if ($url === '') {
            return;
        }

        $ar = $chat->language === 'ar';
        $trips = [];
        foreach ($booking->legs->sortBy('sequence') as $leg) {
            /** @var LimoLeg $leg */
            $when = $leg->start_at !== null ? Carbon::parse($leg->start_at)->format('d M Y, H:i') : '';
            $trips[] = trim($when . ' · ' . $leg->from_location . ($leg->to_location !== null ? ' → ' . $leg->to_location : ($ar ? ' (سائق بالساعات)' : ' (chauffeur)')));
        }

        Mail::to($email)->send(new WebCustomerMail(
            language: $ar ? 'ar' : 'en',
            name: (string) ($chat->customer_name ?? ''),
            reference: (string) $booking->reference,
            trips: $trips,
            amount: WebPricing::money($booking->balanceDue()),
            link: $url,
            whatsapp: WebSettings::whatsapp(),
        ));
    }

    private function purge(Carbon $now): void
    {
        $old = AbdullahWebChat::query()
            ->where('saved', false)
            ->where('updated_at', '<', $now->copy()->subDays(WebSettings::KEEP_DAYS))
            ->limit(200)
            ->get();

        foreach ($old as $chat) {
            if ($chat->booking_id !== null && LimoBooking::query()->whereKey($chat->booking_id)->where('abdullah_state', WebBooking::PENDING)->exists()) {
                continue;
            }
            AbdullahWebMessage::query()->where('chat_id', $chat->id)->delete();
            $chat->delete();
        }
    }
}
