<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The global AI budget ledger. Additive: two new tables, nothing else touched.
 *
 * Amounts are integer millionths of a euro. No column can hold a prompt or an
 * answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_budget_months', function (Blueprint $table) {
            $table->id();
            $table->char('month', 7)->unique();
            $table->unsignedBigInteger('reserved_micros')->default(0);
            $table->unsignedBigInteger('settled_micros')->default(0);
            // The highest alert threshold already raised this month.
            $table->unsignedTinyInteger('alert_level')->default(0);
            $table->dateTime('exhausted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_budget_operations', function (Blueprint $table) {
            $table->id();
            $table->ulid('operation_id')->unique();
            $table->char('month', 7);
            $table->date('day');
            $table->string('funding_source', 16);
            $table->string('provider', 32);
            $table->string('model', 64);
            $table->string('settled_model', 64)->nullable();
            $table->string('capability', 48);
            $table->string('use_case', 48);
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 16);
            $table->string('basis', 16)->nullable();
            $table->unsignedBigInteger('reserved_micros');
            $table->unsignedBigInteger('settled_micros')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            // The prices, exchange rate and surcharge in force at reservation.
            $table->json('pricing');
            $table->dateTime('created_at');
            $table->dateTime('settled_at')->nullable();

            $table->index(['status', 'month'], 'ai_budget_ops_status_month_idx');
            $table->index(['month', 'day'], 'ai_budget_ops_month_day_idx');
            $table->index(['user_id', 'day'], 'ai_budget_ops_user_day_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_budget_operations');
        Schema::dropIfExists('ai_budget_months');
    }
};
