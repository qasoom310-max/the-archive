<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Rent Car Fares extras become ONE shared list (owner, 2026-12-06, option B),
 * replacing the per-car rows of `rental_fare_extras`:
 *
 *  - rental_extras: child seat, extra driver, cleaning, full insurance… with one
 *    price, per day or per booking. `price_per_car` lets each car set its own
 *    price (full insurance costs more on a luxury car).
 *  - rental_fare_car_extra: per car, each shared extra on or off, and its own
 *    price when the extra allows it.
 *
 * Any existing per-car rows move across before the old table is dropped: one
 * shared extra per English name (its most common price becomes the shared
 * price), each car linked with its on/off, and a car whose price differs keeps
 * it as an override (the extra is then marked price_per_car). What moved is logged.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('rental_extras')) {
            Schema::create('rental_extras', function (Blueprint $table): void {
                $table->id();
                $table->string('name_en');
                $table->string('name_ar')->nullable();
                $table->decimal('price', 10, 3)->default(0);
                $table->string('per', 10)->default('booking'); // day | booking
                $table->boolean('price_per_car')->default(false);
                $table->boolean('active')->default(true);
                $table->unsignedInteger('sort')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('rental_fare_car_extra')) {
            Schema::create('rental_fare_car_extra', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('fare_car_id')->constrained('rental_fare_cars')->cascadeOnDelete();
                $table->foreignId('extra_id')->constrained('rental_extras')->cascadeOnDelete();
                $table->boolean('enabled')->default(true);
                $table->decimal('price_override', 10, 3)->nullable();
                $table->unique(['fare_car_id', 'extra_id']);
            });
        }

        if (Schema::hasTable('rental_fare_extras')) {
            $this->moveOldRows();
            Schema::drop('rental_fare_extras');
        }
    }

    private function moveOldRows(): void
    {
        $rows = DB::table('rental_fare_extras')->orderBy('sort')->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return;
        }

        $moved = [];
        DB::transaction(function () use ($rows, &$moved): void {
            $sort = (int) DB::table('rental_extras')->max('sort');
            foreach ($rows->groupBy(fn ($r): string => mb_strtolower(trim((string) $r->name_en))) as $group) {
                $first = $group->first();
                // The price most cars charge becomes the shared one.
                $shared = (float) $group->countBy(fn ($r): string => number_format((float) $r->price, 3, '.', ''))->sortDesc()->keys()->first();
                $differs = $group->contains(fn ($r): bool => abs((float) $r->price - $shared) > 0.0005);

                $extraId = DB::table('rental_extras')->insertGetId([
                    'name_en' => trim((string) $first->name_en),
                    'name_ar' => $group->pluck('name_ar')->filter()->first(),
                    'price' => $shared,
                    'per' => in_array($first->per, ['day', 'booking'], true) ? $first->per : 'booking',
                    'price_per_car' => $differs,
                    'active' => true,
                    'sort' => ++$sort,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $byCar = $group->unique('fare_car_id')->keyBy('fare_car_id');
                foreach (DB::table('rental_fare_cars')->pluck('id') as $carId) {
                    $row = $byCar->get($carId);
                    // A car that did not offer this extra before keeps not offering it.
                    if ($row === null) {
                        DB::table('rental_fare_car_extra')->insert(['fare_car_id' => $carId, 'extra_id' => $extraId, 'enabled' => false, 'price_override' => null]);

                        continue;
                    }
                    $override = abs((float) $row->price - $shared) > 0.0005 ? (float) $row->price : null;
                    DB::table('rental_fare_car_extra')->insert([
                        'fare_car_id' => $carId,
                        'extra_id' => $extraId,
                        'enabled' => (bool) $row->enabled,
                        'price_override' => $override,
                    ]);
                }
                $moved[] = trim((string) $first->name_en) . ' (' . $group->count() . ' car row(s), shared ' . $shared . ($differs ? ', per-car prices kept' : '') . ')';
            }
        });

        Log::info('Rental: per-car extras moved to the shared list: ' . implode('; ', $moved));
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_fare_car_extra');
        Schema::dropIfExists('rental_extras');
        if (! Schema::hasTable('rental_fare_extras')) {
            Schema::create('rental_fare_extras', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('fare_car_id')->constrained('rental_fare_cars')->cascadeOnDelete();
                $table->string('name_en');
                $table->string('name_ar')->nullable();
                $table->decimal('price', 10, 3)->default(0);
                $table->string('per', 10)->default('booking');
                $table->boolean('enabled')->default(true);
                $table->unsignedInteger('sort')->default(0);
                $table->timestamps();
            });
        }
    }
};
