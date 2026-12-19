<?php

declare(strict_types=1);

namespace Modules\Limousine\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

/**
 * Another company (or a person) whose car runs a trip of ours: the ONE list
 * the Assign box picks from, so one company has one name.
 *
 * Only the list of names. Each trip keeps its own figure for what we pay
 * them ({@see LimoLeg::$outside_cost}) and still stores the name as text in
 * `outside_company`, which the older readers use.
 *
 * Two spellings are the same company when they match with capitals, spaces
 * and dots ignored ({@see keyFor()}): the rule the money-out check groups by.
 * Nothing is merged further than that.
 *
 * @property int $id
 * @property string $name
 * @property string $name_key
 */
final class LimoOutsideCompany extends Model
{
    protected $table = 'limo_outside_companies';

    public const NAME_MAX = 150;

    /** @var list<string> */
    protected $fillable = ['name', 'name_key'];

    /**
     * The name as it is compared: lower case, letters and digits only. A name
     * with neither ("-", "…") is compared as typed, so it is still one entry.
     */
    public static function keyFor(string $name): string
    {
        $name = trim($name);
        $key = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($name));

        return $key !== '' ? $key : mb_strtolower($name);
    }

    /** The list entry for a name as typed, or null when it is not on the list. */
    public static function forName(?string $name): ?self
    {
        $key = self::keyFor((string) $name);
        if ($key === '') {
            return null;
        }

        return self::query()->where('name_key', $key)->first();
    }

    /**
     * The list entry for a name, added when it is not there yet. Two people
     * adding the same name at the same moment end up with one entry: the
     * unique key refuses the second, which then reads the first.
     */
    public static function resolve(string $name): self
    {
        $name = mb_substr(trim($name), 0, self::NAME_MAX);
        $existing = self::forName($name);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return self::query()->create(['name' => $name, 'name_key' => self::keyFor($name)]);
        } catch (QueryException $e) {
            return self::forName($name) ?? throw $e;
        }
    }

    /**
     * The whole list, by name, as the pickers take it. The value is the NAME:
     * it is what a trip stores and what the box shows in its questions.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_values(self::query()->orderBy('name')->pluck('name')
            ->map(static fn (mixed $name): array => ['value' => (string) $name, 'label' => (string) $name])
            ->all());
    }
}
