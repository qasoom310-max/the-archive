<?php

declare(strict_types=1);

namespace Modules\Limousine\AbdullahWeb;

use App\Erp\Abdullah\Abdullah;
use App\Erp\Activity\ActivityLogger;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Erp\Settings\CompanyTimezone;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Modules\Limousine\Models\AbdullahWebChat;
use Modules\Limousine\Models\AbdullahWebMessage;
use Modules\Limousine\Models\AbdullahWebQuestion;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Services\ServiceOrderPortalClient;
use RuntimeException;
use Throwable;

/**
 * A booking Abdullah takes on the website, from registration to the team's
 * decision. It waits as `abdullah_state = pending`: no invoice, no payment
 * link and no "missing driver" chasing until the team approves it.
 *
 * At night nobody is awake to approve (owner, 2026-12-16): from 00:00 up to
 * 06:00 company time Abdullah approves his own sale at once, but ONLY at the
 * normal price ({@see isNormalPrice()}). Anything else, and any night
 * approval that fails half-way, waits for a person exactly as in the day.
 */
final class WebBooking
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** The night, in company time: from this hour (included)… */
    public const NIGHT_FROM_HOUR = 0;

    /** …up to this hour (not included): 05:59 is night, 06:00 is not. */
    public const NIGHT_UNTIL_HOUR = 6;

    /** Sales Abdullah may approve by himself in one night, against a scripted flood of fake bookings. */
    public const NIGHT_MAX_APPROVALS = 10;

    public function __construct(
        private readonly WebPricing $pricing,
        private readonly ActivityLogger $activity,
    ) {}

    /** Has this phone or email booked with Wanaan before (a trip that was not called off)? */
    public function isReturningCustomer(string $phone, string $email): bool
    {
        foreach ($this->customersMatching($phone, $email) as $customer) {
            $booked = LimoBooking::query()
                ->where('customer_id', $customer->id)
                ->where(static fn ($q) => $q->whereNull('abdullah_state')->orWhere('abdullah_state', self::APPROVED))
                ->where('status', '!=', LimoBooking::STATUS_CANCELLED)
                ->exists();
            if ($booked) {
                return true;
            }
        }

        return false;
    }

    /**
     * Write the booking down as waiting for the team. `approved` is true only
     * when Abdullah approved it himself at night and the payment link is
     * already in the customer's chat.
     *
     * @param  list<WebTrip>  $trips
     * @return array{ok: bool, problem: string, booking: ?LimoBooking, priced: array<string, mixed>, approved: bool}
     */
    public function register(AbdullahWebChat $chat, array $trips, string $name, string $phone, string $email, string $summary): array
    {
        $priced = $this->pricing->price($trips, (bool) $chat->first_trip_given, (bool) $chat->extra_given);
        if (! $priced['ok']) {
            return ['ok' => false, 'problem' => $priced['problem'], 'booking' => null, 'priced' => $priced, 'approved' => false];
        }

        $booking = DB::transaction(function () use ($chat, $trips, $priced, $name, $phone, $email, $summary): LimoBooking {
            $customer = $this->customerFor($name, $phone, $email);
            $first = $trips[0];

            $booking = new LimoBooking();
            $booking->customer_id = $customer->id;
            $booking->pax_name = $name;
            $booking->pax_contact = $phone;
            $booking->email = $email !== '' ? $email : null;
            $booking->requested_by = $name;
            $booking->prepared_by = 'Abdullah (website)';
            $booking->payment_method = 'online';
            $booking->advance = 0;
            $booking->pickup_at = $first->pickupAt !== null ? Carbon::instance($first->pickupAt->toDateTime()) : Carbon::now();
            $booking->notes = "Abdullah's sale (website chat) — waiting for team approval.\n" . $summary;
            $booking->forceFill(['abdullah_state' => self::PENDING, 'abdullah_chat_id' => $chat->id]);
            $booking->save();

            $this->addLegs($booking, $trips, $priced);

            $booking->recalcTotal();
            $booking->save();

            return $booking->refresh();
        });

        $chat->forceFill([
            'status' => AbdullahWebChat::STATUS_BOOKED,
            'booking_id' => $booking->id,
            'customer_name' => $name,
            'customer_phone' => $phone,
            'customer_email' => $email !== '' ? $email : $chat->customer_email,
            'summary' => $summary,
        ])->save();

        $this->activity->logFor($booking, 'created', "Abdullah's sale from the website chat — waiting for approval");

        // Night, normal price: he approves it himself. Any doubt, or any
        // failure on the way, leaves it waiting and the team is told so.
        $approved = false;
        $nightProblem = '';
        try {
            if (WebSettings::nightApproval() && self::isNight() && $this->isNormalPrice($priced, $booking, $chat)) {
                if ($this->nightApprovalsLeft() <= 0) {
                    $nightProblem = 'tonight\'s limit of ' . self::NIGHT_MAX_APPROVALS . ' was reached';
                } else {
                    $result = $this->approveByAbdullah($booking);
                    $approved = $result['ok'];
                    $nightProblem = $result['ok'] ? '' : $result['message'];
                }
            }
        } catch (Throwable $e) {
            Log::warning('Abdullah web: the night approval check failed', ['booking' => $booking->id, 'error' => $e->getMessage()]);
            $nightProblem = 'an error';
        }

        $booking->refresh();
        // The last word is the record itself, never a flag in memory.
        $approved = $approved && $booking->getAttribute('abdullah_state') === self::APPROVED;

        if ($approved) {
            $this->tellTeamApprovedAtNight($booking, $chat, $priced);
        } else {
            $this->tellTeam($booking, $chat, $priced, $nightProblem);
        }

        return ['ok' => true, 'problem' => '', 'booking' => $booking, 'priced' => $priced, 'approved' => $approved];
    }

    /** Is it night in the company's own time (not the server's)? Start included, end not. */
    public static function isNight(?Carbon $now = null): bool
    {
        $hour = (int) ($now ?? Carbon::now())->copy()->setTimezone(CompanyTimezone::current())->format('G');

        return $hour >= self::NIGHT_FROM_HOUR && $hour < self::NIGHT_UNTIL_HOUR;
    }

    /**
     * The "normal price": exactly the price list, and nothing else going on.
     * Strict on purpose (owner, 2026-12-16): when in doubt it is NOT normal
     * and a person looks at it. Every one of these must hold:
     *
     *  - the fare tables priced every trip by themselves;
     *  - the total is the plain sum of those full list fares: no round-trip
     *    10%, no first-trip 10%, no extra step, no website offer, no
     *    corporate rate, nothing rounded away;
     *  - the chat holds neither discount (so a later re-price cannot differ);
     *  - the booking written down carries that same total and no discount on
     *    any trip;
     *  - Abdullah never passed this chat to the team and never had to ask the
     *    team a question in it (something in it was not routine).
     *
     * @param  array<string, mixed>  $priced
     */
    public function isNormalPrice(array $priced, LimoBooking $booking, AbdullahWebChat $chat): bool
    {
        if (($priced['ok'] ?? false) !== true || ! is_array($priced['trips'] ?? null) || $priced['trips'] === []) {
            return false;
        }
        if ((bool) $chat->first_trip_given || (bool) $chat->extra_given) {
            return false;
        }
        foreach (['round_trip_saving', 'first_trip_saving', 'extra_saving'] as $saving) {
            if (! is_numeric($priced[$saving] ?? null) || abs((float) $priced[$saving]) > 0.0005) {
                return false;
            }
        }

        $total = is_numeric($priced['total'] ?? null) ? (float) $priced['total'] : 0.0;
        $full = is_numeric($priced['full_price'] ?? null) ? (float) $priced['full_price'] : 0.0;
        if ($total <= 0.0 || abs($total - $full) > 0.0005) {
            return false;
        }

        $list = 0.0;
        foreach ($priced['trips'] as $trip) {
            $fare = self::listFare($trip);
            if ($fare === null) {
                return false;
            }
            // A round trip is two list fares; a one-way is one.
            $times = ($trip['round_trip'] ?? false) === true ? 2 : 1;
            if (! is_numeric($trip['price'] ?? null) || abs((float) $trip['price'] - $fare * $times) > 0.0005) {
                return false;
            }
            $list += $fare * $times;
        }
        if (abs($list - $total) > 0.0005) {
            return false;
        }

        // What was written down is that same price.
        if (abs($booking->netAmount() - $total) > 0.0005 || $booking->legs()->where('discount', '>', 0)->exists()) {
            return false;
        }

        if ($chat->handover_reason !== null) {
            return false;
        }
        if (Schema::hasTable('abdullah_web_questions') && AbdullahWebQuestion::query()->where('chat_id', $chat->id)->exists()) {
            return false;
        }

        return true;
    }

    /** One trip's plain website list fare, or null when it is anything but that. */
    private static function listFare(mixed $trip): ?float
    {
        $fare = WebPricing::fareOf($trip);
        if ($fare === null || ! $fare->found || $fare->isCorporate() || $fare->roundTrip) {
            return null;
        }
        if ($fare->discount > 0.0005 || $fare->discountPercent > 0.0 || $fare->total <= 0.0) {
            return null;
        }
        // Base fare plus extra hours at the ERP rate, and nothing taken off.
        if (abs($fare->total - ($fare->base + $fare->extraHoursAmount)) > 0.0005) {
            return null;
        }

        return $fare->total;
    }

    private function nightApprovalsLeft(): int
    {
        return self::NIGHT_MAX_APPROVALS - (int) Cache::get(self::nightCounterKey(), 0);
    }

    private static function nightCounterKey(): string
    {
        return 'abdullah-web-night-approvals-' . Carbon::now()->copy()->setTimezone(CompanyTimezone::current())->format('Ymd');
    }

    /**
     * The team says yes: the invoice is made, the Tap link is created and
     * posted into the customer's chat. The email follow-ups run on a timer
     * ({@see WebFollowUp}).
     *
     * @return array{ok: bool, link: string, message: string}
     */
    public function approve(LimoBooking $booking, User $user): array
    {
        if (! $this->claim($booking, self::APPROVED)) {
            return ['ok' => false, 'link' => '', 'message' => __('This booking was already handled.')];
        }

        $url = $this->carryOutApproval($booking, $user);

        return ['ok' => true, 'link' => $url, 'message' => $url !== ''
            ? __('Approved. The payment link was sent to the customer.')
            : __('Approved, but the payment link could not be created. Send it from the booking.')];
    }

    /**
     * Abdullah approves his own sale (at night, normal price). There is no
     * person behind it, so it is all or nothing: the invoice, the payment
     * link and the customer's message either all happen, or the booking goes
     * back to waiting for the team. A booking is never left approved with no
     * link while everybody sleeps.
     *
     * @return array{ok: bool, link: string, message: string}
     */
    public function approveByAbdullah(LimoBooking $booking): array
    {
        try {
            $url = DB::transaction(function () use ($booking): ?string {
                if (! $this->claim($booking, self::APPROVED)) {
                    return null;
                }

                return $this->carryOutApproval($booking, null);
            });
        } catch (Throwable $e) {
            // Rolled back: it is waiting for the team again.
            $booking->refresh();
            Log::warning('Abdullah web: night approval failed, left for the team', ['booking' => $booking->id, 'error' => $e->getMessage()]);
            $this->activity->logFor($booking, 'updated', "Abdullah could not approve his sale at night (" . $e->getMessage() . ') — waiting for approval');

            return ['ok' => false, 'link' => '', 'message' => $e->getMessage()];
        }

        if ($url === null) {
            return ['ok' => false, 'link' => '', 'message' => 'it was already handled'];
        }

        // It IS approved now: nothing after this point may say otherwise.
        try {
            Cache::add(self::nightCounterKey(), 0, 2 * 86400);
            Cache::increment(self::nightCounterKey());
        } catch (Throwable $e) {
            Log::warning('Abdullah web: the night approval could not be counted', ['booking' => $booking->id, 'error' => $e->getMessage()]);
        }

        return ['ok' => true, 'link' => $url, 'message' => ''];
    }

    /**
     * Take the booking out of "waiting", once. The state changes in ONE
     * statement that only succeeds while it is still pending, so a person and
     * Abdullah (or two people) pressing in the same second cannot both win:
     * the loser is told it was already handled, and no second invoice, link
     * or message is made.
     */
    private function claim(LimoBooking $booking, string $state): bool
    {
        $won = LimoBooking::query()
            ->whereKey($booking->getKey())
            ->where('abdullah_state', self::PENDING)
            ->update(['abdullah_state' => $state]);

        $booking->refresh();

        return $won === 1;
    }

    /**
     * Everything an approval does, for a person ($user) or for Abdullah
     * himself (null). Returns the payment link. For Abdullah a missing link
     * is an error (the caller rolls everything back); for a person it is
     * reported, and they send the link from the booking.
     */
    private function carryOutApproval(LimoBooking $booking, ?User $user): string
    {
        $byAbdullah = $user === null;

        if ($byAbdullah) {
            $booking->forceFill(['notes' => str_replace(
                'waiting for team approval.',
                'APPROVED BY ABDULLAH AT NIGHT (normal price, nobody was awake). Please check it and assign a driver and a car.',
                (string) $booking->notes,
            )])->save();
        }

        $booking->syncPaymentFromAdvance();
        $booking->syncInvoice();

        $this->activity->logFor($booking, 'updated', $byAbdullah
            ? "Abdullah's sale approved by Abdullah at night (normal price, no person involved)"
            : "Abdullah's sale approved", $user);
        app(Abdullah::class)->resolve('web:booking:' . $booking->id);

        $url = $this->createLink($booking, $user);
        if ($byAbdullah && $url === '') {
            throw new RuntimeException('the payment link could not be created');
        }

        $chat = $this->chatOf($booking);
        if ($byAbdullah && $chat === null) {
            throw new RuntimeException('the customer\'s chat was not found');
        }
        if ($chat !== null) {
            $ar = $chat->language === 'ar';
            if ($url !== '') {
                $chat->say(AbdullahWebMessage::ROLE_TEAM, $ar
                    ? 'تم تأكيد حجزك ' . $booking->reference . ' ✅ تقدر تدفع من الرابط هذا عشان نثبت الحجز:'
                    : 'Your booking ' . $booking->reference . ' is approved ✅ Please pay with this link to secure it:', $url);
            } else {
                $chat->say(AbdullahWebMessage::ROLE_TEAM, $ar
                    ? 'تم تأكيد حجزك ' . $booking->reference . ' ✅ الفريق بيرسل لك رابط الدفع قريباً.'
                    : 'Your booking ' . $booking->reference . ' is approved ✅ The team will send you the payment link shortly.');
            }
            $chat->forceFill(['link_sent_at' => Carbon::now()])->save();
        }

        return $url;
    }

    public function reject(LimoBooking $booking, User $user, string $reason): bool
    {
        $declined = DB::transaction(function () use ($booking): bool {
            if (! $this->claim($booking, self::REJECTED)) {
                return false;
            }
            $booking->legs()->update(['status' => LimoLeg::STATUS_CANCELLED]);
            $booking->syncStatusFromLegs();
            $booking->save();

            return true;
        });
        if (! $declined) {
            return false;
        }

        $this->activity->logFor($booking, 'updated', "Abdullah's sale declined" . ($reason !== '' ? ': ' . $reason : ''), $user);
        app(Abdullah::class)->resolve('web:booking:' . $booking->id);

        $chat = $this->chatOf($booking);
        if ($chat !== null) {
            $ar = $chat->language === 'ar';
            $chat->say(AbdullahWebMessage::ROLE_TEAM, $ar
                ? 'نعتذر، ما قدرنا نأكد هذا الحجز' . ($reason !== '' ? ' (' . $reason . ')' : '') . '. تواصل مع الفريق على واتساب ونرتب لك بديل.'
                : 'Sorry, we could not confirm this booking' . ($reason !== '' ? ' (' . $reason . ')' : '') . '. Please message the team on WhatsApp and we will arrange an alternative.', WebSettings::whatsappLink());
        }

        return true;
    }

    public function chatOf(LimoBooking $booking): ?AbdullahWebChat
    {
        $id = (int) ($booking->getAttribute('abdullah_chat_id') ?? 0);

        return $id > 0 ? AbdullahWebChat::query()->find($id) : null;
    }

    /** The newest unpaid link on the booking, if any. */
    public function linkOf(LimoBooking $booking): ?LimoPaymentLink
    {
        return LimoPaymentLink::query()->where('booking_id', $booking->id)->latest('id')->first();
    }

    private function createLink(LimoBooking $booking, ?User $user): string
    {
        try {
            $leg = $booking->legs()->orderBy('sequence')->first();
            $amount = round($booking->balanceDue(), 3);
            if (! $leg instanceof LimoLeg || $amount <= 0) {
                return '';
            }

            $link = LimoPaymentLink::query()->create([
                'leg_id' => $leg->id,
                'booking_id' => $booking->id,
                'amount' => $amount,
                'currency' => 'BHD',
                'created_by_user_id' => $user?->id,
            ]);

            if (! app(ServiceOrderPortalClient::class)->push($link)) {
                $link->delete();

                return '';
            }

            $this->activity->logFor($booking, 'updated', 'Payment link for ' . WebPricing::money($amount) . " created for Abdullah's sale", $user);

            return (string) $link->refresh()->url;
        } catch (Throwable $e) {
            Log::warning('Abdullah web: payment link failed', ['booking' => $booking->id, 'error' => $e->getMessage()]);

            return '';
        }
    }

    /**
     * @param  list<WebTrip>  $trips
     * @param  array<string, mixed>  $priced
     */
    private function addLegs(LimoBooking $booking, array $trips, array $priced): void
    {
        // Every leg at its full website fare on the rate; the discounts the
        // customer got are shared over the legs by their size, so the papers
        // show the saving and the total is exactly what Abdullah said.
        $rows = [];
        foreach ($trips as $i => $trip) {
            $fare = WebPricing::fareOf($priced['trips'][$i] ?? null);
            if ($fare === null) {
                continue;
            }
            $gross = round($fare->total + $fare->discount, 3);
            $chauffeur = $fare->hours !== null && $trip->to === '';
            $rows[] = ['trip' => $trip, 'fare' => $fare, 'gross' => $gross, 'chauffeur' => $chauffeur, 'from' => $trip->from, 'to' => $trip->to, 'at' => $trip->pickupAt];
            if ($trip->roundTrip) {
                $rows[] = ['trip' => $trip, 'fare' => $fare, 'gross' => $gross, 'chauffeur' => $chauffeur, 'from' => $trip->to !== '' ? $trip->to : $trip->from, 'to' => $trip->to !== '' ? $trip->from : '', 'at' => $trip->returnAt];
            }
        }

        $grossTotal = array_sum(array_column($rows, 'gross'));
        $toPay = (float) $priced['total'];
        $left = $toPay;

        foreach ($rows as $n => $row) {
            $isLast = $n === count($rows) - 1;
            $net = $isLast ? round($left, 3) : round($grossTotal > 0 ? $toPay * $row['gross'] / $grossTotal : 0.0, 3);
            $left -= $net;
            $discount = round(max(0.0, $row['gross'] - $net), 3);
            $fare = $row['fare'];

            $booking->legs()->create([
                'sequence' => $n,
                'status' => LimoLeg::STATUS_QUEUE,
                'service_type' => $row['chauffeur'] ? LimoLeg::TYPE_CHAUFFEUR : LimoLeg::TYPE_TRANSFER,
                'from_location' => $row['from'],
                'to_location' => $row['chauffeur'] || $row['to'] === '' ? null : $row['to'],
                'start_at' => $row['at'] !== null ? Carbon::instance($row['at']->toDateTime()) : null,
                'hours' => $fare->hours !== null ? (float) $fare->hours + $fare->extraHours : null,
                'days' => 1,
                'vehicle_details' => $fare->carEn . ' — ' . $fare->serviceEn . ' (' . $fare->optionEn . ')' . ($row['trip']->notes !== '' ? ' · ' . $row['trip']->notes : ''),
                'rate' => $row['gross'],
                'currency' => LimoLeg::DEFAULT_CURRENCY,
                'rate_basis' => LimoLeg::BASIS_TRIP,
                'discount' => $discount,
                'vat' => 0,
                'line_total' => LimoLeg::grossFor(LimoLeg::BASIS_TRIP, $row['gross'], null, 1),
                'net_amount' => LimoLeg::netFor(LimoLeg::BASIS_TRIP, $row['gross'], null, 1, $discount, 0.0),
            ]);
        }
    }

    /**
     * @return list<LimoCustomer>
     */
    private function customersMatching(string $phone, string $email): array
    {
        $found = [];
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $tail = strlen($digits) >= 7 ? substr($digits, -8) : '';
        if ($tail !== '') {
            foreach (LimoCustomer::query()->where('phone', 'like', '%' . substr($tail, -4) . '%')->get() as $c) {
                $theirs = preg_replace('/\D+/', '', (string) $c->phone) ?? '';
                if ($theirs !== '' && str_ends_with($theirs, $tail)) {
                    $found[$c->id] = $c;
                }
            }
        }
        $email = strtolower(trim($email));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            foreach (LimoCustomer::query()->whereRaw('LOWER(email) = ?', [$email])->get() as $c) {
                $found[$c->id] = $c;
            }
        }

        return array_values($found);
    }

    private function customerFor(string $name, string $phone, string $email): LimoCustomer
    {
        $match = $this->customersMatching($phone, '')[0] ?? null;
        if ($match instanceof LimoCustomer) {
            if ($email !== '' && trim((string) $match->email) === '') {
                $match->forceFill(['email' => $email])->save();
            }

            return $match;
        }

        return LimoCustomer::query()->create([
            'name' => $name,
            'type' => 'individual',
            'phone' => $phone,
            'email' => $email !== '' ? $email : null,
            'active' => true,
        ]);
    }

    /**
     * He approved it himself at night: operations are told at once (email to
     * the operations address, copy to the team address) and the staff see it
     * in their box, so somebody assigns a driver and a car in the morning.
     *
     * @param  array<string, mixed>  $priced
     */
    private function tellTeamApprovedAtNight(LimoBooking $booking, AbdullahWebChat $chat, array $priced): void
    {
        $abdullah = app(Abdullah::class);

        try {
            $facts = [
                'reference' => (string) $booking->reference,
                'customer' => (string) $chat->customer_name,
                'amount' => WebPricing::money((float) $priced['total']),
                'trips' => count($booking->legs()->get()),
            ];

            // The people who may change bookings, Abdullah's reviewers, and
            // the people who assign drivers.
            $access = app(AccessControl::class);
            $reviewers = WebSettings::reviewerIds();
            foreach (User::query()->get() as $user) {
                if ($user->isPaused()) {
                    continue;
                }
                if ($access->allows($user, 'limousine.booking', Permission::Write) || $user->getsTripReminders() || in_array((int) $user->id, $reviewers, true)) {
                    $abdullah->tell($user, 'web_night', $facts, 'web:booking:' . $booking->id);
                }
            }
        } catch (Throwable $e) {
            Log::warning('Abdullah web: the night-approval box notice failed', ['booking' => $booking->id, 'error' => $e->getMessage()]);
        }

        try {
            $team = WebSettings::teamEmail();
            $to = $abdullah->opsEmail() !== '' ? $abdullah->opsEmail() : $team;
            if ($to === '') {
                Log::warning('Abdullah web: nobody to email about a night approval', ['booking' => $booking->id]);

                return;
            }
            if (! WebSettings::mayEmailTeam()) {
                Log::warning('Abdullah web: night approval not emailed, this hour\'s team emails are used up', ['booking' => $booking->id]);

                return;
            }

            // Each trip as the customer said it, beside what it was priced
            // as, so a route that does not match its price is seen at a glance.
            $lines = [];
            foreach ($booking->legs()->orderBy('sequence')->get() as $leg) {
                $lines[] = trim(($leg->start_at !== null ? Carbon::parse($leg->start_at)->format('D d M, H:i') . ' · ' : '')
                    . $leg->from_location . ($leg->to_location !== null ? ' → ' . $leg->to_location : '')
                    . ' · priced as: ' . $leg->vehicle_details . ' · ' . WebPricing::money((float) $leg->net_amount));
            }
            $first = $booking->legs()->orderBy('start_at')->first();
            $mail = Mail::to($to);
            if ($team !== '' && strcasecmp($team, $to) !== 0) {
                $mail->cc($team);
            }
            $mail->send(new WebTeamMail(
                subjectLine: 'Abdullah approved booking ' . $booking->reference . ' at night — please check it and assign a driver and car',
                intro: 'Abdullah approved this website booking himself at night, because nobody was awake and it is at the normal price-list price. The customer already has the payment link. Please check the booking and assign a driver and a car.',
                summary: (string) $chat->summary,
                facts: [
                    'Booking' => (string) $booking->reference,
                    'Customer' => (string) $chat->customer_name,
                    'Phone' => (string) $chat->customer_phone,
                    'Email' => (string) ($chat->customer_email ?? ''),
                    'Total' => WebPricing::money((float) $priced['total']),
                    'First pick-up' => $first instanceof LimoLeg && $first->start_at !== null ? Carbon::parse($first->start_at)->format('D d M Y, H:i') : '',
                    'Trips (check each route matches its price)' => implode(' | ', $lines),
                    'Approved by' => 'Abdullah, at night (normal price)',
                ],
                url: url('/app/limousine/booking/' . $booking->id),
            ));
        } catch (Throwable $e) {
            Log::warning('Abdullah web: the night-approval email failed', ['booking' => $booking->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param  array<string, mixed>  $priced
     * @param  string  $nightProblem  why Abdullah could not approve it himself at night ('' = he did not try)
     */
    private function tellTeam(LimoBooking $booking, AbdullahWebChat $chat, array $priced, string $nightProblem = ''): void
    {
        try {
            $facts = [
                'reference' => (string) $booking->reference,
                'customer' => (string) $chat->customer_name,
                'amount' => WebPricing::money((float) $priced['total']),
                'trips' => count($booking->legs()->get()),
            ];

            $access = app(AccessControl::class);
            $abdullah = app(Abdullah::class);
            foreach (User::query()->get() as $user) {
                if ($user->isPaused() || ! $access->allows($user, 'limousine.booking', Permission::Write)) {
                    continue;
                }
                $abdullah->tell($user, 'web_booking', $facts, 'web:booking:' . $booking->id);
            }

            $to = WebSettings::teamEmail();
            if ($to !== '' && WebSettings::mayEmailTeam()) {
                Mail::to($to)->send(new WebTeamMail(
                    subjectLine: "Abdullah's sale " . $booking->reference . ' — please approve' . ($nightProblem !== '' ? ' (he could not approve it himself tonight)' : ''),
                    intro: ($nightProblem !== ''
                        ? 'Abdullah tried to approve this normal-price booking himself at night and could not: ' . $nightProblem . '. It is STILL WAITING and the customer has no payment link yet. '
                        : '')
                        . 'Abdullah took a booking on the website. Please check a car and driver are free, then Approve or Decline it in the ERP (Limousine → Bookings).',
                    summary: (string) $chat->summary,
                    facts: [
                        'Booking' => (string) $booking->reference,
                        'Customer' => (string) $chat->customer_name,
                        'Phone' => (string) $chat->customer_phone,
                        'Email' => (string) ($chat->customer_email ?? ''),
                        'Total' => WebPricing::money((float) $priced['total']),
                        'Full price' => WebPricing::money((float) $priced['full_price']),
                    ],
                    url: url('/app/limousine/booking'),
                ));
            }
        } catch (Throwable $e) {
            Log::warning('Abdullah web: telling the team failed', ['booking' => $booking->id, 'error' => $e->getMessage()]);
        }
    }
}
