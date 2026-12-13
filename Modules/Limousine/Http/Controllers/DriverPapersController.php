<?php

declare(strict_types=1);

namespace Modules\Limousine\Http\Controllers;

use App\Erp\Security\AccessControl;
use App\Erp\Security\Permission;
use App\Erp\Tenancy\WorkspaceManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Modules\Limousine\Models\LimoLeg;
use Modules\Limousine\Services\DriverPapers;

/**
 * The driver's papers, from his trip link: the welcome paper for this trip and
 * his Wanaan authorization letter.
 *
 * Public like the trip page: the signed address (trip + driver) is the
 * credential and the trip must still be his and not cancelled. The
 * authorization is a POST, so a link preview or a page refresh never counts
 * as the driver taking his letter.
 */
final class DriverPapersController
{
    /**
     * The two addresses the trip page links to, signed like the page itself.
     *
     * @return array{welcome: string, authorization: string}
     */
    public static function links(LimoLeg $leg, Request $request): array
    {
        $params = ['leg' => $leg->id, 'driver' => $leg->driver_id];
        $ws = $request->query('ws');
        if (is_string($ws) && ctype_digit($ws)) {
            $params['ws'] = (int) $ws;
        }

        return [
            'welcome' => URL::signedRoute('limousine.driver_trip.welcome', $params),
            'authorization' => URL::signedRoute('limousine.driver_trip.authorization', $params),
        ];
    }

    public function welcome(int $leg, int $driver, Request $request, DriverPapers $papers): Response
    {
        return $this->inBusiness($request, function () use ($leg, $driver, $request, $papers): Response {
            $trip = $this->trip($leg, $driver, $request);
            $welcome = $trip !== null ? $papers->welcomeFor($trip) : null;
            if ($trip === null || $welcome === null || $welcome['pax'] === '') {
                return $this->say('This link no longer works. Call the office.', 'هذا الرابط لم يعد يعمل. اتصل بالمكتب.', 410);
            }

            return $this->pdf($papers->welcomePdf($welcome['pax'], $welcome['flight']), 'welcome-' . $this->slug((string) $trip->reference) . '.pdf');
        });
    }

    public function authorization(int $leg, int $driver, Request $request, DriverPapers $papers): Response
    {
        return $this->inBusiness($request, function () use ($leg, $driver, $request, $papers): Response {
            if ($this->trip($leg, $driver, $request) === null || ! DriverPapers::ready()) {
                return $this->say('This link no longer works. Call the office.', 'هذا الرابط لم يعد يعمل. اتصل بالمكتب.', 410);
            }

            $authorization = $papers->take($driver);
            if ($authorization === null) {
                $until = $papers->current($driver)?->valid_until->isoFormat('D MMM YYYY') ?? '';

                return $this->say(
                    'You already downloaded your authorization. It is valid until ' . $until . '. If you lost it, ask the office for a new one.',
                    'لقد حمّلت التخويل من قبل، وهو صالح حتى ' . $until . '. إذا فقدته اطلب من المكتب تخويلاً جديداً.',
                    422,
                );
            }

            return $this->pdf($papers->authorizationPdf($authorization), 'authorization-' . $authorization->reference() . '.pdf');
        });
    }

    /** The office's own welcome paper: any name and flight number, typed. */
    public function staffWelcome(Request $request, DriverPapers $papers): Response
    {
        app(AccessControl::class)->authorize(Auth::user(), 'limousine.booking', Permission::Read);
        $data = $request->validate([
            'pax' => ['required', 'string', 'max:80'],
            'flight' => ['nullable', 'string', 'max:20'],
        ]);

        return $this->pdf($papers->welcomePdf((string) $data['pax'], (string) ($data['flight'] ?? '')), 'welcome-' . ($this->slug((string) $data['pax']) ?: 'paper') . '.pdf');
    }

    private function pdf(string $bytes, string $filename): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function say(string $en, string $ar, int $status): Response
    {
        $page = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Wanaan</title></head>'
            . '<body style="font-family:system-ui,sans-serif;margin:0;padding:32px 20px;background:#f1f5f9;color:#0f172a">'
            . '<div style="max-width:420px;margin:0 auto;background:#fff;border-radius:20px;padding:24px;font-size:17px;line-height:1.6">'
            . '<p style="margin:0;font-weight:600">' . e($en) . '</p><p dir="rtl" style="margin:14px 0 0;font-weight:600">' . e($ar) . '</p>'
            . '</div></body></html>';

        return response($page, $status);
    }

    private function slug(string $text): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $text), '-');
    }

    /** The trip, if the link is genuine and the trip is still this driver's and not cancelled. */
    private function trip(int $leg, int $driver, Request $request): ?LimoLeg
    {
        if (! $request->hasValidSignature()) {
            return null;
        }

        $trip = LimoLeg::query()->find($leg);

        return $trip !== null && (int) $trip->driver_id === $driver && $trip->status !== LimoLeg::STATUS_CANCELLED
            ? $trip
            : null;
    }

    /**
     * @template T
     * @param  Closure(): T  $callback
     * @return T
     */
    private function inBusiness(Request $request, Closure $callback): mixed
    {
        $ws = $request->query('ws');

        return app(WorkspaceManager::class)->runFor(is_string($ws) && ctype_digit($ws) ? (int) $ws : null, $callback);
    }
}
