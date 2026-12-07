<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Autorização excecional de avaliações após a saída do aluno (E09).
 *
 * Por omissão, uma inscrição que já não está ativa não recebe avaliações novas.
 * Quando há autoridade para isso, a exceção fica escrita na própria inscrição:
 * quando, quem e com que justificação. É ESTADO DE DESTINO — não viaja nas
 * cópias de segurança nem é escrito pelo restauro; a trilha de auditoria guarda
 * o mesmo registo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $table): void {
            $table->timestamp('late_assessment_authorized_at')->nullable();
            $table->foreignId('late_assessment_authorized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('late_assessment_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('enrollments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('late_assessment_authorized_by');
            $table->dropColumn(['late_assessment_authorized_at', 'late_assessment_reason']);
        });
    }
};
