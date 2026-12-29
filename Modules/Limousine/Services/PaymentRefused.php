<?php

declare(strict_types=1);

namespace Modules\Limousine\Services;

/**
 * A payment the office tried to record that would be wrong to record: more
 * than is still owed, or the same payment a second time a moment after the
 * first. The message is written for the person at the desk.
 */
final class PaymentRefused extends \RuntimeException {}
