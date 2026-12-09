<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Widens the `support_measure_code` CHECK to the measures introduced by
 * Decreto-Lei n.º 208/2026, de 3 de novembro, which produces effects on
 * 2027-01-01:
 *
 *  - `psychopedagogical_tutoring` — artigo 8.º, n.º 4, alínea e) (universal);
 *  - `flexible_attendance_regime` — artigo 9.º, n.º 2, alínea f) (seletiva);
 *  - `additional_differentiated_curricular_paths` — artigo 10.º, n.º 4,
 *    alínea f) (adicional).
 *
 * The constraint holds a literal copy of the catalogue (see
 * docs/legal-frameworks.md, «Como acrescentar uma versão legislativa futura»),
 * so a new case in `SupportMeasureCode` costs one migration. This is it.
 *
 * Purely additive: nothing is dropped, renamed, rewritten or re-stamped. No
 * existing row changes, and no existing code stops being valid — a code the
 * 2027 wording no longer lists (`pedagogical_differentiation`,
 * `individual_transition_plan`) stays in the constraint, because the records
 * made under the 2018 wording hold it for good.
 *
 * The constraint only exists on MySQL/MariaDB. SQLite (the local test
 * database) does not add a CHECK to a table that already exists, so there the
 * migration is a no-op; the MySQL-only test that proves the constraint runs in
 * CI against MySQL 9.7.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const PREVIOUS_MEASURE_CODES = [
        'pedagogical_differentiation', 'curricular_accommodation', 'curricular_enrichment',
        'pro_social_behaviour_promotion', 'academic_focus_small_group',
        'differentiated_curricular_paths', 'non_significant_curricular_adaptation',
        'psychopedagogical_support', 'anticipation_learning_reinforcement', 'tutorial_support',
        'subject_by_subject_year_attendance', 'significant_curricular_adaptation',
        'individual_transition_plan', 'structured_teaching_methodologies',
        'personal_social_autonomy_skills',
    ];

    /** @var list<string> */
    private const NEW_MEASURE_CODES = [
        'psychopedagogical_tutoring', 'flexible_attendance_regime',
        'additional_differentiated_curricular_paths',
    ];

    public function up(): void
    {
        $this->replaceCheck([...self::PREVIOUS_MEASURE_CODES, ...self::NEW_MEASURE_CODES]);
    }

    public function down(): void
    {
        // Restoring the narrow constraint is only safe if nothing uses the
        // three measures it does not know. Those rows are real records of real
        // decisions; deleting them to make the rollback succeed would destroy
        // history to undo a schema change — so the rollback stops and says
        // which codes are in the way, the same contract the 2026_09_20
        // migration sets.
        $blocking = DB::table('intervention_support_measures')
            ->whereIn('support_measure_code', self::NEW_MEASURE_CODES)
            ->distinct()
            ->pluck('support_measure_code')
            ->all();

        if ($blocking !== []) {
            throw new RuntimeException(
                'Rollback abortado: existem medidas de suporte registadas com códigos que a versão anterior do catálogo não conhece ('.
                implode(', ', $blocking).'). Converta ou exporte estes registos antes de reverter esta migração.'
            );
        }

        $this->replaceCheck(self::PREVIOUS_MEASURE_CODES);
    }

    /**
     * Drops and re-adds, rather than adding a second constraint: two CHECKs on
     * one column would both have to be satisfied, so the old narrow one would
     * keep rejecting the new codes.
     *
     * @param  list<string>  $codes
     */
    private function replaceCheck(array $codes): void
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $table = 'intervention_support_measures';
        $name = 'intervention_support_measures_code_check';

        // `DROP CHECK` is MySQL 8.0.16+ syntax; MariaDB spells it `DROP
        // CONSTRAINT`. Tolerated when the constraint is absent (MySQL below
        // 8.0.16 parsed and ignored the one this replaces), so a half-applied
        // run can be repeated.
        $clause = $driver === 'mariadb' ? 'DROP CONSTRAINT' : 'DROP CHECK';

        try {
            DB::statement("ALTER TABLE {$table} {$clause} {$name}");
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), $name)) {
                throw $exception;
            }
        }

        $quoted = implode(',', array_map(fn (string $code) => "'".$code."'", $codes));

        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK (support_measure_code IN ({$quoted}))");
    }
};
