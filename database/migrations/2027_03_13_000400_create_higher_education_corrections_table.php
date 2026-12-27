<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Histórico das retificações do Ensino Superior (nome e número de estudante, inscrições e unidade
 * curricular): quem, o quê, quando e o valor anterior. Só se acrescenta. Os valores e o motivo ficam
 * cifrados. Migração aditiva: não altera nenhuma tabela existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('higher_education_corrections', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_id')->constrained('classes')->restrictOnDelete();
            $table->foreignId('enrollment_id')->nullable()->constrained('enrollments')->restrictOnDelete();
            $table->string('kind', 32);
            $table->text('previous')->nullable();
            $table->text('new')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['class_id', 'enrollment_id'], 'he_corrections_class_enrollment');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('higher_education_corrections') && DB::table('higher_education_corrections')->exists()) {
            throw new RuntimeException('Cannot drop higher_education_corrections: it contains records.');
        }

        Schema::dropIfExists('higher_education_corrections');
    }
};
