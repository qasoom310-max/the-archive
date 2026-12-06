<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use InvalidArgumentException;

/** A price that cannot be worked out; the message is translated and safe to show. */
final class FarePriceException extends InvalidArgumentException
{
}
