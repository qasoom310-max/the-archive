<?php

declare(strict_types=1);

namespace Modules\Limousine\AbdullahWeb;

use Carbon\CarbonImmutable;

/**
 * One trip a website customer asks for, as the AI read it. Built from
 * untrusted tool input, so every field is coerced. A round trip becomes two
 * legs on the booking (there and back); the amount is never taken from the
 * AI — {@see WebPricing} prices it from the fare tables.
 */
final class WebTrip
{
    public function __construct(
        public readonly string $service,
        public readonly string $car,
        public readonly string $option,
        public readonly bool $roundTrip,
        public readonly float $extraHours,
        public readonly ?CarbonImmutable $pickupAt,
        public readonly ?CarbonImmutable $returnAt,
        public readonly string $from,
        public readonly string $to,
        public readonly string $notes,
    ) {}

    /**
     * @param  array<string, mixed>  $in
     */
    public static function fromInput(array $in): self
    {
        $s = static fn (string $k): string => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';

        return new self(
            service: $s('service'),
            car: $s('car'),
            option: $s('option'),
            roundTrip: (bool) ($in['round_trip'] ?? false),
            extraHours: max(0.0, min(48.0, is_numeric($in['extra_hours'] ?? null) ? (float) $in['extra_hours'] : 0.0)),
            pickupAt: WebPricing::parseDate($s('pickup_at')),
            returnAt: WebPricing::parseDate($s('return_at')),
            from: mb_substr($s('from'), 0, 250),
            to: mb_substr($s('to'), 0, 250),
            notes: mb_substr($s('notes'), 0, 500),
        );
    }

    /**
     * @param  mixed  $list
     * @return list<self>
     */
    public static function listFrom(mixed $list): array
    {
        if (! is_array($list)) {
            return [];
        }

        $trips = [];
        foreach ($list as $item) {
            if (is_array($item)) {
                $trips[] = self::fromInput($item);
            }
        }

        return $trips;
    }

    /**
     * What is still missing before the trip can be written down.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $missing = [];
        foreach (['service' => $this->service, 'car' => $this->car, 'option' => $this->option, 'from' => $this->from] as $field => $value) {
            if ($value === '') {
                $missing[] = $field;
            }
        }
        if ($this->pickupAt === null) {
            $missing[] = 'pickup_at';
        } elseif ($this->pickupAt->lessThan(CarbonImmutable::now('Asia/Bahrain')->subMinutes(5))) {
            $missing[] = 'pickup_at_in_the_past';
        }
        if ($this->roundTrip && $this->returnAt === null) {
            $missing[] = 'return_at';
        }

        return $missing;
    }
}
