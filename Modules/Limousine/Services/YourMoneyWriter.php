<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use App\Erp\Activity\ActivityLogger;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Modules\Limousine\Models\LimoSafetyMoney;
use Modules\Limousine\Support\YourMoney;

/**
 * Writes the one thing the "Your money" page keeps of its own: the safety
 * money. It is the owner's alone, which is checked here as well as on the
 * page. Nothing is overwritten: a new amount is a new row.
 */
final class YourMoneyWriter
{
    public function __construct(private readonly ActivityLogger $activity) {}

    /**
     * Set the safety money: the amount the owner never counts as free to
     * spend. Zero is an answer too ("I keep none").
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function setSafety(User $by, string $typed): LimoSafetyMoney
    {
        if (! $by->isSuperAdmin()) {
            throw new AuthorizationException('Only the owner sets the safety money.');
        }

        $amount = PayListWriter::amount($typed);
        if ($amount === null) {
            throw ValidationException::withMessages(['safetyAmount' => __('Type the amount in numbers only, like 500 or 500.500.')]);
        }
        if ($amount > YourMoney::MAX_SAFETY) {
            throw ValidationException::withMessages(['safetyAmount' => __('That amount is too large. Check it and type it again.')]);
        }

        $row = LimoSafetyMoney::query()->create(['amount' => $amount, 'set_by_user_id' => $by->id]);

        // The figure stays out of the activity list: every admin reads that
        // list, and this page is the owner's.
        $this->activity->logFor($row, 'created', __('Safety money was set'), $by);

        return $row;
    }
}
