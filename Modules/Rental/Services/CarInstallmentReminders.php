<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use App\Erp\Mail\CustomerDocument;
use App\Erp\Mail\CustomerMailer;
use App\Erp\Money\Currencies;
use App\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Modules\Rental\Models\CarFinance;

/**
 * The reminder for car installments: on the day one is due, and every morning
 * while it is late, ONE email goes to the owner and the accountant of the
 * database with every car that is to pay. The bell reads the same list.
 *
 * Once a day: every car on the list is stamped (`last_reminded_on`) when the
 * email went out, and nothing is sent again that day. A day on which no email
 * could be sent is not stamped, so the next run of that day tries again.
 */
final class CarInstallmentReminders
{
    /** Reminders go out from this hour (company time) … */
    public const FROM_HOUR = 8;

    /** … and are not started after this one: nobody is told at night. */
    public const UNTIL_HOUR = 20;

    public function __construct(private readonly CustomerMailer $mailer) {}

    /** The tables are in this database. */
    public static function ready(): bool
    {
        return Schema::hasTable('rental_car_finances')
            && Schema::hasTable('rental_car_finance_payments')
            && Schema::hasTable('rental_vehicles');
    }

    /**
     * Every car with an installment to pay today or earlier, the car with the
     * oldest one first.
     *
     * @return list<array{finance: CarFinance, car: string, payee: string, count: int, late: int, amount: float, oldest: Carbon}>
     */
    public function due(?Carbon $now = null): array
    {
        if (! self::ready()) {
            return [];
        }

        $today = ($now ?? Carbon::now())->toDateString();

        $rows = [];
        $finances = CarFinance::query()
            ->where('kind', CarFinance::KIND_INSTALLMENTS)
            ->with(['payments', 'vehicle'])
            ->get();

        foreach ($finances as $finance) {
            $fils = 0;
            $count = 0;
            $late = 0;
            $oldest = null;
            foreach ($finance->unpaid() as $installment) {
                $day = $installment['due_on']->toDateString();
                if ($day > $today) {
                    break;
                }
                $count++;
                $fils += (int) round($installment['amount'] * 1000);
                $oldest ??= $installment['due_on'];
                if ($day < $today) {
                    $late++;
                }
            }
            if ($count === 0 || $oldest === null) {
                continue;
            }

            $vehicle = $finance->vehicle;
            $name = trim((string) $vehicle?->name);
            $plate = trim((string) $vehicle?->plate_no);

            $rows[] = [
                'finance' => $finance,
                'car' => trim($name . ($plate !== '' ? ' · ' . $plate : '')),
                'payee' => trim((string) $finance->payee),
                'count' => $count,
                'late' => $late,
                'amount' => round($fils / 1000, 3),
                'oldest' => $oldest,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $a['oldest']->toDateString() <=> $b['oldest']->toDateString());

        return $rows;
    }

    /**
     * Who the reminder is for: the owner and the accountant of this database.
     * One who is paused is left out; one without an email address cannot be
     * reached, and the page says so.
     *
     * @return list<User>
     */
    public function people(): array
    {
        $users = User::query()
            ->where(static fn ($q) => $q->where('is_super_admin', true)->orWhere('is_accountant', true))
            ->orderBy('id')
            ->get();

        return array_values($users->filter(static fn (User $user): bool => ! $user->isPaused())->all());
    }

    /** @return list<string> */
    public function addresses(): array
    {
        $addresses = [];
        foreach ($this->people() as $user) {
            $email = strtolower(trim((string) $user->email));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $addresses[$email] = $email;
            }
        }

        return array_values($addresses);
    }

