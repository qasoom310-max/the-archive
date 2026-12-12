<?php

declare(strict_types=1);

namespace Modules\Limousine\AbdullahWeb;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Modules\Limousine\Models\AbdullahWebChat;
use Modules\Limousine\Models\AbdullahWebDay;
use Modules\Limousine\Models\LimoBooking;

/**
 * Abdullah's website chats as anonymous daily counts, kept for ever (owner,
 * 2026-12-12). The chats are wiped 3 days after their last change unless saved
 * ({@see WebFollowUp}); the office's scorecard reads these numbers instead.
 *
 * A day is the chat's `created_at` day in the company timezone (the database's
 * own `company.timezone`, which is also how `created_at` is written).
 *
 * - chats               chats started that day
 * - customer_messages   what those customers wrote, added up
 * - handovers           chats Abdullah handed to the team (at any point)
 * - handover_reasons    reason → chats, as Abdullah wrote it, cleaned (lower
 *                       case, no e-mail addresses or phone-like numbers, 60 characters)
 * - booking_requests    chats that registered a booking
 * - bookings_confirmed  bookings from those chats the team APPROVED
 *                       (`limo_bookings.abdullah_state = approved`)
 * - bookings_paid       approved bookings whose payment reads Paid in full
 *                       ({@see LimoBooking::paymentState()}: advance, receipts
 *                       and coupon credit, less refunds, cover the fare)
 * - discounts_given     chats given the first-trip or the extra discount
 *
 * Nothing personal is stored: no names, phones, e-mails, message text or chat
 * tokens. The ids of the day's bookings are kept (never sent to the office) so
 * confirmed and paid follow the bookings after the chats are gone.
 */
final class WebDayStats
{
    /** Older days whose confirmed / paid counts are still refreshed from their bookings. */
    public const FOLLOW_BOOKINGS_DAYS = 92;

    /** Distinct hand-over reasons kept per day; the rest are added up as "other". */
    public const MAX_REASONS = 30;

    public const OTHER_REASON = 'other';

    public const FIELDS = ['chats', 'customer_messages', 'handovers', 'handover_reasons', 'booking_requests', 'bookings_confirmed', 'bookings_paid', 'discounts_given'];

    /**
     * Count yesterday and the day before (their chats are all still there:
     * the wipe needs more than 3 days), fill in any older day that still has
     * chats but no row yet (the first run), and bring the older days' confirmed
     * and paid up to date from their bookings. Safe to run any number of times.
     *
     * @return int  days written
     */
    public function run(?CarbonImmutable $now = null): int
    {
        $today = ($now ?? CarbonImmutable::now())->startOfDay();
        $written = 0;

        foreach ([$today->subDay(), $today->subDays(2)] as $day) {
            $this->store($day->toDateString(), false);
            $written++;
        }

        $known = AbdullahWebDay::query()->pluck('date')->map(static fn (mixed $d): string => substr((string) $d, 0, 10))->flip();
        $older = AbdullahWebChat::query()
            ->where('created_at', '<', $today->subDays(2)->toDateTimeString())
            ->pluck('created_at')
            ->map(static fn (mixed $at): string => Carbon::parse($at)->toDateString())
            ->unique();
        foreach ($older as $date) {
            if (! $known->has($date)) {
                // Some of that day's chats may already have been wiped.
                $this->store($date, true);
                $written++;
            }
        }

        $this->followBookings($today);

        return $written;
    }

    /**
     * Today so far, counted live from the chats. Not stored.
     *
     * @return array<string, mixed>
     */
    public function today(?CarbonImmutable $now = null): array
    {
        $date = ($now ?? CarbonImmutable::now())->toDateString();
        $counts = $this->count($date);
        unset($counts['booking_ids']);

        return ['date' => $date] + $counts;
    }

    /**
     * The office's shape of a stored day: never the booking ids.
     *
     * @return array<string, mixed>
     */
    public static function present(AbdullahWebDay $day): array
    {
        $out = ['date' => substr($day->date, 0, 10)];
        foreach (self::FIELDS as $field) {
            $out[$field] = $field === 'handover_reasons'
                ? (object) ($day->handover_reasons ?? [])
                : (int) $day->getAttribute($field);
        }
        $out['partial'] = $day->partial;

        return $out;
    }

    /**
     * Abdullah's hand-over reason as a counting key: no e-mail address, no run of
     * five or more digits (a phone, an ID) and not the customer's name survive,
     * whatever the model wrote.
     */
    public static function reasonKey(?string $reason, ?string $customerName = null): string
    {
        $r = mb_strtolower(trim((string) $reason));
        $r = (string) preg_replace('/\S+@\S+/u', ' ', $r);
        // The customer's own name, word by word, if Abdullah wrote it in.
        foreach (preg_split('/\s+/u', mb_strtolower(trim((string) $customerName))) ?: [] as $word) {
            if (mb_strlen($word) >= 2) {
                $r = (string) preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u', ' ', $r);
            }
        }
        // Five or more digits (with spaces, dashes, dots or brackets between)
        // is a phone or an ID number; "within 3 h" keeps its 3.
        $r = (string) preg_replace('/\+?\d[\d\s().\-]{3,}\d/u', ' ', $r);
        $r = (string) preg_replace('/\s+/u', ' ', $r);
        $r = (string) preg_replace('/^[\s\p{P}]+|[\s\p{P}]+$/u', '', $r);
        $r = trim(mb_substr($r, 0, 60));

        return $r === '' ? 'unspecified' : $r;
    }

