<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FASE 1 DOS REGISTOS — os dados (desenho técnico da Fase 1, §1–§5).
 *
 * 1. Três tipos novos em `evidence_kind_check`: `behaviour_observation` (observação
 *    comportamental, nunca disciplinar), `engagement` (empenho) e `equipment_unavailable`
 *    (equipamento indisponível, não imputável ao aluno). Nenhum conta para os alertas.
 * 2. `not_applicable` em `evidence_homework_status_check`: o TPC que não se aplicava àquele aluno
 *    nesse dia. Fora do denominador; «Não verificado» continua a ser a ausência de registo.
 * 3. `evidence_records.unavailability_reason` (o motivo do equipamento indisponível, com CHECK),
 *    `quick_phrases` (as CHAVES das frases rápidas escolhidas — códigos do sistema, nunca texto
 *    do professor) e `lesson_id` (a aula de onde o registo partiu; `nullOnDelete`: apagar uma
 *    aula nunca apaga um registo).
 * 4. `evidence_record_materials`: os materiais de UMA situação (um registo, N materiais), com o
 *    rótulo do momento do registo, para o histórico não mudar quando o catálogo mudar.
 * 5. `record_material_preferences`: a personalização do catálogo por professor, DENTRO de uma
 *    organização (a chave única nunca atravessa organizações).
 * 6. ADVERTÊNCIA (G2) ASSOCIADA AOS FACTOS (desenho técnico da advertência, §1.2–§1.3):
 *    `evidence_records.severity_scheme` (nulo = esquema de 2026-08, o G2 lê-se «Advertência /
 *    Falta de material (G2)»; '2026-12' = «Advertência (G2)») e a tabela
 *    `evidence_record_consequences`, que liga UMA advertência (incident g2) a um ou vários factos
 *    (atraso, falta de material, TPC não/parcialmente realizado, observação comportamental). Só
 *    ids e autor — nenhum texto. Cada facto liga-se a uma advertência no máximo
 *    (`UNIQUE fact_record_id`); a ligação apaga-se FISICAMENTE quando um dos dois registos é
 *    eliminado (EvidenceRecord::deleting), e por isso nunca ressuscita num restauro. Sem migração
 *    de dados: os G2 antigos ficam com o esquema nulo — a leitura histórica.
 *
 * ADITIVA: colunas nulas e tabelas novas, nenhuma linha existente é reescrita. Os CHECK só
 * existem em MySQL/MariaDB (como os originais; o SQLite dos testes nunca os teve).
 *
 * A REVERSÃO RECUSA-SE quando há dados que só esta migração sabe guardar — um registo com um
 * dos tipos novos, um TPC «não aplicável», um motivo, frases, uma aula associada, um material,
 * uma preferência, um esquema de rótulos preenchido ou uma advertência associada. Sem isso,
 * repõe exatamente o que havia.
 */
