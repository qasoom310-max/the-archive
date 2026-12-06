<?php

declare(strict_types=1);

namespace Modules\Rental\Services;

use Illuminate\Support\Facades\DB;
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

    /**
     * Pictures with more pixels than this are refused before GD decodes them:
     * an 8000×6000 photo needs ~200 MB of memory to open and would crash the
     * request, and an EXIF rotation briefly needs a second copy. 12 million pixels
     * (4000×3000) is ample for the 1600×1200 the site needs and stays under ~100 MB.
     */
    public const MAX_PIXELS = 12_000_000;

    /**
     * Store a picture for a card; the first picture becomes the main one.
     * The count and the main flag are decided under a lock, so two uploads at
     * the same moment can neither pass the limit nor both become main.
     */
    public function add(FareCar $car, string $sourcePath): FareCarImage
    {
        if ($car->images()->count() >= FareCar::MAX_GALLERY + 1) {
            throw new InvalidArgumentException(__('A car can have one main picture and up to :n more.', ['n' => FareCar::MAX_GALLERY]));
        }

        // The slow part (decoding and resizing) runs before the lock.
        $path = $this->store($sourcePath);

        try {
            return DB::transaction(function () use ($car, $path): FareCarImage {
                FareCar::query()->whereKey($car->id)->lockForUpdate()->first();
                $existing = FareCarImage::query()->where('fare_car_id', $car->id)->get(['id', 'is_main']);
                if ($existing->count() >= FareCar::MAX_GALLERY + 1) {
                    throw new InvalidArgumentException(__('A car can have one main picture and up to :n more.', ['n' => FareCar::MAX_GALLERY]));
                }

                return $car->images()->create([
                    'path' => $path,
                    'is_main' => ! $existing->contains('is_main', true),
                    'sort' => $existing->count(),
                ]);
            });
        } catch (\Throwable $e) {
            // Nothing points at the files any more: don't leave them behind.
            Storage::disk('public')->delete([$path, self::sizePath($path, 600), self::sizePath($path, 300)]);
            throw $e;
        }
    }

    /** Make one picture the card's main picture (exactly one). */
    public function makeMain(FareCarImage $image): void
    {
        DB::transaction(function () use ($image): void {
            FareCarImage::query()->where('fare_car_id', $image->fare_car_id)->whereKeyNot($image->id)->update(['is_main' => false]);
            $image->forceFill(['is_main' => true])->save();
        });
    }

    /**
     * Delete a picture; another becomes main if it was. The row goes first and
     * the files only after, so a failure never leaves a row pointing at
     * deleted files.
     */
    public function remove(FareCarImage $image): void
    {
        $wasMain = $image->is_main;
        $carId = $image->fare_car_id;
        DB::transaction(function () use ($image, $wasMain, $carId): void {
            $image->delete();
            if ($wasMain) {
                $next = FareCarImage::query()->where('fare_car_id', $carId)->orderBy('sort')->orderBy('id')->first();
                $next?->forceFill(['is_main' => true])->save();
            }
        });
        $image->deleteFiles();
    }

    /** The path of one of the smaller copies (600 or 300 wide) of a master path. */
    public static function sizePath(string $master, int $width): string
    {
        return preg_replace('/\.jpg$/', '-' . $width . '.jpg', $master) ?? $master;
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
        if ((int) $info[0] * (int) $info[1] > self::MAX_PIXELS) {
            throw new InvalidArgumentException(__('The picture is too big to process (more than 12 million pixels). Make it smaller and try again.'));
        }
        $source = @imagecreatefromstring((string) file_get_contents($sourcePath));
        if ($source === false) {
            throw new InvalidArgumentException(__('That file could not be read as a picture.'));
        }
        if ($info[2] === IMAGETYPE_JPEG) {
            $source = self::uprightFromExif($source, $sourcePath);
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
     * A phone photo is stored sideways with an EXIF "Orientation" saying how to
     * turn it; GD ignores that, so the car would show on its side. Turn it the
     * way the camera meant. Without the exif extension the picture is left as is.
     */
    public static function uprightFromExif(\GdImage $image, string $path): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }
        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return self::orient($image, $orientation);
    }

    /**
     * Apply an EXIF orientation (1–8) to an image. imagerotate() turns
     * anticlockwise, so -90 is a quarter turn clockwise.
     *   2 mirror · 3 half turn · 4 upside-down mirror · 5 mirror + clockwise
     *   6 clockwise · 7 mirror + anticlockwise (as flip + clockwise) · 8 anticlockwise
     */
    public static function orient(\GdImage $image, int $orientation): \GdImage
    {
        [$flip, $angle] = match ($orientation) {
            2 => [IMG_FLIP_HORIZONTAL, 0],
            3 => [null, 180],
            4 => [IMG_FLIP_VERTICAL, 0],
            5 => [IMG_FLIP_VERTICAL, -90],
            6 => [null, -90],
            7 => [IMG_FLIP_HORIZONTAL, -90],
            8 => [null, 90],
            default => [null, 0],
        };
        if ($flip !== null) {
            imageflip($image, $flip);
        }
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);

        return $rotated === false ? $image : $rotated;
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
