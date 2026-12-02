<?php

declare(strict_types=1);

namespace App\Erp\Team;

/**
 * One undone piece of work: which duty, which record, where to fix it.
 */
final class DutyItem
{
    public function __construct(
        public readonly string $duty,
        public readonly string $key,
        public readonly string $ref,
        public readonly string $url,
    ) {}

    /** The line shown to the person, in the current language ("Confirm the payment: R/0012"). */
    public function label(): string
    {
        $duty = DutyCatalog::DUTIES[$this->duty] ?? null;

        return $duty === null ? $this->ref : (string) __($duty['item'], ['ref' => $this->ref]);
    }
}
