<?php

declare(strict_types=1);

namespace Modules\Rental\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The website car catalogue's connection, one row per database (Rent Car Fares
 * step 3). See the migration for why it has its own secret.
 *
 * @property int $id
 * @property string|null $shared_secret
 * @property bool $enabled
 * @property string|null $site_url
 * @property int $version
 * @property string $booking_mode  request (built) | instant (not available yet)
 * @property string|null $notify_emails  who gets each website booking request (default info@wanaanbahrain.com)
 * @property string|null $manager_emails  who is reminded of a request left over an hour (default: the notify list)
 */
final class RentalCatalogueConfiguration extends Model
{
    protected $table = 'rental_catalogue_configuration';

    /** @var list<string> */
    protected $fillable = ['shared_secret', 'enabled', 'site_url', 'booking_mode', 'notify_emails', 'manager_emails'];

    public const MODE_REQUEST = 'request';

    /** Pay at once on the website. The switch exists; the flow is not built yet. */
    public const MODE_INSTANT = 'instant';

    /** @var array<string, mixed> */
    protected $attributes = ['enabled' => false, 'version' => 0, 'booking_mode' => 'request'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['shared_secret' => 'encrypted', 'enabled' => 'boolean', 'version' => 'integer'];
    }

    public static function current(): self
    {
        if (! Schema::hasTable('rental_catalogue_configuration')) {
            return new self();
        }

        return self::query()->orderBy('id')->firstOrNew([]);
    }

    /** Open: switched on AND a secret to verify against. */
    public function isConfigured(): bool
    {
        return $this->enabled && (string) $this->shared_secret !== '';
    }

    /**
     * Raise the catalogue version by one and return it. Call inside the
     * caller's transaction (or after its commit), never for a rolled-back save.
     */
    public static function bumpVersion(): int
    {
        if (! Schema::hasTable('rental_catalogue_configuration')) {
            return 0;
        }

        return (int) DB::transaction(function (): int {
            $row = DB::table('rental_catalogue_configuration')->orderBy('id')->lockForUpdate()->first();
            if ($row === null) {
                DB::table('rental_catalogue_configuration')->insert(['version' => 1, 'enabled' => false, 'created_at' => now(), 'updated_at' => now()]);

                return 1;
            }
            $next = (int) $row->version + 1;
            DB::table('rental_catalogue_configuration')->where('id', $row->id)->update(['version' => $next, 'updated_at' => now()]);

            return $next;
        });
    }
}
