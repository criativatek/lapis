<?php

namespace App\Services\Progress\Ai\Results;

use App\Models\AcademicPeriod;
use App\Models\Domain;
use App\Models\SchoolClass;
use App\Services\Assessment\Ai\ClassAnalysisContext;
use App\Services\Assessment\BuildClassStatistics;
use App\Services\Assessment\BuildResultsProgression;
use App\Support\Privacy\DomainLabels;

/**
 * The class beside the student — only when the teacher asks for it, and only as
 * far as the aggregate reading of a class would show it.
 *
 * THE SAME PROTECTIONS AS `ClassAnalysisContext`. An average travels only with
 * `MINIMUM_RESULTS_PER_FIGURE` students behind THAT figure, rounded to the unit.
 * No count, no distribution, no level, no extreme and no difference travels, so
 * there is no cell for one classmate to stand alone in and nothing to subtract:
 * with two, three or four students there is simply no class figure at all.
 */
class BuildClassReference
{
    public function __construct(
        protected BuildResultsProgression $progression,
        protected BuildClassStatistics $statistics,
    ) {}

    /**
     * @param  array<int, string>  $periods  period id => neutral moment reference
     * @param  array<string, string>  $domains  domain ulid => neutral domain reference
     * @return list<string> one sentence per figure that may be shown
     */
    public function for(SchoolClass $class, array $periods, array $domains): array
    {
        if ($periods === []) {
            return [];
        }

        $progression = $this->progression->for($class);
        $ulids = Domain::query()->whereIn('ulid', array_keys($domains))->pluck('ulid', 'id');
        $sentences = [];

        foreach (AcademicPeriod::query()->whereIn('id', array_keys($periods))->orderBy('sequence')->get() as $period) {
            $statistics = $this->statistics->for($class, $period, progression: $progression);
            $moment = $periods[(int) $period->getKey()];
            $summary = $statistics['summary'] ?? [];

            if ($this->mayShow($summary['students_with_result'] ?? 0, $summary['class_average'] ?? null)) {
                $sentences[] = sprintf('Média da turma no %s: %s %%.', $moment, $this->rounded($summary['class_average']));
            }

            foreach (DomainLabels::inStableOrder((array) ($statistics['domain_statistics'] ?? [])) as $row) {
                $ulid = $ulids->get($row['domain_id']);

                if ($ulid !== null && $this->mayShow($row['students_with_result'] ?? 0, $row['period_average'] ?? null)) {
                    $sentences[] = sprintf('Média da turma em %s no %s: %s %%.', $domains[$ulid], $moment, $this->rounded($row['period_average']));
                }
            }
        }

        return $sentences;
    }

    protected function mayShow(mixed $studentsWithResult, mixed $average): bool
    {
        return (int) $studentsWithResult >= ClassAnalysisContext::MINIMUM_RESULTS_PER_FIGURE && is_numeric($average);
    }

    protected function rounded(mixed $average): string
    {
        return (string) (int) round((float) $average);
    }
}
