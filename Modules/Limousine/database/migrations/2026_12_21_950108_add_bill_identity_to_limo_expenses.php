<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * What tells one scanned bill from another, kept on the expense so the same
 * bill cannot be entered twice: the number printed on it (as printed, and as
 * letters and digits only for matching) and the fingerprint of its photo.
 *
 * Expenses already saved from a bill are filled in where it can be known:
 * from the driver's bill they came from (its number and photo fingerprint),
 * or by fingerprinting the photo kept with the expense.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_expenses') || Schema::hasColumn('limo_expenses', 'bill_hash')) {
            return;
        }

        Schema::table('limo_expenses', function (Blueprint $table): void {
            $table->string('bill_no', 60)->nullable();
            $table->string('bill_no_key', 60)->nullable()->index();
            $table->string('bill_hash', 64)->nullable()->index();
        });

        $this->backfill();
    }

    private function backfill(): void
    {
        $disk = Storage::disk('local');
        $fromDrivers = Schema::hasTable('limo_driver_bills') && Schema::hasColumn('limo_driver_bills', 'photo_hash');

        DB::table('limo_expenses')->whereNotNull('bill_path')->orderBy('id')->select(['id', 'bill_path'])
            ->chunkById(200, function ($rows) use ($disk, $fromDrivers): void {
                foreach ($rows as $row) {
                    $hash = null;
                    $number = '';

                    if ($fromDrivers) {
                        $bill = DB::table('limo_driver_bills')->where('expense_id', $row->id)->first(['photo_hash', 'draft']);
                        if ($bill !== null) {
                            $hash = is_string($bill->photo_hash) && $bill->photo_hash !== '' ? $bill->photo_hash : null;
                            $draft = is_string($bill->draft) ? json_decode($bill->draft, true) : null;
                            $number = is_array($draft) ? trim((string) ($draft['bill_no'] ?? '')) : '';
                        }
                    }

                    if ($hash === null) {
                        try {
                            $path = (string) $row->bill_path;
                            $hash = $path !== '' && $disk->exists($path) ? hash('sha256', (string) $disk->get($path)) : null;
                        } catch (\Throwable) {
                            $hash = null;
                        }
                    }

                    $key = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($number));
                    DB::table('limo_expenses')->where('id', $row->id)->update([
                        'bill_hash' => $hash,
                        'bill_no' => $number !== '' ? mb_substr($number, 0, 60) : null,
                        'bill_no_key' => mb_strlen($key) >= 3 ? mb_substr($key, 0, 60) : null,
                    ]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasTable('limo_expenses') && Schema::hasColumn('limo_expenses', 'bill_hash')) {
            Schema::table('limo_expenses', function (Blueprint $table): void {
                $table->dropIndex(['bill_no_key']);
                $table->dropIndex(['bill_hash']);
                $table->dropColumn(['bill_no', 'bill_no_key', 'bill_hash']);
            });
        }
    }
};
