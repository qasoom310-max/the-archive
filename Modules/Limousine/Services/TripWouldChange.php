<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

use RuntimeException;

/**
 * Putting old receipts on an invoice would make its trip read differently
 * (paid where it read unpaid, or owing a different amount). Thrown inside the
 * step so that step alone is undone ({@see LegacyReceiptBookings}).
 */
final class TripWouldChange extends RuntimeException {}
