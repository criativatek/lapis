<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * E17, P2 (docs/domain-model.md §10.1, «Âncora de leitura»): a medida que nasce de uma leitura de
 * resultados guarda, de forma IMUTÁVEL, a observação que a fundamentou — de onde veio (um momento
 * consolidado ou um período lido com os dados de hoje), quando, que domínio, com que critério se
 * escolheram os alunos e, só quando nada a congela, os valores dos alunos da medida.
 *
 * UMA ÂNCORA POR MEDIDA, FACULTATIVA. Sem âncora a medida é exatamente o que sempre foi.
 *
 * REUTILIZA, NÃO COPIA. Numa leitura de um momento consolidado a âncora aponta para o
 * `assessment_moments` (imutável) e não guarda valor nenhum. Numa leitura «ao vivo» guarda, cifrados
 * (student_values), só os valores dos alunos da medida: é a única cópia desses números tal como estavam.
 *
 * SEM TEXTO LIVRE, SEM RESULTADO. Nenhuma coluna de eficácia, causa ou apreciação: a âncora é o
 * registo do que se viu quando a estratégia foi decidida, e mais nada.
 *
 * Chaves RESTRICT: a medida tem eliminação lógica (a âncora fica com ela) e um momento com medidas
 * apoiadas nele não se apaga por baixo delas.
 *
 * O CHECK só existe em MySQL/MariaDB; o SQLite dos testes não o aplica e o serviço garante a mesma
 * invariante. Aditiva e idempotente: não escreve em nenhuma linha existente.
 */
return new class extends Migration
{
    private const TABLE = 'intervention_reading_anchors';

    private const CHECKS = [
        'ira_source_check' => "source_kind in ('moment', 'live')",
        'ira_criterion_check' => "criterion in ('below_positive', 'persistent_below_positive', 'at_or_above_positive', 'free_selection')",
        // Um momento aponta para o conteúdo congelado e nunca copia valores; uma leitura ao vivo não
        // tem momento (os valores podem faltar: o encerramento de uma conta pessoal pode apagá-los).
        'ira_shape_check' => "(source_kind = 'moment' and assessment_moment_id is not null and student_values is null) or (source_kind = 'live' and assessment_moment_id is null)",
    ];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table): void {
                $table->id();
                $table->ulid()->unique('ira_ulid_unique');
                $table->foreignId('organization_id')->constrained('organizations', 'id', 'ira_organization_fk')->restrictOnDelete();
                $table->foreignId('intervention_id')->constrained('interventions', 'id', 'ira_intervention_fk')->restrictOnDelete();
                $table->string('source_kind', 16);
                $table->foreignId('assessment_moment_id')->nullable()->constrained('assessment_moments', 'id', 'ira_moment_fk')->restrictOnDelete();
                // O domínio visado; nulo = o resultado global.
                $table->foreignId('domain_id')->nullable()->constrained('domains', 'id', 'ira_domain_fk')->restrictOnDelete();
                $table->string('criterion', 32);
                $table->date('read_on');
                // A assinatura mínima do ponto lido (versão do perfil, escala, pesos dos domínios).
                $table->json('basis')->nullable();
                // Cifrada (`encrypted:array`): por isso `text`.
                $table->text('student_values')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'ira_created_by_fk')->nullOnDelete();
                // Imutável: só nasce. Sem `updated_at`.
                $table->timestamp('created_at')->nullable();

                $table->unique('intervention_id', 'ira_intervention_unique');
            });
        }

        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $existing = DB::table('information_schema.table_constraints')
            ->whereRaw('constraint_schema = database()')
            ->where('table_name', self::TABLE)
            ->where('constraint_type', 'CHECK')
            ->pluck('CONSTRAINT_NAME')
            ->all();

        foreach (self::CHECKS as $name => $rule) {
            if (! in_array($name, $existing, true)) {
                DB::statement('alter table '.self::TABLE." add constraint {$name} check ({$rule})");
            }
        }
    }

    /** Com âncoras registadas a reversão RECUSA-SE: são a única cópia do que se viu. O rollback é só de código. */
    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->exists()) {
            throw new RuntimeException('Há âncoras de leitura registadas em medidas: a migration não é reversível com dados. O rollback é só de código.');
        }

        Schema::dropIfExists(self::TABLE);
    }
};
