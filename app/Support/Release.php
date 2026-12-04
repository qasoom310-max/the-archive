<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Which deploy is live: the commit the deploy wrote to `RELEASE` in the
 * project root just before it uploaded the files.
 *
 * An open page compares this with the one it was loaded with. A phone keeps
 * the ERP open for days (screens change with wire:navigate, never a full
 * load), so without it a page goes on running the code from before a fix,
 * e.g. the trip number still copying the old message without the driver's
 * links after #84. Empty where nothing wrote the file (local, tests): the
 * page then never reloads on its own.
 */
final class Release
{
    private static ?string $id = null;

    public static function id(): string
    {
        if (self::$id === null) {
            $raw = @file_get_contents(base_path('RELEASE'));
            self::$id = is_string($raw) ? substr(preg_replace('/[^0-9a-f]/i', '', $raw) ?? '', 0, 40) : '';
        }

        return self::$id;
    }

    /** For tests: forget what was read. */
    public static function forget(): void
    {
        self::$id = null;
    }
}