    /**
     * The scheduled run, for the database in use.
     *
     * @return int emails that went out
     */
    public function run(?Carbon $now = null): int
    {
        if (! self::ready()) {
            return 0;
        }

        $now ??= Carbon::now();
        if ($now->hour < self::FROM_HOUR || $now->hour >= self::UNTIL_HOUR) {
            return 0;
        }

        $due = $this->due($now);
        if ($due === []) {
            return 0;
        }

        // Sent already today for every car on the list: nothing more to say.
        $today = $now->toDateString();
        $waiting = array_filter($due, static fn (array $row): bool => $row['finance']->last_reminded_on?->toDateString() !== $today);
        if ($waiting === []) {
            return 0;
        }

        $sent = $this->inEnglish(function () use ($due, $now): int {
            $sent = 0;
            $document = $this->document($due, $now);
            foreach ($this->addresses() as $address) {
                if ($this->mailer->sendToStaff($address, $document)) {
                    $sent++;
                }
            }

            return $sent;
        });

        if ($sent > 0) {
            // Straight on the table: a reminder is not a change to the car's
            // answer, so "last changed" must not move.
            CarFinance::query()->toBase()
                ->whereIn('id', array_map(static fn (array $row): int => (int) $row['finance']->id, $due))
                ->update(['last_reminded_on' => $today]);
        }

        return $sent;
    }

    /**
     * The same email, now, to one person: the button "Send me a test email".
     * It carries today's real list, or says that nothing is to pay today.
     */
    public function sendTest(User $to, ?Carbon $now = null): bool
    {
        $now ??= Carbon::now();

        return $this->inEnglish(fn (): bool => $this->mailer->sendToStaff((string) $to->email, $this->document($this->due($now), $now, test: true)));
    }

    /**
     * The email is written in English whatever language the person pressing
     * the test button works in: one email, read by the owner and the
     * accountant alike, and the layout's own words must match its text.
     *
     * @template T
     *
     * @param  Closure(): T  $send
     * @return T
     */
    private function inEnglish(Closure $send): mixed
    {
        $locale = app()->getLocale();
        app()->setLocale('en');

        try {
            return $send();
        } finally {
            app()->setLocale($locale);
        }
    }

    /**
     * @param  list<array{finance: CarFinance, car: string, payee: string, count: int, late: int, amount: float, oldest: Carbon}>  $due
     */
    private function document(array $due, Carbon $now, bool $test = false): CustomerDocument
    {
        $today = $now->toDateString();
        $total = 0.0;
        $facts = [];
        foreach ($due as $row) {
            $total += $row['amount'];

            $when = $row['late'] === 0
                ? 'due today'
                : ($row['count'] === 1
                    ? 'late, was due ' . $row['oldest']->format('j M Y')
                    : $row['count'] . ' payments, the oldest was due ' . $row['oldest']->format('j M Y'));
            if ($row['late'] > 0 && $row['count'] > 1 && $row['late'] < $row['count']) {
                $when .= ', one is due today';
            }

            $facts[] = [
                $row['car'] !== '' ? $row['car'] : 'Car',
                Currencies::format($row['amount']) . ' · ' . $when . ($row['payee'] !== '' ? ' · ' . $row['payee'] : ''),
            ];
        }

        $cars = count($due);
        if ($cars > 1) {
            $facts[] = ['Total to pay', Currencies::format(round($total, 3))];
        }

        $subject = $cars === 0
            ? 'Car installments: nothing to pay today'
            : 'Car installments to pay: ' . $cars . ($cars === 1 ? ' car, ' : ' cars, ') . Currencies::format(round($total, 3));

        $paragraphs = $cars === 0
            ? ['No car installment is to pay today (' . Carbon::parse($today)->format('j M Y') . ').']
            : ['These car installments are to pay today, or are late. When one is paid, open Car installments, press "Paid" beside the car and type the bank\'s transaction number. This reminder comes every morning until then.'];
        if ($test) {
            array_unshift($paragraphs, 'This is a test of the car installments reminder. It was sent because "Send me a test email" was pressed on the Car installments page.');
        }

        return new CustomerDocument(
            subject: ($test ? 'Test: ' : '') . $subject,
            heading: 'Car installments to pay',
            customerName: 'team',
            paragraphs: $paragraphs,
            facts: $facts,
            attachments: [],
            label: 'Car installments reminder',
            withTerms: false,
            button: ['label' => 'Open Car installments', 'url' => url('/app/rental/car_installments')],
        );
    }
}
