<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * One picture of a Rent Car Fares card, stored 4:3 in three sizes on the public
 * disk under `rental_fare_cars/` (see {@see \Modules\Rental\Services\FareCarImages}):
 * `<name>.jpg` 1600×1200, `<name>-600.jpg` 600×450, `<name>-300.jpg` 300×225.
 * `path` is the 1600×1200 master.
 *
 * @property int $id
 * @property int $fare_car_id
 * @property string $path
 * @property bool $is_main
 * @property int $sort
 */
final class FareCarImage extends Model
{
    use \Modules\Rental\Models\Concerns\TouchesFareCatalogue;

    protected $table = 'rental_fare_car_images';

    /** @var list<string> */
    protected $fillable = ['fare_car_id', 'path', 'is_main', 'sort'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_main' => 'boolean', 'sort' => 'integer'];
    }

    /**
     * @return BelongsTo<FareCar, $this>
     */
    public function fareCar(): BelongsTo
    {
        return $this->belongsTo(FareCar::class, 'fare_car_id');
    }

    /** The path of one of the smaller copies (600 or 300 wide). */
    public function sizePath(int $width): string
    {
        return \Modules\Rental\Services\FareCarImages::sizePath($this->path, $width);
    }

    /** @return array{large: string, medium: string, small: string} */
    public function urls(): array
    {
        $disk = Storage::disk('public');

        return ['large' => $disk->url($this->path), 'medium' => $disk->url($this->sizePath(600)), 'small' => $disk->url($this->sizePath(300))];
    }

    /** Remove the files of every size. */
    public function deleteFiles(): void
    {
        Storage::disk('public')->delete([$this->path, $this->sizePath(600), $this->sizePath(300)]);
    }
}
