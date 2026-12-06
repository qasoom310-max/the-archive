<?php

declare(strict_types=1);

namespace Modules\Rental\Models\Concerns;

use Modules\Rental\Services\FareCatalogue;

/**
 * A model the website car catalogue shows (a card, its pictures, an extra, a
 * delivery place): saving or deleting one bumps the catalogue version once,
 * after commit, and tells the website (Rent Car Fares step 3).
 *
 * On the model, not in the module's service provider, so it holds wherever the
 * model is used — the provider only boots once the module is installed.
 */
trait TouchesFareCatalogue
{
    public static function bootTouchesFareCatalogue(): void
    {
        static::saved(static fn () => FareCatalogue::changed());
        static::deleted(static fn () => FareCatalogue::changed());
    }
}
