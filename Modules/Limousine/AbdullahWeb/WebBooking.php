<?php

declare(strict_types=1);

namespace Modules\Limousine\AbdullahWeb;

use App\Erp\Abdullah\Abdullah;
use App\Erp\Activity\ActivityLogger;
use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Limousine\Models\AbdullahWebChat;
use Modules\Limousine\Models\AbdullahWebMessage;
use Modules\Limousine\Models\LimoBooking;
use Modules\Limousine\Models\LimoCustomer;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Models\LimoPaymentLink;
use Modules\Limousine\Services\ServiceOrderPortalClient;
use Throwable;

/**
 * A booking Abdullah takes on the website, from registration to the team's
 * decision. It waits as `abdullah_state = pending`: no invoice, no payment
 * link and no "missing driver" chasing until the team approves it.
 */
final class WebBooking
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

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
     * Write the booking down as waiting for the team.
     *
     * @param  list<WebTrip>  $trips
     * @return array{ok: bool, problem: string, booking: ?LimoBooking, priced: array<string, mixed>}
     */
    public function register(AbdullahWebChat $chat, array $trips, string $name, string $phone, string $email, string $summary): array
    {
        $priced = $this->pricing->price($trips, (bool) $chat->first_trip_given, (bool) $chat->extra_given);
        if (! $priced['ok']) {
            return ['ok' => false, 'problem' => $priced['problem'], 'booking' => null, 'priced' => $priced];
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
        $this->tellTeam($booking, $chat, $priced);

        return ['ok' => true, 'problem' => '', 'booking' => $booking, 'priced' => $priced];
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
        if ($booking->getAttribute('abdullah_state') !== self::PENDING) {
            return ['ok' => false, 'link' => '', 'message' => __('This booking was already handled.')];
        }

        $booking->forceFill(['abdullah_state' => self::APPROVED])->save();
        $booking->syncPaymentFromAdvance();
        $booking->syncInvoice();

        $this->activity->logFor($booking, 'updated', "Abdullah's sale approved", $user);
        app(Abdullah::class)->resolve('web:booking:' . $booking->id);

        $url = $this->createLink($booking, $user);
        $chat = $this->chatOf($booking);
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

        return ['ok' => true, 'link' => $url, 'message' => $url !== ''
            ? __('Approved. The payment link was sent to the customer.')
            : __('Approved, but the payment link could not be created. Send it from the booking.')];
    }

    public function reject(LimoBooking $booking, User $user, string $reason): bool
    {
        if ($booking->getAttribute('abdullah_state') !== self::PENDING) {
            return false;
        }

        DB::transaction(function () use ($booking): void {
            $booking->forceFill(['abdullah_state' => self::REJECTED])->save();
            $booking->legs()->update(['status' => LimoLeg::STATUS_CANCELLED]);
            $booking->syncStatusFromLegs();
            $booking->save();
        });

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

    private function createLink(LimoBooking $booking, User $user): string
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
                'created_by_user_id' => $user->id,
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
     * @param  array<string, mixed>  $priced
     */
    private function tellTeam(LimoBooking $booking, AbdullahWebChat $chat, array $priced): void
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
                    subjectLine: "Abdullah's sale " . $booking->reference . ' — please approve',
                    intro: 'Abdullah took a booking on the website. Please check a car and driver are free, then Approve or Decline it in the ERP (Limousine → Bookings).',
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
