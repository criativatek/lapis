<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exempt AI accounts. Additive: their totals are kept apart from the regular
 * ones in the month row, their calls are marked so that they never count
 * against anybody's quota, and their vendor credential has a place of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_budget_months', function (Blueprint $table) {
            $table->unsignedBigInteger('exempt_reserved_micros')->default(0);
            $table->unsignedBigInteger('exempt_settled_micros')->default(0);
            // The highest informative threshold already raised this month.
            $table->unsignedBigInteger('exempt_alerted_micros')->default(0);
        });

        Schema::table('ai_usage_events', function (Blueprint $table) {
            $table->boolean('budget_exempt')->default(false);
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            // Encrypted by the model, like `ai_api_key`.
            $table->text('ai_admin_api_key')->nullable();
            $table->dateTime('ai_admin_credential_set_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn(['ai_admin_api_key', 'ai_admin_credential_set_at']);
        });

        Schema::table('ai_usage_events', function (Blueprint $table) {
            $table->dropColumn('budget_exempt');
        });

        Schema::table('ai_budget_months', function (Blueprint $table) {
            $table->dropColumn(['exempt_reserved_micros', 'exempt_settled_micros', 'exempt_alerted_micros']);
        });
    }
};
