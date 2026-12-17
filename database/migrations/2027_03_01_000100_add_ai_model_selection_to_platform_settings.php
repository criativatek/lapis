<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the AI model is chosen: by hand, or automatically (docs/ai-core-contract.md).
 *
 * `manual` IS THE DEFAULT, INCLUDING FOR THE ROW THAT ALREADY EXISTS. Publishing
 * must change nothing and call nobody: automatic selection starts only when an
 * administrator turns it on. Provider, model, switch and credential are not
 * touched here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->string('ai_model_mode', 16)->default('manual');
            // A newer model that is not adopted without a person saying so.
            $table->string('ai_model_pending', 64)->nullable();
            $table->timestamp('ai_model_changed_at')->nullable();
            $table->timestamp('ai_model_checked_at')->nullable();
            // A category slug, never a vendor's message.
            $table->string('ai_model_failure', 32)->nullable();
            $table->timestamp('ai_model_failed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn([
                'ai_model_mode',
                'ai_model_pending',
                'ai_model_changed_at',
                'ai_model_checked_at',
                'ai_model_failure',
                'ai_model_failed_at',
            ]);
        });
    }
};
