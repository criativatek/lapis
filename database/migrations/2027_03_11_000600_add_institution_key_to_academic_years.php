<?php

use App\Support\HigherEducation\InstitutionKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Unicidade dos anos letivos por (nível, instituição, designação).
 *
 * Até aqui a designação era única na organização, entre TODOS os anos: um «2026/2027» da escola
 * impedia o «2026/2027» do Ensino Superior, e um docente em duas instituições não podia ter o
 * mesmo ano nas duas. Passa a ser única por (organization_id, education_level, institution_key,
 * label). Para a escola a unicidade é exatamente a de antes: o nível é sempre `school` e a chave
 * é sempre vazia.
 *
 * `institution_key` é NOT NULL DEFAULT '' (um UNIQUE aceitaria duplicados com NULL). Backfill:
 * '' na escola; no superior, o nome da instituição normalizado (`InstitutionKey`).
 *
 * Ordem segura em MySQL: o índice novo cria-se ANTES de largar o antigo, porque a chave
 * estrangeira de `organization_id` precisa sempre de um índice que a sirva.
 *
 * O `down()` repõe exatamente unique(organization_id, label) e recusa, com mensagem, se houver
 * duas designações iguais na mesma organização (o índice antigo não as aceitaria).
 */
return new class extends Migration
{
    private const NEW_UNIQUE = 'academic_years_org_level_inst_label_unique';

    public function up(): void
    {
        // Idempotente: em MySQL o DDL não é transacional, e um `up()` que falhou a meio volta a correr-se.
        if (! Schema::hasColumn('academic_years', 'institution_key')) {
            Schema::table('academic_years', function (Blueprint $table): void {
                $table->string('institution_key', InstitutionKey::MAX_LENGTH)->default('')->after('institution_name');
            });
        }

        DB::table('academic_years')->where('education_level', 'higher')->orderBy('id')
            ->each(function (object $year): void {
                DB::table('academic_years')->where('id', $year->id)
                    ->update(['institution_key' => InstitutionKey::from($year->institution_name)]);
            });

        if (! $this->hasIndex(self::NEW_UNIQUE)) {
            Schema::table('academic_years', function (Blueprint $table): void {
                $table->unique(['organization_id', 'education_level', 'institution_key', 'label'], self::NEW_UNIQUE);
            });
        }

        if ($this->hasIndex('academic_years_organization_id_label_unique')) {
            Schema::table('academic_years', function (Blueprint $table): void {
                $table->dropUnique(['organization_id', 'label']);
            });
        }
    }

    private function hasIndex(string $name): bool
    {
        return collect(Schema::getIndexes('academic_years'))->contains(fn (array $index): bool => $index['name'] === $name);
    }

    public function down(): void
    {
        $duplicates = DB::table('academic_years')
            ->select('organization_id', 'label')
            ->groupBy('organization_id', 'label')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'Não é possível repor a unicidade antiga: há '.$duplicates->count()
                .' designação(ões) de ano letivo repetida(s) na mesma organização (por exemplo, a escola e o Ensino Superior com a mesma). Renomeie-as e volte a reverter.',
            );
        }

        Schema::table('academic_years', function (Blueprint $table): void {
            $table->unique(['organization_id', 'label']);
        });

        Schema::table('academic_years', function (Blueprint $table): void {
            $table->dropUnique(self::NEW_UNIQUE);
        });

        Schema::table('academic_years', function (Blueprint $table): void {
            $table->dropColumn('institution_key');
        });
    }
};
