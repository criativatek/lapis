<?php

namespace App\Services\Assessment;

use App\Models\AcademicPeriod;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\SchoolClass;
use Illuminate\Support\Facades\DB;

/**
 * Turns the engine's period results into proposals the teacher can act on. It
 * only ever writes `proposed` rows and refreshes them; a `confirmed` or
 * `published` classification is a decision the teacher already made and is left
 * untouched (§7.1) — re-proposing never rewrites a grade.
 *
 * A student whose result is not computable (every element excluded → no value)
 * gets no proposal row: there is nothing to propose, and an empty proposal would
 * read as a zero, which it is not (§9).
 *
 * DE QUE RESULTADO NASCE A PROPOSTA não se decide aqui: decide-se em
 * `FormalProposalBasis`, que responde «o resultado desta unidade» na primeira
 * unidade e «a avaliação contínua até esta unidade» nas restantes. Esta classe só escreve
 * o que de lá vier, e é isso que a mantém a fazer uma coisa só.
 */
class ProposeClassifications
{
    public function __construct(protected FormalProposalBasis $basis) {}

    /**
     * @param  bool  $refreshOnly  when true, only existing open proposals are recalculated — no new proposal rows are created. Used by a profile migration, whose preview showed only the impact on results that already exist.
     * @return array{created: int, updated: int, skipped_frozen: int, no_value: int, cleared: int}
     */
    public function forPeriod(SchoolClass $class, AcademicPeriod $period, ClassificationScope $scope = ClassificationScope::Period, bool $refreshOnly = false): array
    {
        $version = $class->profileVersion;

        if ($version === null) {
            return ['created' => 0, 'updated' => 0, 'skipped_frozen' => 0, 'no_value' => 0, 'cleared' => 0];
        }

        $results = $this->basis->forScope($class, $period, $scope);
        $counts = ['created' => 0, 'updated' => 0, 'skipped_frozen' => 0, 'no_value' => 0, 'cleared' => 0];

        DB::transaction(function () use ($results, $period, $scope, $version, $refreshOnly, &$counts): void {
            foreach ($results as $row) {
                $outcome = $row['outcome'];

                if (! $outcome->hasValue()) {
                    $counts['no_value']++;

                    // Uma migração (ou reassociação) já mostrou «—» para esta célula:
                    // a proposta aberta não pode ficar com o valor e a versão antigos.
                    // Só no refreshOnly; fora dele o comportamento é o de sempre.
                    if ($refreshOnly) {
                        $open = Classification::query()
                            ->where('enrollment_id', $row['enrollment']->id)
                            ->where('academic_period_id', $period->id)
                            ->where('scope', $scope)
                            ->whereNot('status', ClassificationStatus::Superseded)
                            ->first();

                        if ($open !== null && ! $open->status->isFrozen()) {
                            $open->fill([
                                'assessment_profile_version_id' => $version->id,
                                'proposed_normalized_value' => null,
                                'proposed_value' => null,
                                'proposed_scale_level_id' => null,
                            ])->save();
                            $counts['cleared']++;
                        }
                    }

                    continue;
                }

                $live = Classification::query()
                    ->where('enrollment_id', $row['enrollment']->id)
                    ->where('academic_period_id', $period->id)
                    ->where('scope', $scope)
                    ->whereNot('status', ClassificationStatus::Superseded)
                    ->first();

                if ($live !== null && $live->status->isFrozen()) {
                    $counts['skipped_frozen']++;

                    continue;
                }

                $proposal = [
                    // Refreshed on every re-propose: if the class moved to a new
                    // profile version, the row must not keep pointing at the old
                    // one while its values came from the new (§10.2).
                    'assessment_profile_version_id' => $version->id,
                    'proposed_normalized_value' => $outcome->normalizedValue,
                    'proposed_value' => $outcome->proposedValue,
                    // Scales without configured bands continue to propose no level.
                    'proposed_scale_level_id' => $outcome->scaleLevelId,
                ];

                if ($live !== null) {
                    $live->fill($proposal)->save();
                    $counts['updated']++;

                    continue;
                }

                // A migration refreshes what the teacher previewed — existing open
                // proposals — and never conjures new ones they did not see.
                if ($refreshOnly) {
                    continue;
                }

                Classification::create([
                    'enrollment_id' => $row['enrollment']->id,
                    'academic_period_id' => $period->id,
                    'scope' => $scope,
                    'assessment_profile_version_id' => $version->id,
                    'status' => ClassificationStatus::Proposed,
                    ...$proposal,
                ]);
                $counts['created']++;
            }
        });

        return $counts;
    }
}
