<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money to pay: every payment we make to a name we owe money to (an outside
 * driver, another company whose car we used, a person who brought us a job),
 * the trips each payment paid, and the one-time "Start clean" answers.
 *
 * A payment made by mistake is cancelled with a reason, never deleted. A trip
 * can be paid only once for the same name: `limo_payout_trips.active_key` is
 * unique while the payment stands and emptied when the payment is cancelled.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_payouts')) {
            Schema::create('limo_payouts', function (Blueprint $table): void {
                $table->id();
                $table->string('reference')->nullable()->index();
                // Who was paid: driver | company | agent, and which one.
                $table->string('payee_kind', 16)->index();
                $table->unsignedBigInteger('driver_id')->nullable()->index();
                $table->unsignedBigInteger('agent_id')->nullable()->index();
                $table->string('company_key', 191)->nullable()->index();
                $table->string('payee_name', 191);
                // payment = money sent now; before_start = a "Start clean" answer.
                $table->string('kind', 16)->default('payment');
                $table->decimal('amount', 12, 3);
                $table->date('paid_on');
                $table->string('method', 16)->nullable();
                $table->string('proof_path', 500)->nullable();
                $table->string('proof_name', 191)->nullable();
                $table->string('proof_mime', 100)->nullable();
                // Drivers: the row on Driver payments that carries the same money.
                $table->unsignedBigInteger('driver_payment_id')->nullable()->index();
                // Commission: the stamp written on the trips, and the expense written.
                $table->timestamp('paid_mark_at')->nullable();
                $table->unsignedBigInteger('expense_id')->nullable();
                $table->unsignedBigInteger('recorded_by_user_id')->nullable();
                $table->string('note', 500)->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
                $table->string('cancel_reason', 500)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('limo_payout_trips')) {
            Schema::create('limo_payout_trips', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('payout_id')->index();
                // Null for the "left from before" line, which is not one trip.
                $table->unsignedBigInteger('leg_id')->nullable()->index();
                $table->decimal('amount', 12, 3);
                $table->string('label', 191)->nullable();
                // One standing payment per trip and name; null once cancelled.
                $table->string('active_key', 64)->nullable()->unique();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('limo_start_clean_answers')) {
            Schema::create('limo_start_clean_answers', function (Blueprint $table): void {
                $table->id();
                $table->string('payee_kind', 16)->index();
                $table->unsignedBigInteger('driver_id')->nullable()->index();
                $table->unsignedBigInteger('agent_id')->nullable()->index();
                $table->string('company_key', 191)->nullable()->index();
                $table->string('payee_name', 191);
                // all_paid | still_waiting | not_sure
                $table->string('answer', 16);
                // What the system showed when the answer was given.
                $table->decimal('system_amount', 12, 3)->default(0);
                $table->unsignedInteger('system_trips')->default(0);
                $table->decimal('still_waiting', 12, 3)->nullable();
                $table->unsignedBigInteger('payout_id')->nullable();
                $table->unsignedBigInteger('answered_by_user_id')->nullable();
                // Answered again later: the old answer stays, marked as replaced.
                $table->timestamp('withdrawn_at')->nullable();
                $table->unsignedBigInteger('withdrawn_by_user_id')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('limo_start_clean_answers');
        Schema::dropIfExists('limo_payout_trips');
        Schema::dropIfExists('limo_payouts');
    }
};
