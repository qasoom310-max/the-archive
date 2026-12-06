<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Rental\Models\FareCar;
use Modules\Rental\Models\FareCarImage;

/**
 * Turns an uploaded car picture into the website's three 4:3 sizes, so every car
 * on the site looks the same whatever the team uploads (the old site mixed
 * 825×619, 640×480, 1240×766…):
 *
 *  - `<name>.jpg`      1600×1200 (master, crisp on a phone at 2×)
 *  - `<name>-600.jpg`   600×450  (car cards)
 *  - `<name>-300.jpg`   300×225  (lists)
 *
 * The picture is centre-cropped to 4:3, never stretched. Files go to the public
 * disk under `rental_fare_cars/` with unguessable names (the bucket is excluded
 * from the deploy rsync so a deploy never wipes it).
 */
final class FareCarImages
{
    public const BUCKET = 'rental_fare_cars';

    /** Width => height of each copy; the first is the master. */
    public const SIZES = [1600 => 1200, 600 => 450, 300 => 225];

    /** Uploads larger than this are refused before decoding (bytes). */
    public const MAX_BYTES = 12 * 1024 * 1024;

    /** Store a picture for a card; the first picture becomes the main one. */
    public function add(FareCar $car, string $sourcePath): FareCarImage
    {
        $count = $car->images()->count();
        if ($count >= FareCar::MAX_GALLERY + 1) {
            throw new InvalidArgumentException(__('A car can have one main picture and up to :n more.', ['n' => FareCar::MAX_GALLERY]));
        }

        $path = $this->store($sourcePath);

        return $car->images()->create([
            'path' => $path,
            'is_main' => $count === 0,
            'sort' => $count,
        ]);
    }

    /** Make one picture the card's main picture. */
    public function makeMain(FareCarImage $image): void
    {
        FareCarImage::query()->where('fare_car_id', $image->fare_car_id)->update(['is_main' => false]);
        $image->forceFill(['is_main' => true])->save();
    }

    /** Delete a picture and its files; another becomes main if it was. */
    public function remove(FareCarImage $image): void
    {
        $wasMain = $image->is_main;
        $carId = $image->fare_car_id;
        $image->deleteFiles();
        $image->delete();

        if ($wasMain) {
            $next = FareCarImage::query()->where('fare_car_id', $carId)->orderBy('sort')->orderBy('id')->first();
            $next?->forceFill(['is_main' => true])->save();
        }
    }

    /**
     * Crop and resize the source into the three sizes and save them.
     * Returns the master's path on the public disk.
     */
    public function store(string $sourcePath): string
    {
        if (! function_exists('imagecreatefromstring')) {
            throw new InvalidArgumentException(__('Pictures cannot be processed on this server (the GD extension is missing).'));
        }
        $size = @filesize($sourcePath);
        if ($size === false || $size > self::MAX_BYTES) {
            throw new InvalidArgumentException(__('The picture is too large (12 MB at most).'));
        }
        $info = @getimagesize($sourcePath);
        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new InvalidArgumentException(__('Upload a JPG, PNG or WebP picture.'));
        }
        $source = @imagecreatefromstring((string) file_get_contents($sourcePath));
        if ($source === false) {
            throw new InvalidArgumentException(__('That file could not be read as a picture.'));
        }

        [$cropX, $cropY, $cropW, $cropH] = self::cropBox(imagesx($source), imagesy($source));
        $name = self::BUCKET . '/' . Str::random(40);
        $master = $name . '.jpg';

        foreach (self::SIZES as $width => $height) {
            $canvas = imagecreatetruecolor($width, $height);
            // A white background behind transparent PNG/WebP areas.
            imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
            imagecopyresampled($canvas, $source, 0, 0, $cropX, $cropY, $width, $height, $cropW, $cropH);
            ob_start();
            imagejpeg($canvas, null, 85);
            $bytes = (string) ob_get_clean();
            imagedestroy($canvas);

            Storage::disk('public')->put($width === array_key_first(self::SIZES) ? $master : $name . '-' . $width . '.jpg', $bytes);
        }
        imagedestroy($source);

        return $master;
    }

    /**
     * The largest centred 4:3 box inside a picture: [x, y, width, height].
     *
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    public static function cropBox(int $width, int $height): array
    {
        if ($width * 3 > $height * 4) {
            // Wider than 4:3: trim the sides.
            $cropW = intdiv($height * 4, 3);

            return [intdiv($width - $cropW, 2), 0, $cropW, $height];
        }
        // Taller than 4:3: trim top and bottom.
        $cropH = intdiv($width * 3, 4);

        return [0, intdiv($height - $cropH, 2), $width, $cropH];
    }
}
