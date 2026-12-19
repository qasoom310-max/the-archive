<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monday's pay list: what is in the bank (typed by a person, never worked
 * out), the owner's yes to the names waiting, and "wait until a day" for one
 * name.
 *
 * Nothing here is deleted or overwritten. A new bank amount is a new row. A
 * yes taken back for one name is marked on its row. A wait that is ended
 * early is marked, and one that is changed is a new row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('limo_bank_amounts')) {
            Schema::create('limo_bank_amounts', function (Blueprint $table): void {
                $table->id();
                $table->decimal('amount', 14, 3);
                $table->unsignedBigInteger('typed_by_user_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('limo_pay_approvals')) {
            Schema::create('limo_pay_approvals', function (Blueprint $table): void {
                $table->id();
                // The pay day the list was for, and what it showed at the yes.
                $table->date('pay_day');
                $table->decimal('total', 12, 3);
                $table->unsignedInteger('names');
                // The bank amount typed that day. Null: nobody had typed it.
                $table->decimal('bank_amount', 14, 3)->nullable();
                $table->unsignedBigInteger('approved_by_user_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('limo_pay_approval_names')) {
            Schema::create('limo_pay_approval_names', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('approval_id')->index();
                // Who the yes is for: driver | company | agent, and which one.
                $table->string('payee_kind', 16)->index();
                $table->unsignedBigInteger('driver_id')->nullable()->index();
                $table->unsignedBigInteger('agent_id')->nullable()->index();
                $table->string('company_key', 191)->nullable()->index();
                $table->string('payee_name', 191);
                // What this yes added for the name.
                $table->decimal('amount', 12, 3);
                $table->unsignedInteger('trips')->default(0);
                // Everything owed to the name at the yes (what an earlier yes
                // covered included), and all that had been paid to it by then.
                // Together they are the most the name can be paid under this
                // yes: money paid since counts against it.
                $table->decimal('owed', 12, 3)->default(0);
                $table->decimal('paid_before', 14, 3)->default(0);
                // The lines the owner saw, in thousandths of a dinar:
                // line id ("t12", "rest") => {left: owed on it then, full: what the whole trip was worth then}.
                $table->json('lines');
                // Taken back for this name (the owner asked to wait).
                $table->timestamp('withdrawn_at')->nullable();
                $table->unsignedBigInteger('withdrawn_by_user_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('limo_pay_waits')) {
            Schema::create('limo_pay_waits', function (Blueprint $table): void {
                $table->id();
                $table->string('payee_kind', 16)->index();
                $table->unsignedBigInteger('driver_id')->nullable()->index();
                $table->unsignedBigInteger('agent_id')->nullable()->index();
                $table->string('company_key', 191)->nullable()->index();
                $table->string('payee_name', 191);
                // The name is back on the list on this day.
                $table->date('until');
                $table->string('reason', 500);
                // What was waiting for the name when the owner asked to wait.
                $table->decimal('amount', 12, 3)->default(0);
                $table->unsignedBigInteger('held_by_user_id')->nullable();
                // Ended before its day (the owner, or a newer wait for the name).
                $table->timestamp('ended_at')->nullable();
                $table->unsignedBigInteger('ended_by_user_id')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('limo_pay_waits');
        Schema::dropIfExists('limo_pay_approval_names');
        Schema::dropIfExists('limo_pay_approvals');
        Schema::dropIfExists('limo_bank_amounts');
    }
};
