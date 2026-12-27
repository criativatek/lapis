<?php

namespace App\Services\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AssessmentProfileVersion;
use App\Models\ClassificationScope;
use App\Models\ClassProfileMigration;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Assessment\ProfileMigrationException;
use Illuminate\Support\Facades\DB;

/**
 * Moving a class between profile versions, the auditable way (§10.2, A4). The
 * teacher sees what changes — per student, each period's value before and after,
 * computed under the current rule and the target rule over the same raw elements
 * — then confirms with a reason. Only then does the class move and its open
 * proposals refresh; confirmed and published decisions stay as history under the
 * version that produced them (§10.2: never recalculate history without a record).
 */
class MigrateClassProfile
{
    public function __construct(
        protected ProposalImpactPreview $impact,
        protected ProposeClassifications $proposer,
        protected AuditLog $audit,
        protected SelfAssessmentTemplateProvider $selfAssessments,
        protected ProfileVersionComparison $comparison,
    ) {}

    /**
     * The impact document, computed without touching the class. It reflects exactly
     * what a migration does (§10.2): only OPEN proposals recalculate, so a cell is
     * shown as `refreshed` (before/after) only when a proposal exists there;
     * confirmed/published decisions are `kept` unchanged; a cell with no
     * classification is `none` — the migration will not conjure one.
     *
     * WHAT IS SHOWN IS READ ON THE RIGHT SCALE. Every cell carries `before_text`
     * and `after_text`, ready to print: the current proposal read on the scale of
     * the ORIGIN version and the proposal the TARGET version produces read on the
     * target's scale — through ScaleProposalResolver, the one place that
     * translation lives. A kept decision is read on the scale it was taken on.
     * Comparing only the normalized percentages hid the whole change when the
     * scale was the thing that moved (a 78 % proposal becoming a «4 — Bom»).
     *
     * @return array<string, mixed>
     */
    public function preview(SchoolClass $class, AssessmentProfileVersion $toVersion): array
    {
        $fromVersion = $class->profileVersion;
        $fromScale = $fromVersion?->scale()->with('levels')->first();
        $toScale = $toVersion->scale()->with('levels')->first();

        // The per-student, per-period impact on the open proposals is built by
        // ProposalImpactPreview — shared with the reassociation of domains, so
        // both screens read the same cells the same way.
        $impact = $this->impact->forClass($class, $fromVersion, $toVersion);

        return [
            'from' => $fromVersion === null ? null : $this->comparison->summary($fromVersion, $fromScale),
            'to' => $this->comparison->summary($toVersion, $toScale),
            'comparison' => $this->comparison->compare($fromVersion, $toVersion),
            'periods' => $impact['periods'],
            'unit_count' => $impact['unit_count'],
            'rows' => $impact['rows'],
            'affected_enrollment_count' => $impact['affected_enrollment_count'],
            'recalculated_result_count' => $impact['recalculated_result_count'],
            'kept_result_count' => $impact['kept_result_count'],
            // What happens to the class's self-assessment: it follows the new
            // version when nobody has answered it yet, and stays with the
            // criteria it was filled in with when somebody has.
            'self_assessment' => $this->selfAssessments->impactOf($class, $toVersion),
        ];
    }

    /**
     * `$expectedFromUlid` é a versão que a pré-visualização mostrou como origem:
     * `false` quando o pedido não a traz (nada a comparar), nulo quando a turma
     * não tinha perfil.
     */
    public function migrate(SchoolClass $class, AssessmentProfileVersion $toVersion, string $reason, User $actor, ?User $onBehalfOf = null, string|false|null $expectedFromUlid = false): ClassProfileMigration
    {
        $refusal = $toVersion->assignmentRefusal();

        if ($refusal !== null) {
            throw new ProfileMigrationException($refusal);
        }

        return DB::transaction(function () use ($class, $toVersion, $reason, $actor, $onBehalfOf, $expectedFromUlid): ClassProfileMigration {
            // Lock the class and re-read its version inside the transaction: two
            // concurrent migrations must not both record "from V1" and race the
            // final FK — the audit chain has to reflect the real sequence.
            $locked = SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->firstOrFail();
            $fromVersion = $locked->profileVersion;

            // Um arquivo feito depois de a policy ter passado vê-se aqui.
            if ($locked->isArchived()) {
                throw ProfileMigrationException::classArchived();
            }

            // O impacto confirmado foi calculado sobre outro perfil: não se
            // substitui em silêncio o que entretanto foi associado.
            if ($expectedFromUlid !== false && $fromVersion?->ulid !== $expectedFromUlid) {
                throw ProfileMigrationException::staleOrigin();
            }

            if ($fromVersion !== null && $fromVersion->id === $toVersion->id) {
                throw ProfileMigrationException::sameVersion();
            }

            // Preview under the current (locked) version, then move and refresh.
            $preview = $this->preview($locked, $toVersion);

            $locked->update(['assessment_profile_version_id' => $toVersion->id]);
            // The FK changed but the loaded relation is still the old version;
            // point it at the new one so the re-proposal computes under it.
            $locked->setRelation('profileVersion', $toVersion);

            // The self-assessment follows the class now, inside the same
            // transaction and on the record of whoever decided the change —
            // unless it already holds answers, in which case it stays.
            $this->selfAssessments->followMigratedClass($locked, $actor, $onBehalfOf);

            $periods = AcademicPeriod::query()
                ->where('academic_year_id', $locked->academic_year_id)
                ->orderBy('sequence')->get();

            // Refresh only the open proposals the preview promised — never create
            // new ones the teacher did not see (§10.2; frozen decisions untouched).
            foreach ($periods as $period) {
                foreach ([ClassificationScope::Period, ClassificationScope::Accumulated] as $scope) {
                    $this->proposer->forPeriod($locked, $period, $scope, refreshOnly: true);
                }
            }

            $migration = ClassProfileMigration::create([
                'class_id' => $locked->id,
                'from_version_id' => $fromVersion?->id,
                'to_version_id' => $toVersion->id,
                'impact_preview' => $preview,
                // Counts come from the same preview shown and stored, so the header,
                // the record and the toast never disagree.
                'affected_enrollment_count' => $preview['affected_enrollment_count'],
                'recalculated_result_count' => $preview['recalculated_result_count'],
                'confirmed_by' => $actor->id,
                'on_behalf_of_user_id' => $onBehalfOf?->id,
                'confirmed_at' => now(),
                'reason' => $reason,
            ]);

            $this->audit->record(
                'class.profile_migrated',
                $locked,
                $actor,
                "Turma migrada para a versão {$toVersion->version_number}: {$preview['affected_enrollment_count']} alunos afetados.",
                [
                    'from_version_id' => $fromVersion?->id,
                    'to_version_id' => $toVersion->id,
                    'affected_enrollment_count' => $preview['affected_enrollment_count'],
                    'reason' => $reason,
                    'migration_id' => $migration->id,
                    // Acesso técnico (ADR-0014): o ator é o administrador e o
                    // evento diz em nome de quem; o controlador é que decide.
                    ...($onBehalfOf === null ? [] : [
                        'acting_as_user_id' => $onBehalfOf->id,
                        'technical_access' => true,
                    ]),
                ],
            );

            return $migration;
        });
    }
}