    private function store(string $date, bool $partial): void
    {
        $counts = $this->count($date);

        AbdullahWebDay::query()->updateOrCreate(['date' => $date], $counts + ['partial' => $partial]);
    }

    /**
     * @return array{chats: int, customer_messages: int, handovers: int, handover_reasons: array<string, int>, booking_requests: int, bookings_confirmed: int, bookings_paid: int, discounts_given: int, booking_ids: list<int>}
     */
    private function count(string $date): array
    {
        $start = CarbonImmutable::parse($date)->startOfDay();

        $chats = AbdullahWebChat::query()
            ->where('created_at', '>=', $start->toDateTimeString())
            ->where('created_at', '<', $start->addDay()->toDateTimeString())
            ->get(['id', 'customer_name', 'customer_messages', 'handover_reason', 'booking_id', 'first_trip_given', 'extra_given']);

        $reasons = [];
        $handovers = 0;
        $requests = 0;
        $discounts = 0;
        $bookingIds = [];
        foreach ($chats as $chat) {
            if ($chat->handover_reason !== null) {
                $handovers++;
                $key = self::reasonKey($chat->handover_reason, $chat->customer_name);
                $reasons[$key] = ($reasons[$key] ?? 0) + 1;
            }
            if ($chat->booking_id !== null) {
                $requests++;
                $bookingIds[] = (int) $chat->booking_id;
            }
            if ($chat->first_trip_given || $chat->extra_given) {
                $discounts++;
            }
        }

        // A chat that registered more than one booking keeps only the last in
        // `booking_id`; every booking it made carries the chat's id.
        if ($chats->isNotEmpty()) {
            foreach (LimoBooking::query()->whereIn('abdullah_chat_id', $chats->pluck('id')->all())->pluck('id') as $id) {
                $bookingIds[] = (int) $id;
            }
        }
        $bookingIds = array_values(array_unique($bookingIds));
        sort($bookingIds);

        [$confirmed, $paid] = $this->bookingOutcomes($bookingIds);

        return [
            'chats' => $chats->count(),
            'customer_messages' => (int) $chats->sum('customer_messages'),
            'handovers' => $handovers,
            'handover_reasons' => self::capReasons($reasons),
            'booking_requests' => $requests,
            'bookings_confirmed' => $confirmed,
            'bookings_paid' => $paid,
            'discounts_given' => $discounts,
            'booking_ids' => $bookingIds,
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array{0: int, 1: int}  confirmed, paid
     */
    private function bookingOutcomes(array $ids): array
    {
        if ($ids === []) {
            return [0, 0];
        }

        $approved = LimoBooking::query()
            ->whereIn('id', $ids)
            ->where('abdullah_state', WebBooking::APPROVED)
            ->get();

        $paid = $approved->filter(static fn (LimoBooking $b): bool => $b->netAmount() > 0 && $b->paymentState() === LimoBooking::PAYMENT_PAID)->count();

        return [$approved->count(), $paid];
    }

    /** Older days: their chats are gone, but their bookings can still be approved or paid. */
    private function followBookings(CarbonImmutable $today): void
    {
        $days = AbdullahWebDay::query()
            ->where('date', '<', $today->subDays(2)->toDateString())
            ->where('date', '>=', $today->subDays(self::FOLLOW_BOOKINGS_DAYS)->toDateString())
            ->whereNotNull('booking_ids')
            ->get();

        foreach ($days as $day) {
            $ids = array_values(array_map('intval', $day->booking_ids ?? []));
            if ($ids === []) {
                continue;
            }
            [$confirmed, $paid] = $this->bookingOutcomes($ids);
            if ($confirmed !== $day->bookings_confirmed || $paid !== $day->bookings_paid) {
                $day->forceFill(['bookings_confirmed' => $confirmed, 'bookings_paid' => $paid])->save();
            }
        }
    }

    /**
     * @param  array<string, int>  $reasons
     * @return array<string, int>
     */
    private static function capReasons(array $reasons): array
    {
        arsort($reasons);
        if (count($reasons) <= self::MAX_REASONS) {
            return $reasons;
        }

        $kept = array_slice($reasons, 0, self::MAX_REASONS - 1, true);
        $kept[self::OTHER_REASON] = ($kept[self::OTHER_REASON] ?? 0) + array_sum(array_slice($reasons, self::MAX_REASONS - 1, null, true));

        return $kept;
    }
}
