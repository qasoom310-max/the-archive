<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Erp\Money\Currencies;
use App\Erp\Money\DisplayCurrency;
use App\Erp\Money\ExchangeRateService;
use App\Erp\Money\ExchangeRateUnavailable;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `?currency=SAR` on an invoice or receipt download prints its amounts in that
 * currency at today's rate. Put on the download and export routes only, never
 * on a screen: the screens always show the database's own currency.
 *
 * The whole response is built inside the conversion (a print view is rendered
 * before the route pipeline hands the response back), and the file name gets
 * the currency code so two copies of one invoice can be told apart.
 */
final class ConvertDocumentCurrency
{
    public function __construct(private readonly ExchangeRateService $rates) {}

    public function handle(Request $request, Closure $next): Response
    {
        $code = $request->query('currency');
        if (! is_string($code) || trim($code) === '') {
            return $next($request);
        }

        try {
            $display = DisplayCurrency::for(strtoupper(trim($code)), $this->rates);
        } catch (ExchangeRateUnavailable $e) {
            // A plain page that says why: the framework's 503 page would show
            // only "Service Unavailable", which reads like the system is down.
            $message = e((string) __("Today's rate for :currency could not be fetched. Try again in a minute, or download without a currency.", ['currency' => $e->currency]));

            return response('<!doctype html><meta charset="utf-8"><title>' . e((string) __('Currency')) . '</title>'
                . '<p style="font-family:system-ui,sans-serif;max-width:36rem;margin:3rem auto;line-height:1.5">' . $message . '</p>', 503)
                ->header('Content-Type', 'text/html; charset=UTF-8');
        }

        if ($display === null) {
            return $next($request);
        }

        /** @var Response $response */
        $response = Currencies::showingIn($display, static fn (): mixed => $next($request));

        $disposition = $response->headers->get('Content-Disposition');
        if (is_string($disposition)) {
            $response->headers->set('Content-Disposition', (string) preg_replace_callback(
                '/filename=("?)([^";]+)\1/',
                static fn (array $m): string => 'filename=' . $m[1] . $display->filename($m[2]) . $m[1],
                $disposition,
            ));
        }

        return $response;
    }
}
