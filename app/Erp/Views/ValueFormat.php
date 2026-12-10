<?php

declare(strict_types=1);

namespace App\Erp\Views;

use App\Erp\Money\Currencies;
use BackedEnum;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * Shared value normalisation for the metadata-driven List/Kanban views.
 *
 * Eloquent enum-cast columns (e.g. an order's `state`) surface as enum
 * *objects*, which cannot be cast to string in Blade. These helpers keep
 * the engine generic: any column — enum or scalar — stays renderable and
 * groupable without the views knowing the concrete model.
 */
final class ValueFormat
{
    /**
     * Stable identity/grouping key. For a backed enum this is the backing
     * value (so it matches the arch stage `value`s); for a pure enum, the
     * case name. Null becomes the empty string.
     */
    public static function key(mixed $value): string
    {
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        return $value === null ? '' : (string) $value;
    }

    /**
     * Human-facing value for display in a cell/badge. An enum exposing a
     * `label()` method is rendered with it; otherwise the backing value
     * (backed enum) or case name (pure enum). Non-enums pass through
     * untouched so Carbon/number formatting downstream still applies.
     */
    public static function label(mixed $value): mixed
    {
        if (! $value instanceof UnitEnum) {
            return $value;
        }

        if (method_exists($value, 'label')) {
            return $value->label();
        }

        return $value instanceof BackedEnum ? $value->value : $value->name;
    }

    /**
     * Tailwind color *name* (e.g. 'emerald', 'red') for a status-style
     * value, when the enum exposes a `color()` method. Returns null for
     * scalars or enums without one — the caller falls back to a neutral
     * default. The list/kanban templates map this through a `match` to
     * concrete Tailwind classes so the JIT compiler can see every class
     * literal at build time (Tailwind doesn't generate dynamic strings).
     */
    public static function color(mixed $value): ?string
    {
        if (! $value instanceof UnitEnum) {
            return null;
        }

        if (! method_exists($value, 'color')) {
            return null;
        }

        $color = $value->color();

        return is_string($color) && $color !== '' ? $color : null;
    }

    /**
     * Format a scalar amount through the active currency (from Settings
     * → General → Default currency). The single entry point used by the
     * generic list-view template for any column declared `format: money`
     * — keeps the engine ignorant of which model's column it's painting.
     */
    public static function money(mixed $value): string
    {
        if (is_int($value) || is_float($value) || is_string($value) || $value === null) {
            return Currencies::format($value);
        }

        return (string) $value;
    }

    /**
     * A payment method's name, as people read it. One place, because "Transfer"
     * alone is also a kind of limousine trip (an airport transfer), and in
     * Arabic the two need different words: a payment is a BANK transfer.
     */
    public static function paymentMethod(?string $method): string
    {
        $key = strtolower(trim((string) $method));

        return match ($key) {
            '' => '',
            'cash' => (string) __('Cash'),
            'card', 'credit_card' => (string) __('Card'),
            'benefit' => (string) __('Benefit'),
            'transfer', 'bank_transfer' => (string) __('Bank transfer'),
            'online' => (string) __('Online (Tap)'),
            default => (string) __(ucfirst(str_replace('_', ' ', $key))),
        };
    }

    /**
     * A column's value as the plain text it reads on screen — the single
     * formatter behind both the list-view table and every export of it
     * (CSV/Excel/PDF/Print), so a downloaded sheet can never disagree with
     * what the screen showed for the same cell.
     *
     * `toggle` reads as Yes/No here even though the live table never calls
     * this for a toggle column (it draws an interactive switch instead) —
     * a CSV has nowhere to put a switch, so export is the first caller that
     * actually reaches this arm.
     */
    public static function cell(mixed $value, string $format): string
    {
        if ($value === null) {
            return '—';
        }

        $value = self::label($value);

        return match ($format) {
            'number' => is_numeric($value) ? number_format((float) $value, 2) : (string) $value,
            'money' => is_numeric($value) ? self::money($value) : (string) $value,
            'date' => $value instanceof Carbon ? $value->isoFormat('DD-MMM-YYYY') : (string) $value,
            'datetime' => $value instanceof Carbon ? $value->isoFormat('DD-MMM-YYYY HH:mm') : (string) $value,
            'bool', 'toggle' => $value ? 'Yes' : 'No',
            default => (string) $value,
        };
    }
}
