<?php

declare(strict_types=1);

namespace Modules\Limousine\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\URL;
use Modules\Limousine\Support\ShortDriverLink;

/**
 * Opens a short driver link: checks its code and sends the driver on to the
 * full signed address, where every usual check still happens.
 */
final class ShortDriverLinkController
{
    public function trip(string $code): RedirectResponse
    {
        $n = ShortDriverLink::decode('d', $code, 3);
        abort_if($n === null, 404);

        return redirect()->to(URL::signedRoute('limousine.driver_trip.show', $this->params($n)));
    }

    public function bills(string $code): RedirectResponse
    {
        $n = ShortDriverLink::decode('b', $code, 4);
        abort_if($n === null, 404);

        // The fourth number was the 48-hour expiry; bills links no longer
        // expire, so a link sent before the change works again too.
        return redirect()->to(URL::signedRoute('limousine.driver_bills.show', $this->params($n)));
    }

    /**
     * @param  list<int>  $n
     * @return array<string, int>
     */
    private function params(array $n): array
    {
        $params = ['leg' => $n[1], 'driver' => $n[2]];
        if ($n[0] > 0) {
            $params['ws'] = $n[0];
        }

        return $params;
    }
}
