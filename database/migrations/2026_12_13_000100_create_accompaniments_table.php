<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * O acompanhamento (E13, incremento C): a relação contextual entre UM
 * profissional e UM aluno, numa organização, com responsabilidade, vigência e
 * autoria. É uma segunda origem de acesso ao aluno, a par da turma lecionada, e
 * a âncora do que mais tarde se regista sobre o aluno sem pertencer a nenhuma
 * turma.
 *
 * NADA AQUI SE CHAMA EDUCAÇÃO ESPECIAL. `responsibility` é um vocabulário curto
 * e geral (apoio direto, tutoria, direção de turma…); o que distingue os usos é
 * o tipo, não a tabela.
 *
 * NÃO SE APAGA. Terminar um acompanhamento preenche `ended_at`/`ended_by` e
 * fecha `ends_on`; a história fica. Por isso todas as chaves são `restrict`: uma
 * conta ou um aluno nunca desaparecem levando a história atrás. O mesmo
 * profissional pode ter acompanhamentos sucessivos do mesmo aluno, e vários
 * profissionais podem acompanhar o mesmo aluno — não há `unique`.
 *
 * `purpose` e `shared_note` são texto escrito por uma pessoa sobre uma criança:
 * guardam-se CIFRADOS (cast `encrypted`, em `text` — o cifrado é maior que o
 * claro). Nenhum campo clínico, nenhum anexo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('accompaniments')) {
            return;
        }

        Schema::create('accompaniments', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('student_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('responsibility', 40);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->text('purpose')->nullable();
            $table->text('shared_note')->nullable();
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'user_id', 'ended_at'], 'accompaniments_org_user_ended_idx');
            $table->index(['organization_id', 'student_id', 'ended_at'], 'accompaniments_org_student_ended_idx');
        });

        // A vigência nunca acaba antes de começar. (O SQLite dos testes não o
        // aplica; a base de produção sim — por isso o serviço valida também.)
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE accompaniments ADD CONSTRAINT accompaniments_dates_check CHECK (ends_on IS NULL OR ends_on >= starts_on)');
        }
    }

    /**
     * Com acompanhamentos gravados a reversão RECUSA-SE: a tabela é a única
     * cópia dessa história e dos textos cifrados. O rollback é só de código.
     */
    public function down(): void
    {
        if (! Schema::hasTable('accompaniments')) {
            return;
        }

        if (DB::table('accompaniments')->exists()) {
            throw new RuntimeException(
                'accompaniments tem acompanhamentos gravados: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        Schema::drop('accompaniments');
    }
};
