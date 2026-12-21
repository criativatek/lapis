<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'higher_education_exam_attempts',
        'higher_education_improvements',
        'higher_education_component_scores',
        'higher_education_components',
        'higher_education_regimes',
    ];

    public function up(): void
    {
        Schema::create('higher_education_regimes', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_id')->unique()->constrained('classes')->restrictOnDelete();
            $table->decimal('global_minimum', 5, 2)->default('9.50');
            $table->decimal('improvement_max', 4, 2)->default('1.50');
            $table->decimal('exam_minimum', 5, 2)->default('9.50');
            $table->decimal('exam_max_score', 6, 2)->default('20.00');
            $table->decimal('portfolio_cap', 5, 2)->nullable()->default('5.00');
            $table->json('criteria')->nullable();
            $table->timestamps();
        });
        Schema::create('higher_education_components', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('regime_id')->constrained('higher_education_regimes')->restrictOnDelete();
            $table->string('label', 120);
            $table->unsignedSmallInteger('position');
            $table->decimal('weight', 5, 2);
            $table->decimal('minimum_value', 6, 2)->nullable();
            $table->decimal('minimum_base', 6, 2)->default('20.00');
            $table->decimal('max_score', 6, 2)->default('20.00');
            $table->boolean('allows_portfolio')->default(false);
            $table->timestamps();
        });
        Schema::create('higher_education_component_scores', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('component_id')->constrained('higher_education_components')->restrictOnDelete();
            $table->foreignId('enrollment_id')->constrained('enrollments')->restrictOnDelete();
            $table->decimal('score', 6, 2)->nullable();
            $table->string('status', 16);
            $table->decimal('portfolio_points', 5, 2)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['component_id', 'enrollment_id'], 'he_component_scores_component_enrollment_unique');
        });
        Schema::create('higher_education_improvements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_id')->constrained('classes')->restrictOnDelete();
            $table->foreignId('enrollment_id')->unique()->constrained('enrollments')->restrictOnDelete();
            $table->decimal('value', 4, 2);
            $table->text('justification');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('higher_education_exam_attempts', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_id')->constrained('classes')->restrictOnDelete();
            $table->foreignId('enrollment_id')->constrained('enrollments')->restrictOnDelete();
            $table->string('season', 16);
            $table->date('taken_on')->nullable();
            $table->decimal('score', 6, 2)->nullable();
            $table->string('status', 16);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException("Cannot drop {$table}: it contains records.");
            }
        }
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }
};
