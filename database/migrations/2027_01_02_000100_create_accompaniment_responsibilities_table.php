<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RESPONSABILIDADES MÚLTIPLAS num acompanhamento (docs/domain-model.md §10.11;
 * docs/educacao-especial-decisoes.md, adenda de 2026-12-12).
 *
 * Um profissional acumula responsabilidades sobre o mesmo aluno (coadjuvação em sala E
 * apoio direto, por exemplo). Em vez de dois acompanhamentos do mesmo aluno, o MESMO
 * acompanhamento passa a ter uma LISTA de responsabilidades: uma linha por
 * responsabilidade nesta tabela, nunca repetida (`unique`), sempre do vocabulário fechado
 * (`CHECK` em MySQL/MariaDB) — consultável em SQL, que é como os pedidos de colaboração
 * resolvem «quem acompanha hoje o aluno com a responsabilidade X».
 *
 * A linha é PARTE do acompanhamento (não é história própria): a chave é `cascade`. Quem
 * mudou a lista, e de quê para quê, fica no registo de auditoria.
 *
 * DADOS EXISTENTES. `up()` copia a responsabilidade atual de CADA acompanhamento — vigente,
 * terminado ou agendado — para uma linha. É idempotente (só escreve onde ainda não há
 * linha) e não altera `accompaniments`.
 *
 * A COLUNA ANTIGA FICA. `accompaniments.responsibility` passa a ser a «responsabilidade
 * principal» (a primeira da lista, pela ordem do vocabulário), escrita em paralelo: repor o
 * código da versão anterior continua a funcionar e nada se perde. É legado, a retirar numa
 * versão futura.
 *
 * REVERSÃO. Com um acompanhamento que tenha MAIS DE UMA responsabilidade a reversão
 * RECUSA-SE: a coluna antiga só guarda uma, e as outras perder-se-iam. Sem nenhum, a tabela
 * sai (a coluna antiga tem tudo).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accompaniment_responsibilities')) {
            Schema::create('accompaniment_responsibilities', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('accompaniment_id')->constrained()->cascadeOnDelete();
                $table->string('responsibility', 40);

                $table->unique(['accompaniment_id', 'responsibility'], 'accompaniment_responsibilities_unique');
                $table->index('responsibility', 'accompaniment_responsibilities_responsibility_idx');
            });

            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE accompaniment_responsibilities ADD CONSTRAINT accompaniment_responsibilities_value_check CHECK (responsibility IN ('direct_support','co_teaching','tutoring','class_direction','plan_coordination','consultation'))");
            }
        }

        // Uma linha por acompanhamento que ainda não tem nenhuma: a responsabilidade que já
        // tinha. Correr outra vez não escreve nada.
        DB::statement(
            'INSERT INTO accompaniment_responsibilities (accompaniment_id, responsibility) '
            .'SELECT a.id, a.responsibility FROM accompaniments a '
            .'WHERE NOT EXISTS (SELECT 1 FROM accompaniment_responsibilities r WHERE r.accompaniment_id = a.id)'
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('accompaniment_responsibilities')) {
            return;
        }

        $multiple = DB::table('accompaniment_responsibilities')
            ->select('accompaniment_id')
            ->groupBy('accompaniment_id')
            ->havingRaw('COUNT(*) > 1')
            ->first() !== null;

        if ($multiple) {
            throw new RuntimeException(
                'Há acompanhamentos com mais de uma responsabilidade: a migration não é reversível com esses dados (a coluna antiga só guarda uma). O rollback é só de código.'
            );
        }

        Schema::drop('accompaniment_responsibilities');
    }
};
