<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the security deposit was actually handed over, when and how. Until
 * now the order only knew the deposit AMOUNT and assumed it was taken at
 * handover, so nothing could say "paid" on the order, the invoice or the
 * receipt, and a payment link could not collect it.
 *
 * The deposit is kept apart from advance_amount on purpose: the advance is
 * rental money the reports count as income; a deposit is the customer's money
 * we hold and give back.
 *
 * Orders already handed over (active / closed) or whose deposit was already
 * settled are marked received with the deposit's amount, because that is what
 * happened at the counter. Drafts and cancelled orders start at nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rental_orders') || Schema::hasColumn('rental_orders', 'deposit_received')) {
            return;
        }

        Schema::table('rental_orders', function (Blueprint $table): void {
            $table->decimal('deposit_received', 10, 3)->default(0)->after('deposit');
            $table->dateTime('deposit_received_at')->nullable()->after('deposit_received');
            $table->string('deposit_received_method', 32)->nullable()->after('deposit_received_at');
            $table->unsignedBigInteger('deposit_received_by_user_id')->nullable()->after('deposit_received_method');
        });

        DB::table('rental_orders')
            ->where('deposit', '>', 0)
            ->where(function ($q): void {
                $q->whereIn('state', ['active', 'closed'])
                    ->orWhere('deposit_status', '!=', 'held');
            })
            ->update([
                'deposit_received' => DB::raw('deposit'),
                'deposit_received_at' => DB::raw('COALESCE(started_at, created_at)'),
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('rental_orders', 'deposit_received')) {
            return;
        }

        Schema::table('rental_orders', function (Blueprint $table): void {
            $table->dropColumn(['deposit_received', 'deposit_received_at', 'deposit_received_method', 'deposit_received_by_user_id']);
        });
    }
};
