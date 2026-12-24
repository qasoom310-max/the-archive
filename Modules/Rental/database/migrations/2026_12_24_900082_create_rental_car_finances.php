<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How each car the company owns was bought: in cash, or by installments.
 *
 * `rental_car_finances` holds one answer per car. For installments it carries
 * what the owner types (who is paid, the monthly payment, the first payment the
 * page follows, the last payment and its amount when that one differs); the
 * payments left and the balance are counted from these, never stored.
 *
 * `rental_car_finance_payments` holds one row per installment marked paid, with
 * the bank's transaction number and who confirmed it and when. A payment that
 * is taken back is kept and marked cancelled, so the statement of a car always
 * shows what happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rental_car_finances')) {
            Schema::create('rental_car_finances', function (Blueprint $table): void {
                $table->id();
                // One answer per car. A plain reference: a car with an answer
                // cannot be deleted (Vehicle::deletionReferences).
                $table->unsignedBigInteger('vehicle_id')->unique();
                $table->string('kind', 20); // cash | installments
                $table->string('payee')->nullable();
                $table->decimal('monthly_amount', 12, 3)->default(0);
                // Only when the last payment is not the monthly amount.
                $table->decimal('last_amount', 12, 3)->nullable();
                $table->date('first_due_on')->nullable();
                $table->date('last_due_on')->nullable();
                // The last day the "payment due" reminder went out for this car,
                // so a second run on the same day sends nothing twice.
                $table->date('last_reminded_on')->nullable();
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('rental_car_finance_payments')) {
            Schema::create('rental_car_finance_payments', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('car_finance_id');
                // Which installment this pays: its date on the car's schedule.
                $table->date('due_on');
                $table->decimal('amount', 12, 3);
                $table->date('paid_on');
                $table->string('transaction_no', 100);
                $table->unsignedBigInteger('confirmed_by_user_id')->nullable();
                $table->dateTime('confirmed_at');
                $table->dateTime('cancelled_at')->nullable();
                $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
                $table->timestamps();

                $table->index(['car_finance_id', 'due_on'], 'rcf_pay_finance_due');
                $table->index('paid_on', 'rcf_pay_paid_on');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_car_finance_payments');
        Schema::dropIfExists('rental_car_finances');
    }
};
