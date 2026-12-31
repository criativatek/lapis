<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Os encerramentos de conta pendentes: um encerramento cuja janela terminou mas que não pôde ser
 * concluído porque um ficheiro (a fotografia de um aluno ou o ficheiro de uma pauta exportada)
 * não foi eliminado. Uma linha por conta (`user_id` único): o estado, as tentativas, a causa
 * técnica da última falha e a confirmação da resolução no Backoffice.
 *
 * Migração aditiva. SEM TEXTO LIVRE E SEM CAMINHOS: `failures` guarda só referências técnicas
 * controladas (o tipo de ficheiro, a tabela e o id do registo, o disco e um motivo de vocabulário
 * fechado) — nunca o nome nem o caminho de um ficheiro.
 *
 * Tabela da plataforma, não de uma organização: só o Backoffice a lê.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_closure_incidents', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // pending: o encerramento não foi concluído e a conta continua bloqueada;
            // resolved: uma tentativa seguinte concluiu-o; confirmed: a resolução foi confirmada.
            $table->string('status', 16);
            $table->unsignedInteger('attempts')->default(1);
            // As contagens da última tentativa falhada.
            $table->unsignedInteger('student_photos_failed')->default(0);
            $table->unsignedInteger('evaluation_sheet_files_failed')->default(0);
            $table->json('failures')->nullable();
            $table->timestamp('first_failed_at');
            $table->timestamp('last_failed_at');
            $table->timestamp('last_attempt_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'last_failed_at'], 'account_closure_incidents_status');
        });

        // Em MySQL, a base de dados também guarda os valores fechados.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE account_closure_incidents ADD CONSTRAINT account_closure_incidents_status_check CHECK (status IN ('pending','resolved','confirmed'))");
        }
    }

    public function down(): void
    {
        // É o registo de que um encerramento ficou por concluir e de quem confirmou a resolução:
        // uma reversão com registos para, em vez de os apagar calada.
        if (Schema::hasTable('account_closure_incidents') && DB::table('account_closure_incidents')->exists()) {
            throw new RuntimeException('Cannot drop account_closure_incidents: it contains records.');
        }

        Schema::dropIfExists('account_closure_incidents');
    }
};
