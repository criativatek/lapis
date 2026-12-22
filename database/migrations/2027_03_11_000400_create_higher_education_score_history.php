<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Histórico das classificações do Ensino Superior: uma linha por alteração, nunca
 * editada nem apagada. Guarda o valor anterior e o novo, a cotação da prova nesse
 * momento, quem e quando. O identificador da última linha de uma célula é a sua
 * revisão: um pedido feito sobre uma revisão antiga é recusado como conflito.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('higher_education_score_events', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_id')->constrained('classes')->restrictOnDelete();
            $table->foreignId('enrollment_id')->constrained('enrollments')->restrictOnDelete();
            // score: uma prova (component_id); improvement: o acréscimo de melhoria; exam: uma tentativa.
            $table->string('subject', 16);
            $table->foreignId('component_id')->nullable()->constrained('higher_education_components')->restrictOnDelete();
            $table->foreignId('exam_attempt_id')->nullable()->constrained('higher_education_exam_attempts')->restrictOnDelete();
            $table->string('action', 24);
            $table->string('previous_status', 16)->nullable();
            $table->decimal('previous_value', 6, 2)->nullable();
            $table->decimal('previous_portfolio_points', 5, 2)->nullable();
            $table->string('new_status', 16)->nullable();
            $table->decimal('new_value', 6, 2)->nullable();
            $table->decimal('new_portfolio_points', 5, 2)->nullable();
            // A cotação (ou a base do exame) no momento do registo: o significado do valor.
            $table->decimal('max_score', 6, 2)->nullable();
            $table->text('justification')->nullable();
            $table->text('reason')->nullable();
            // Identifica o envio que produziu a linha (um lote, uma operação coletiva).
            $table->ulid('operation_ulid')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['class_id', 'subject', 'enrollment_id'], 'he_score_events_class_subject_enrollment');
            $table->index(['component_id', 'enrollment_id'], 'he_score_events_component_enrollment');
            $table->index('operation_ulid', 'he_score_events_operation');
        });
    }

    public function down(): void
    {
        if (DB::table('higher_education_score_events')->exists()) {
            throw new RuntimeException('Cannot drop higher_education_score_events: it contains records.');
        }

        Schema::dropIfExists('higher_education_score_events');
    }
};
