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
 * waiting"). Money handed over before that day was never written down, so
 * every name with a trip from before it is asked once. A name whose open
 * trips are all later than that day is new: it was recorded properly from the
 * start and is not asked.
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

    /** The day the list started: when the first name was settled. Null before that. */
    public static function startedAt(): ?Carbon
    {
        $first = LimoStartCleanAnswer::query()
            ->whereIn('answer', [LimoStartCleanAnswer::ALL_PAID, LimoStartCleanAnswer::STILL_WAITING])
            ->orderBy('id')
            ->first();

        return $first?->created_at;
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
            if (isset($unsure[$payee['id']])) {
                $again[$unsure[$payee['id']]] = $payee;

                continue;
            }
            // Trips from after the list started were recorded properly.
            if ($started !== null && $payee['since'] !== null && $payee['since']->gte($started)) {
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
