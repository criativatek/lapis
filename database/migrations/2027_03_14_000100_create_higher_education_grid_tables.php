<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Grelhas de correção por questões do Ensino Superior (entrega 1). Migração aditiva: não altera
 * nenhuma tabela existente. Uma grelha pertence a UMA prova do regime (`component_id`) ou a UMA
 * época de exame (`season`) da unidade curricular; alimenta essa classificação apenas depois de o
 * docente confirmar.
 *
 * `group_label` é um rótulo simples de grupo. A entrega 2 (subquestões, critérios) pode acrescentar
 * um `parent_id` a `higher_education_grid_items` sem mexer no que já existe.
 */
return new class extends Migration
{
    private const TABLES = [
        'higher_education_grid_cells',
        'higher_education_grid_students',
        'higher_education_grid_items',
        'higher_education_grids',
    ];

    public function up(): void
    {
        Schema::create('higher_education_grids', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_id')->constrained('classes')->restrictOnDelete();
            $table->foreignId('component_id')->nullable()->unique()->constrained('higher_education_components')->restrictOnDelete();
            $table->string('season', 16)->nullable();
            $table->date('applied_on')->nullable();
            // Sobe a cada alteração das questões: quem edita sobre uma versão antiga é recusado.
            $table->unsignedInteger('revision')->default(1);
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['class_id', 'season'], 'he_grids_class_season_unique');
        });

        Schema::create('higher_education_grid_items', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('grid_id')->constrained('higher_education_grids')->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('group_label', 60)->nullable();
            $table->string('label', 60);
            $table->decimal('max_points', 6, 2);
            $table->timestamps();
        });

        Schema::create('higher_education_grid_cells', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('grid_id')->constrained('higher_education_grids')->restrictOnDelete();
            $table->foreignId('item_id')->constrained('higher_education_grid_items')->restrictOnDelete();
            $table->foreignId('enrollment_id')->constrained('enrollments')->restrictOnDelete();
            // pending (por corrigir) | scored | blank (respondida em branco) | not_applicable
            $table->string('state', 16);
            $table->decimal('points', 6, 2)->nullable();
            // Só sobe: uma célula limpa continua a existir, para um pedido antigo nunca voltar a valer.
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['item_id', 'enrollment_id'], 'he_grid_cells_item_enrollment_unique');
            $table->index(['grid_id', 'enrollment_id'], 'he_grid_cells_grid_enrollment');
        });

        Schema::create('higher_education_grid_students', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('grid_id')->constrained('higher_education_grids')->restrictOnDelete();
            $table->foreignId('enrollment_id')->constrained('enrollments')->restrictOnDelete();
            // pending | absent (faltou) | excused (dispensado)
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('version')->default(1);
            // A linha do histórico que a confirmação desta grelha escreveu para este estudante.
            $table->foreignId('transferred_event_id')->nullable()->constrained('higher_education_score_events')->restrictOnDelete();
            $table->foreignId('transferred_attempt_id')->nullable()->constrained('higher_education_exam_attempts')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['grid_id', 'enrollment_id'], 'he_grid_students_grid_enrollment_unique');
        });
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("Cannot drop {$table}: it contains records.");
            }
        }

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }
};
