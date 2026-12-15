<?php

declare(strict_types=1);

namespace Modules\Limousine\Http\Controllers;

use App\Erp\Export\Concerns\GuardsExport;
use Illuminate\Contracts\View\View;
use Modules\Limousine\Models\LimoDriver;
use Modules\Limousine\Models\LimoPettyAdvance;
use Modules\Limousine\Models\LimoPettyClosing;
use Modules\Limousine\Models\LimoPettyLine;
use Modules\Limousine\Models\LimoPettyMove;

/**
 * The slip of one closing, to print and sign: what the driver carried in, the
 * cash and bills of the period, and what he carries forward. Both sides sign
 * the paper; it is filed with the original bills.
 */
final class PettyClosingSlipController
{
    use GuardsExport;

    public function __invoke(int $closing): View
    {
        $this->authorizeExport('limousine.petty_cash');

        $closing = LimoPettyClosing::query()->findOrFail($closing);

        return view('limousine::petty-closing-slip', [
            'closing' => $closing,
            'driver' => LimoDriver::query()->find($closing->driver_id),
            'advances' => LimoPettyAdvance::query()->where('closing_id', $closing->id)->orderBy('date')->orderBy('id')->get(),
            'lines' => LimoPettyLine::query()->where('closing_id', $closing->id)->with('expense:id,reference')->orderBy('date')->orderBy('id')->get(),
            'moves' => LimoPettyMove::query()->where('closing_id', $closing->id)->orderBy('date')->orderBy('id')->get(),
        ]);
    }
}