return new class extends Migration
{
    private const string TABLE = 'evidence_records';

    private const string KIND_CHECK = 'evidence_kind_check';

    private const string KIND_OLD = "kind IN ('homework','incident','positive_behaviour','participation','progress','difficulty','support','contact','activity','note','lateness','missing_material')";

    private const string KIND_NEW = "kind IN ('homework','incident','positive_behaviour','participation','progress','difficulty','support','contact','activity','note','lateness','missing_material','behaviour_observation','engagement','equipment_unavailable')";

    private const string HOMEWORK_CHECK = 'evidence_homework_status_check';

    private const string HOMEWORK_OLD = "homework_status IN ('done','partially_done','not_done')";

    private const string HOMEWORK_NEW = "homework_status IN ('done','partially_done','not_done','not_applicable')";

    private const string REASON_CHECK = 'evidence_unavailability_reason_check';

    private const string REASON_EXPRESSION = "unavailability_reason IN ('broken','not_assigned','technical','other')";

    private const string CONSEQUENCES = 'evidence_record_consequences';

    private const string LESSON_INDEX = 'evidence_records_lesson_idx';

    /** @var list<string> */
    private const array NEW_KINDS = ['behaviour_observation', 'engagement', 'equipment_unavailable'];

    public function up(): void
    {
        // RETOMÁVEL (plano do esquema 57, correção 4): o DDL do MySQL não é transacional, por isso
        // uma execução que falhe a meio deixa parte feita. Cada coluna, índice, chave, tabela e
        // CHECK tem a SUA guarda: uma nova execução faz só o que falta, nunca salta um passo.
        $this->addColumnUnlessPresent('unavailability_reason', function (Blueprint $table): void {
            $table->string('unavailability_reason', 30)->nullable()->after('disciplinary_severity');
        });
        $this->addColumnUnlessPresent('quick_phrases', function (Blueprint $table): void {
            $table->json('quick_phrases')->nullable()->after('unavailability_reason');
        });
        $this->addColumnUnlessPresent('lesson_id', function (Blueprint $table): void {
            $table->foreignId('lesson_id')->nullable()->after('class_id');
        });

        // O índice antes da chave: o MySQL usa-o para a chave em vez de criar outro.
        if (! Schema::hasIndex(self::TABLE, self::LESSON_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->index('lesson_id', self::LESSON_INDEX);
            });
        }

        // O nome por omissão (`evidence_records_lesson_id_foreign`): o SQLite só a larga pelas colunas.
        if (! $this->hasLessonForeignKey()) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->foreign('lesson_id')->references('id')->on('lessons')->nullOnDelete();
            });
        }

        $this->createTableUnlessComplete('evidence_record_materials', ['evidence_record_materials_unique', 'evidence_record_materials_key_idx'], [['organization_id'], ['evidence_record_id']], function (): void {
            Schema::create('evidence_record_materials', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                $table->foreignId('evidence_record_id')->constrained('evidence_records', 'id', 'evidence_record_materials_record_fk')->cascadeOnDelete();
                // Uma chave do catálogo (MaterialCatalogue) ou `custom:<ulid>` de um material acrescentado.
                $table->string('material_key', 40);
                // O rótulo no momento do registo: o histórico não muda quando o catálogo mudar.
                // CIFRADO em repouso (correção 3; como o texto ancorado num aluno desde a 0.309.0):
                // num material `custom:` é texto escrito pelo professor. `text`, porque o valor
                // cifrado não cabe em 80 carateres; o limite de 80 do rótulo vive no código
                // (MaterialCatalogue::LABEL_MAX) e no restauro. Nada se procura pelo rótulo: os
                // índices são pela chave.
                $table->text('label');
                $table->timestamps();

                $table->unique(['evidence_record_id', 'material_key'], 'evidence_record_materials_unique');
                $table->index(['organization_id', 'material_key'], 'evidence_record_materials_key_idx');
            });
        });

        $this->createTableUnlessComplete('record_material_preferences', ['record_material_preferences_unique'], [['organization_id'], ['user_id']], function (): void {
            Schema::create('record_material_preferences', function (Blueprint $table): void {
                $table->id();
                // cascadeOnDelete (correção 1): uma preferência não é um registo a reter. Com
                // `restrict`, encerrar uma conta pessoal falhava só por o professor ter
                // personalizado a lista de materiais (DeleteUserAccount apaga a organização).
                $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('material_key', 40);
                // Só nos materiais acrescentados pelo professor; os do catálogo têm o rótulo no código.
                $table->string('label', 80)->nullable();
                $table->boolean('hidden')->default(false);
                $table->unsignedSmallInteger('position')->default(0);
                $table->timestamps();

                // Nunca através de organizações: a mesma pessoa pode ter outra lista noutra organização.
                $table->unique(['organization_id', 'user_id', 'material_key'], 'record_material_preferences_unique');
            });
        });

        $this->addColumnUnlessPresent('severity_scheme', function (Blueprint $table): void {
            // Nulo = a leitura histórica (2026-08). Nunca inferido: só os registos novos o têm.
            $table->string('severity_scheme', 10)->nullable()->after('disciplinary_severity');
        });

        $this->createTableUnlessComplete(self::CONSEQUENCES, ['evidence_record_consequences_fact_unique', 'evidence_record_consequences_pair_unique', 'evidence_record_consequences_org_idx'], [['organization_id'], ['consequence_record_id'], ['fact_record_id'], ['created_by']], function (): void {
            Schema::create(self::CONSEQUENCES, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                // A advertência (incident g2) e o facto que a motivou. Apagar um registo
                // definitivamente (fim de conta, cascata da inscrição) apaga a ligação.
                $table->foreignId('consequence_record_id')->constrained('evidence_records', 'id', 'evidence_record_consequences_consequence_fk')->cascadeOnDelete();
                $table->foreignId('fact_record_id')->constrained('evidence_records', 'id', 'evidence_record_consequences_fact_fk')->cascadeOnDelete();
                // Como em evidence_records: o autor nunca desaparece por baixo de uma ligação.
                $table->foreignId('created_by')->constrained('users', 'id', 'evidence_record_consequences_author_fk')->restrictOnDelete();
                $table->timestamps();

                // Um facto motiva uma advertência no máximo; a mesma ligação nunca se repete.
                $table->unique('fact_record_id', 'evidence_record_consequences_fact_unique');
                $table->unique(['consequence_record_id', 'fact_record_id'], 'evidence_record_consequences_pair_unique');
                $table->index('organization_id', 'evidence_record_consequences_org_idx');
            });
        });

        // Trocar um CHECK pelo seu superconjunto é idempotente: largar (tolera a ausência) e criar.
        if ($this->checksApply()) {
            $this->replaceCheck(self::KIND_CHECK, self::KIND_NEW);
            $this->replaceCheck(self::HOMEWORK_CHECK, self::HOMEWORK_NEW);
            $this->replaceCheck(self::REASON_CHECK, self::REASON_EXPRESSION);
        }
    }

    /**
     * @param  Closure(Blueprint): void  $definition
     */
    private function addColumnUnlessPresent(string $column, Closure $definition): void
    {
        if (! Schema::hasColumn(self::TABLE, $column)) {
            Schema::table(self::TABLE, $definition);
        }
    }

    /**
     * Uma tabela nova que uma execução anterior deixou a meio (no MySQL, os índices e as chaves
     * são instruções à parte do CREATE TABLE) é recriada — só se estiver VAZIA, o que numa
     * tabela desta migração é sempre o caso antes de a aplicação a usar. Completa, fica.
     *
     * @param  list<string>  $indexes
     * @param  list<list<string>>  $foreignKeys  as colunas de cada chave estrangeira
     * @param  Closure(): void  $create
     */
    private function createTableUnlessComplete(string $name, array $indexes, array $foreignKeys, Closure $create): void
    {
        if (Schema::hasTable($name)) {
            $present = array_map(fn (array $foreignKey): array => $foreignKey['columns'], Schema::getForeignKeys($name));
            $complete = array_filter($indexes, fn (string $index): bool => ! Schema::hasIndex($name, $index)) === []
                && array_filter($foreignKeys, fn (array $columns): bool => ! in_array($columns, $present, true)) === [];

            if ($complete) {
                return;
            }

            if (DB::table($name)->exists()) {
                throw new RuntimeException("A tabela {$name} está incompleta e já tem dados: não se recria. Verifique-a antes de repetir a migração.");
            }

            Schema::drop($name);
        }

        $create();
    }

    private function hasLessonForeignKey(): bool
    {
        foreach (Schema::getForeignKeys(self::TABLE) as $foreignKey) {
            if ($foreignKey['columns'] === ['lesson_id']) {
                return true;
            }
        }

        return false;
    }

    public function down(): void
    {
        $this->refuseWhenDataWouldBeLost();

        if ($this->checksApply()) {
            $this->dropCheck(self::REASON_CHECK);
            $this->replaceCheck(self::HOMEWORK_CHECK, self::HOMEWORK_OLD);
            $this->replaceCheck(self::KIND_CHECK, self::KIND_OLD);
        }

        Schema::dropIfExists(self::CONSEQUENCES);
        Schema::dropIfExists('record_material_preferences');
        Schema::dropIfExists('evidence_record_materials');

        if (Schema::hasColumn(self::TABLE, 'severity_scheme')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropColumn('severity_scheme');
            });
        }

        // A chave antes do índice e da coluna (MySQL 1553: o índice serve a chave). Cada peça com
        // a sua guarda, como no up(): um up() interrompido também se reverte.
        if ($this->hasLessonForeignKey()) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropForeign(['lesson_id']);
            });
        }

        if (Schema::hasIndex(self::TABLE, self::LESSON_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropIndex(self::LESSON_INDEX);
            });
        }

        $columns = array_values(array_filter(['lesson_id', 'quick_phrases', 'unavailability_reason'], fn (string $column): bool => Schema::hasColumn(self::TABLE, $column)));

        if ($columns !== []) {
            Schema::table(self::TABLE, function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }

    /**
     * Também os registos eliminados (soft delete): são recuperáveis, e a versão anterior não os
     * saberia ler.
     */
    private function refuseWhenDataWouldBeLost(): void
    {
        $reasons = [];

        if (DB::table(self::TABLE)->whereIn('kind', self::NEW_KINDS)->exists()) {
            $reasons[] = 'registos com os tipos novos (observação comportamental, empenho ou equipamento indisponível)';
        }

        if (DB::table(self::TABLE)->where('homework_status', 'not_applicable')->exists()) {
            $reasons[] = 'TPC marcados como «Não aplicável»';
        }

        $filled = array_values(array_filter(['unavailability_reason', 'quick_phrases', 'lesson_id'], fn (string $column): bool => Schema::hasColumn(self::TABLE, $column)));

        if ($filled !== [] && DB::table(self::TABLE)->where(function ($query) use ($filled): void {
            foreach ($filled as $column) {
                $query->orWhereNotNull($column);
            }
        })->exists()) {
            $reasons[] = 'registos com motivo, frases rápidas ou aula associada';
        }

        if (Schema::hasTable('evidence_record_materials') && DB::table('evidence_record_materials')->exists()) {
            $reasons[] = 'materiais associados a registos';
        }

        if (Schema::hasTable('record_material_preferences') && DB::table('record_material_preferences')->exists()) {
            $reasons[] = 'preferências de materiais dos professores';
        }

        if (Schema::hasColumn(self::TABLE, 'severity_scheme') && DB::table(self::TABLE)->whereNotNull('severity_scheme')->exists()) {
            $reasons[] = 'ocorrências com o esquema de rótulos novo («Advertência (G2)»)';
        }

        if (Schema::hasTable(self::CONSEQUENCES) && DB::table(self::CONSEQUENCES)->exists()) {
            $reasons[] = 'advertências associadas a registos';
        }

        if ($reasons !== []) {
            throw new RuntimeException(
                'Esta migração não é reversível com dados: há '.implode('; ', $reasons).'. Reverter só o código também não é seguro: o código anterior não lê estes valores. Ver o plano do esquema 57 (publicação em dois passos).'
            );
        }
    }

    private function checksApply(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function replaceCheck(string $name, string $expression): void
    {
        $this->dropCheck($name);
        DB::statement('ALTER TABLE '.self::TABLE.' ADD CONSTRAINT '.$name.' CHECK ('.$expression.')');
    }

    /** Tolera a ausência do CHECK (o do motivo só existe depois do `up()`). */
    private function dropCheck(string $name): void
    {
        $clause = DB::connection()->getDriverName() === 'mariadb' ? 'DROP CONSTRAINT' : 'DROP CHECK';

        try {
            DB::statement('ALTER TABLE '.self::TABLE.' '.$clause.' '.$name);
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), $name)) {
                throw $exception;
            }
        }
    }
};
