<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SUBSTITUIÇÕES DE DOCENTES NUMA TURMA (docs/product-direction.md §2.1 e §2.7;
 * docs/membership-lifecycle.md «Substituições»).
 *
 * Uma linha diz que UMA LIGAÇÃO de `class_teachers` existe por causa de uma substituição, e
 * até quando:
 *  - `temporary`: o substituto leciona a turma (ligação `co_teacher`) enquanto o titular, que
 *    mantém a titularidade e o acesso, está ausente;
 *  - `handover`: o anterior titular, depois de a titularidade passar a outra pessoa, fica com
 *    acesso só de consulta (ligação `observer`) para a passagem de testemunho.
 *
 * NÃO É REGRA DE ACESSO. `class_teachers` continua a ser a única fonte de permissões: é a
 * ligação que dá acesso, e é apagando-a que o acesso cessa. Esta tabela guarda o que a ligação
 * não guarda — de que tipo é, o fim previsto e o fim efetivo — e é por ela que a cessação se
 * faz no dia certo.
 *
 * DATAS, no dia civil da organização:
 *  - `starts_on`: o dia em que começou;
 *  - `expected_end_on`: fim PREVISTO, só informação e pendência; nunca retira acesso;
 *  - `ends_on`: fim EFETIVO, o ÚLTIMO DIA de acesso (inclusivo). Pode marcar-se com
 *    antecedência. No dia seguinte a ligação é apagada;
 *  - `ended_at`: quando a ligação foi de facto apagada (nulo = em vigor), com a razão.
 *
 * CHAVES como em `class_teachers`: a turma é CASCADE (sai com ela) e as pessoas são RESTRICT.
 * Sem `organization_id`: a organização resolve-se pela turma.
 *
 * REVERSÃO: recusa-se quando há linhas — são a única memória de que uma ligação é de um
 * substituto e de quando o acesso tem de cessar. O rollback é só de código.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('class_substitutions')) {
            return;
        }

        Schema::create('class_substitutions', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('class_id')->constrained('classes')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('kind', 16);
            $table->date('starts_on');
            $table->date('expected_end_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->string('end_reason', 24)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['class_id', 'ended_at'], 'class_substitutions_class_ended_idx');
            $table->index(['user_id', 'ended_at'], 'class_substitutions_user_ended_idx');
            $table->index(['ended_at', 'ends_on'], 'class_substitutions_due_idx');
        });

        $this->addCheck('class_substitutions_kind_check', "kind IN ('temporary','handover')");
        $this->addCheck('class_substitutions_end_reason_check', "end_reason IS NULL OR end_reason IN ('ended','withdrawn','expired','became_owner','link_removed')");
        $this->addCheck('class_substitutions_end_check', '(ended_at IS NULL AND end_reason IS NULL AND ended_by IS NULL) OR (ended_at IS NOT NULL AND end_reason IS NOT NULL)');
        $this->addCheck('class_substitutions_dates_check', '(expected_end_on IS NULL OR expected_end_on >= starts_on) AND (ends_on IS NULL OR ends_on >= starts_on)');
        // A passagem de testemunho é sempre delimitada: nasce com o fim efetivo marcado.
        $this->addCheck('class_substitutions_handover_check', "kind <> 'handover' OR ends_on IS NOT NULL");
    }

    public function down(): void
    {
        if (! Schema::hasTable('class_substitutions')) {
            return;
        }

        if (DB::table('class_substitutions')->exists()) {
            throw new RuntimeException(
                'Há substituições gravadas: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        Schema::dropIfExists('class_substitutions');
    }

    protected function addCheck(string $name, string $expression): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE class_substitutions ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
