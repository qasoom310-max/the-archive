<?php

declare(strict_types=1);

use App\Erp\Pricing\PricingWriter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-12-22: the website gets a page for Qatar to Riyadh and one for
 * Kuwait to Riyadh, each offering every trip a customer might ask for, and
 * their fares need a place on the Website fares page.
 *
 * Two services are added, "qatar" and "kuwait", one row per place. Every row
 * is switched OFF and has no price: these fares do not exist anywhere yet and
 * an invented one would be published as a promise. The Fares page refuses to
 * switch a row on until every car has a price, and a service with no priced
 * row is never published, so nothing reaches the website until the owner types
 * his prices.
 *
 * Not here on purpose:
 *  - Bahrain. A trip between Bahrain and Qatar or Kuwait already has a price,
 *    on the Bahrain → Saudi Arabia page (the "Riyadh / Qatar / Kuwait" row).
 *    The website reads that one, so the same trip cannot have two prices.
 *  - Qatar on the Kuwait page. Kuwait ↔ Qatar is the "Kuwait" row of the Qatar
 *    page, for the same reason.
 *
 * Only where the Saudi service exists: these fares belong to the one database
 * that publishes fares to the website, never to Main or another business.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const CARS = ['sedan', 'suv', 'lsuv', 'luxury'];

    /** @var array<string, array{0: string, 1: string}> */
    private const SAUDI = [
        'riyadh' => ['Riyadh', 'الرياض'],
        'dammam' => ['Dammam', 'الدمام'],
        'khobar' => ['Khobar', 'الخبر'],
        'dhahran' => ['Dhahran', 'الظهران'],
        'qatif' => ['Qatif', 'القطيف'],
        'jubail' => ['Jubail', 'الجبيل'],
        'ahsa' => ['Al-Ahsa', 'الأحساء'],
    ];

    /** @var array<string, array{name_en: string, name_ar: string, extra: array<string, array{0: string, 1: string}>}> */
    private const SERVICES = [
        'qatar' => [
            'name_en' => 'Transfers to and from Qatar',
            'name_ar' => 'التوصيل من وإلى قطر',
            'extra' => ['kuwait' => ['Kuwait', 'الكويت']],
        ],
        'kuwait' => [
            'name_en' => 'Transfers to and from Kuwait',
            'name_ar' => 'التوصيل من وإلى الكويت',
            'extra' => [],
        ],
    ];

    public function up(): void
    {
        foreach (['pricing_services', 'pricing_options', 'pricing_service_vehicles', 'pricing_offers', 'pricing_cars'] as $table) {
            if (! Schema::hasTable($table)) {
                return;
            }
        }
        if (! DB::table('pricing_services')->where('id', 'ksa')->exists()) {
            return;
        }

        app(PricingWriter::class)->transaction('Qatar and Kuwait fares', function (): array {
            $changes = [];
            $sort = (int) DB::table('pricing_services')->max('sort');
            $cars = DB::table('pricing_cars')->whereIn('id', self::CARS)->pluck('id')->all();

            foreach (self::SERVICES as $id => $service) {
                if (DB::table('pricing_services')->where('id', $id)->exists()) {
                    continue;
                }

                $sort += 10;
                DB::table('pricing_services')->insert([
                    'id' => $id,
                    'name_en' => $service['name_en'],
                    'name_ar' => $service['name_ar'],
                    'ask_en' => 'Which place?',
                    'ask_ar' => 'أي مكان؟',
                    'note_en' => 'Per car, driver included.',
                    'note_ar' => 'لكل سيارة شامل السائق.',
                    // Two full one-ways: no discount on the way back is promised
                    // until the owner sets one, and the website and the staff
                    // assistant then quote a return the same way.
                    'return_factor' => 2.00,
                    'estimated' => false,
                    'sort' => $sort,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach (self::CARS as $index => $car) {
                    if (in_array($car, $cars, true)) {
                        DB::table('pricing_service_vehicles')->insert([
                            'service_id' => $id, 'car_id' => $car, 'sort' => ($index + 1) * 10,
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }

                $row = 0;
                foreach (self::SAUDI + $service['extra'] as $code => [$en, $ar]) {
                    $row += 10;
                    DB::table('pricing_options')->insert([
                        'service_id' => $id, 'code' => $code, 'label_en' => $en, 'label_ar' => $ar,
                        'sort' => $row, 'active' => false,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }

                DB::table('pricing_offers')->insert([
                    'service_id' => $id, 'active' => false, 'percent' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                $changes[] = sprintf('service "%s" added, every row off until priced', $service['name_en']);
            }

            return $changes;
        });

        // The website is not told: nothing it shows has changed. A service with
        // no priced row is not published.
    }

    public function down(): void
    {
        if (! Schema::hasTable('pricing_services') || ! Schema::hasTable('pricing_options') || ! Schema::hasTable('pricing_rates')) {
            return;
        }

        // Only a service nobody has priced; once it carries a fare it stays.
        foreach (array_keys(self::SERVICES) as $id) {
            $options = DB::table('pricing_options')->where('service_id', $id)->pluck('id');
            if ($options->isNotEmpty() && DB::table('pricing_rates')->whereIn('option_id', $options)->exists()) {
                continue;
            }
            // Children first, by hand: not every database enforces the cascade.
            foreach (['pricing_offers', 'pricing_service_vehicles', 'pricing_options'] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->where('service_id', $id)->delete();
                }
            }
            DB::table('pricing_services')->where('id', $id)->delete();
        }
    }
};
