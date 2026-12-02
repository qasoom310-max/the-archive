<?php

declare(strict_types=1);

use App\Erp\Pricing\PricingPortalPing;
use App\Erp\Pricing\PricingVersion;
use App\Erp\Pricing\PricingWriter;
use App\Models\Pricing\PricingService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-12-02, for the chauffeur fares:
 * - Extra hours are 10 / 15 / 20 / 30 BD (Sedan / SUV / Luxury SUV / Luxury), what Abdullah
 *   was told, instead of 12 / 17 / 19 / 45. Changed only where the old number is still there.
 * - The shortest chauffeur booking is 3 hours: a "3 hours" package is added, switched OFF and
 *   without prices. The Fares page refuses to switch it on until every car has a price, so
 *   nothing is ever offered at 0.
 * - The Ford Expedition (SUV) and the Mercedes Vito (Luxury SUV) both take 6 large bags with
 *   all seats in use. Only the original numbers (4 and 5) are changed.
 *
 * Written as one save through PricingWriter, like the Fares page: one logged entry in the
 * activity log, one version bump; then the website is told to fetch the new fares.
 */
return new class extends Migration
{
    private const EXTRA_HOURS = ['sedan' => [12.0, 10.0], 'suv' => [17.0, 15.0], 'lsuv' => [19.0, 20.0], 'luxury' => [45.0, 30.0]];

    public function up(): void
    {
        if (! Schema::hasTable('pricing_options') || ! Schema::hasTable('pricing_extra_hours')) {
            return;
        }
        $service = PricingService::query()->find('chauffeur');
        if ($service === null) {
            return;
        }

        $writer = app(PricingWriter::class);
        $before = PricingVersion::current();
        $version = $writer->transaction('Chauffeur in Bahrain', function () use ($writer, $service): array {
            $changes = [];

            foreach (self::EXTRA_HOURS as $car => [$old, $new]) {
                $current = DB::table('pricing_extra_hours')->where('service_id', $service->id)->where('car_id', $car)->value('amount');
                if ($current !== null && abs((float) $current - $old) < 0.0005) {
                    $line = $writer->setExtraHour($service, $car, $new);
                    if ($line !== null) {
                        $changes[] = $line;
                    }
                }
            }

            if (! DB::table('pricing_options')->where('service_id', $service->id)->where(fn ($q) => $q->where('code', 'h3')->orWhere('hours', 3))->exists()) {
                $first = DB::table('pricing_options')->where('service_id', $service->id)->min('sort');
                DB::table('pricing_options')->insert([
                    'service_id' => $service->id, 'code' => 'h3', 'label_en' => '3 hours', 'label_ar' => '٣ ساعات',
                    'hours' => 3, 'sort' => max(0, ((int) ($first ?? 1)) - 1), 'active' => false,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $changes[] = 'option "3 hours" added (off until priced)';
            }

            if (Schema::hasTable('pricing_cars')) {
                foreach (['suv' => 4, 'lsuv' => 5] as $car => $oldBags) {
                    if (DB::table('pricing_cars')->where('id', $car)->where('bags', $oldBags)->update(['bags' => 6, 'updated_at' => now()]) > 0) {
                        $changes[] = "car/{$car} bags {$oldBags} → 6";
                    }
                }
            }

            return $changes;
        });

        // Tell the website, as the Fares page does. A website that cannot be reached never
        // stops a deploy; the next save or `php artisan pricing:republish` sends it again.
        if ($version > $before) {
            try {
                app(PricingPortalPing::class)->send($version);
            } catch (\Throwable $e) {
                Log::warning('Fares changed by migration, website not told', ['error' => $e->getMessage()]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pricing_options')) {
            // Only the empty package this migration added; once priced it stays.
            $option = DB::table('pricing_options')->where('service_id', 'chauffeur')->where('code', 'h3')->where('active', false)->first();
            if ($option !== null && (! Schema::hasTable('pricing_rates') || ! DB::table('pricing_rates')->where('option_id', $option->id)->exists())) {
                DB::table('pricing_options')->where('id', $option->id)->delete();
            }
        }
    }
};
