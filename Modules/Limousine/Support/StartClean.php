<?php

declare(strict_types=1);

namespace Modules\Limousine\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Modules\Limousine\Models\LimoStartCleanAnswer;

/**
 * Where the one-time "Start clean" stands: which names still need an answer,
 * and which are answered.
 *
 * The list starts the moment the first name is settled ("all paid" or "still
 * waiting"), and that day is set once. Money handed over before it was never
 * written down, so every name with a trip from before it is asked once, about
 * those trips only. A trip driven after that day was recorded properly from
 * the start: it is never part of an answer and is paid from the list, with
 * its proof. A name whose open trips are all later than that day is not asked
 * at all.
 *
 * "Not sure" does not settle a name: it stays in the queue, after the names
 * not asked yet.
 *
 * @phpstan-import-type Payee from MoneyOwed
 * @phpstan-type State array{pending: list<Payee>, answers: Collection<int, LimoStartCleanAnswer>, settled: int, unsure: int, total: int, position: int, started: Carbon|null}
 */
final class StartClean
{
    public function __construct(private readonly MoneyOwed $money) {}

    /**
     * The day the list started: when the first name was settled. Null before
     * that.
     *
     * Set once. An answer that was taken back later still marks the day: if
     * setting the first answer aside moved it, every trip driven since could
     * be closed by an answer, with no proof, and nobody would see it happen.
     */
    public static function startedAt(): ?Carbon
    {
        $first = LimoStartCleanAnswer::query()
            ->whereIn('answer', [LimoStartCleanAnswer::ALL_PAID, LimoStartCleanAnswer::STILL_WAITING])
            ->orderBy('id')
            ->first();

        return $first?->created_at;
    }

    /**
     * The part of a name's open lines an answer may speak for: the lines from
     * before the list started, or all of them while it has not started. Null
     * when there is none, and then the name is not asked.
     *
     * This is the one rule for "what Start clean covers": the queue, the page
     * and the saving all read it here.
     *
     * @param Payee $payee
     * @return Payee|null
     */
    public static function before(array $payee, ?Carbon $started): ?array
    {
        if ($started === null) {
            return $payee;
        }

        $lines = [];
        $fils = 0;
        $trips = 0;
        $since = null;
        foreach ($payee['lines'] as $line) {
            if ($line['at'] === null || ! $line['at']->lt($started)) {
                continue;
            }
            $lines[] = $line;
            $fils += MoneyOwed::fils($line['amount']);
            $trips += $line['leg_id'] !== null ? 1 : 0;
            if ($since === null || $line['at']->lt($since)) {
                $since = $line['at'];
            }
        }
        if ($lines === [] || $fils <= 0) {
            return null;
        }

        $payee['lines'] = $lines;
        $payee['amount'] = MoneyOwed::bd($fils);
        $payee['trips'] = $trips;
        $payee['since'] = $since;

        return $payee;
    }

    /**
     * @param list<Payee>|null $waiting the names owed now, when the caller already worked them out
     * @return State
     */
    public function state(?array $waiting = null, ?Carbon $now = null): array
    {
        $waiting ??= $this->money->waiting($now);
        $started = self::startedAt();

        /** @var Collection<int, LimoStartCleanAnswer> $answers */
        $answers = LimoStartCleanAnswer::query()
            ->whereNull('withdrawn_at')
            ->with('answeredBy:id,name')
            ->orderByDesc('id')
            ->get();

        $settled = [];
        $unsure = [];
        foreach ($answers as $answer) {
            $id = MoneyOwed::id($answer->payee_kind, $answer->payeeKey());
            if ($answer->isFinal()) {
                $settled[$id] = true;
            } else {
                // The oldest "not sure" is asked again first.
                $unsure[$id] = (int) $answer->id;
            }
        }

        $fresh = [];
        $again = [];
        foreach ($waiting as $payee) {
            if (isset($settled[$payee['id']])) {
                continue;
            }
            // Trips from after the list started were recorded properly: a
            // name with nothing older is not asked, "not sure" or not.
            if (self::before($payee, $started) === null) {
                continue;
            }
            if (isset($unsure[$payee['id']])) {
                $again[$unsure[$payee['id']]] = $payee;

                continue;
            }
            $fresh[] = $payee;
        }
        ksort($again);

        $pending = [...$fresh, ...array_values($again)];
        $total = count($settled) + count($pending);

        return [
            'pending' => $pending,
            'answers' => $answers,
            'settled' => count($settled),
            'unsure' => count($again),
            'total' => $total,
            // Skipped names count as passed until only they are left.
            'position' => $fresh !== [] ? count($settled) + count($again) + 1 : count($settled) + 1,
            'started' => $started,
        ];
    }
}
