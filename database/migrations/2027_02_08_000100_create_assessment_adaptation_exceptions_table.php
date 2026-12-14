<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EE06 (docs/domain-model.md §10.1): a EXCEÇÃO à aplicação de uma adaptação num elemento de
 * avaliação — «não foi aplicada» ou «aplicada de outra forma», com uma nota curta cifrada. Uma
 * linha por elemento × inscrição × medida × adaptação, e só quando o professor a regista.
 *
 * A AUSÊNCIA DE LINHA NÃO DIZ NADA: não há valor «aplicada como previsto», nem coluna que o
 * sugira, nem nada que se conte em falta.
 *
 * ANCORADA NA INSCRIÇÃO, como `instrument_student_comments`, e com as chaves de história
 * RESTRICT: o que o professor escreveu sobre um aluno não desaparece por trás de outro botão.
 * O elemento e a medida têm eliminação lógica: a exceção fica com eles, deixa de se ler, e volta
 * com eles. A inscrição só sai com confirmação (EnrollmentHistory::CLEARED_ON_CONFIRMATION).
 *
 * ADITIVA E IDEMPOTENTE: não escreve em nenhuma linha existente.
 */
return new class extends Migration
{
    private const TABLE = 'assessment_adaptation_exceptions';

    private const CHECKS = [
        'aae_outcome_check' => "outcome in ('not_applied', 'applied_differently')",
        'aae_code_check' => "adaptation_code <> ''",
    ];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table): void {
                $table->id();
                $table->ulid()->unique('aae_ulid_unique');
                $table->foreignId('organization_id')->constrained('organizations', 'id', 'aae_organization_fk')->restrictOnDelete();
                $table->foreignId('instrument_id')->constrained('instruments', 'id', 'aae_instrument_fk')->restrictOnDelete();
                $table->foreignId('enrollment_id')->constrained('enrollments', 'id', 'aae_enrollment_fk')->restrictOnDelete();
                $table->foreignId('intervention_id')->constrained('interventions', 'id', 'aae_intervention_fk')->restrictOnDelete();
                // O código do catálogo: uma adaptação ao processo de avaliação ou uma adaptação curricular.
                $table->string('adaptation_code', 64);
                $table->string('outcome', 32);
                // Cifrada (`encrypted`): por isso `text`.
                $table->text('note')->nullable();
                $table->unsignedInteger('lock_version')->default(1);
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'aae_created_by_fk')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users', 'id', 'aae_updated_by_fk')->nullOnDelete();
                $table->timestamps();

                $table->unique(['instrument_id', 'enrollment_id', 'intervention_id', 'adaptation_code'], 'aae_unique');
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

    /** Com exceções registadas a reversão RECUSA-SE: são a única cópia. O rollback é só de código. */
    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->exists()) {
            throw new RuntimeException('Há exceções registadas à aplicação de adaptações: a migration não é reversível com dados. O rollback é só de código.');
        }

        Schema::dropIfExists(self::TABLE);
    }
};
