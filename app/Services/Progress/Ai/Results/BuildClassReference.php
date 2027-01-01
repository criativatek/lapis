<?php

namespace App\Services\Progress\Ai\Results;

use App\Domain\Assessment\Bc;
use App\Models\AcademicPeriod;
use App\Models\Domain;
use App\Models\SchoolClass;
use App\Services\Assessment\Ai\ClassAnalysisContext;
use App\Services\Assessment\BuildClassStatistics;
use App\Services\Assessment\BuildResultsProgression;
use App\Support\Assessment\PercentageDisplay;
use App\Support\Privacy\DomainLabels;

/**
 * The class beside the student — only when the teacher asks for it, and only as
 * far as the aggregate reading of a class would show it.
 *
 * THE SAME PROTECTIONS AS `ClassAnalysisContext`. An average travels only with
 * `MINIMUM_RESULTS_PER_FIGURE` students behind THAT figure, cut to one decimal
 * as the screens show it.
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
     * @param  array<int, array{moment: string, overall: string, domains: array<string, string>}>  $periods  period id => this student's own figures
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
            $student = $periods[(int) $period->getKey()];
            $summary = $statistics['summary'] ?? [];

            if ($this->mayShow($summary['students_with_result'] ?? 0, $summary['class_average'] ?? null)) {
                $sentences[] = sprintf(
                    'Média da turma no %s: %s %%. O resultado global do aluno está %s dessa média (aluno: %s %%).',
                    $student['moment'],
                    $this->shown($summary['class_average']),
                    $this->beside($student['overall'], (string) $summary['class_average']),
                    $this->shown($student['overall']),
                );
            }

            foreach (DomainLabels::inStableOrder((array) ($statistics['domain_statistics'] ?? [])) as $row) {
                $ulid = $ulids->get($row['domain_id']);

                if ($ulid !== null && isset($student['domains'][$ulid])
                    && $this->mayShow($row['students_with_result'] ?? 0, $row['period_average'] ?? null)) {
                    $sentences[] = sprintf(
                        'Média da turma em %s no %s: %s %%. O resultado do aluno neste domínio está %s dessa média (aluno: %s %%).',
                        $domains[$ulid],
                        $student['moment'],
                        $this->shown($row['period_average']),
                        $this->beside($student['domains'][$ulid], (string) $row['period_average']),
                        $this->shown($student['domains'][$ulid]),
                    );
                }
            }
        }

        return $sentences;
    }

    /** Decided on the figures as the engine holds them, never on the rounded ones. */
    protected function beside(string $student, string $average): string
    {
        return match (Bc::compare(Bc::of($student), Bc::of($average))) {
            1 => 'acima',
            -1 => 'abaixo',
            default => 'ao nível',
        };
    }

    protected function mayShow(mixed $studentsWithResult, mixed $average): bool
    {
        return (int) $studentsWithResult >= ClassAnalysisContext::MINIMUM_RESULTS_PER_FIGURE && is_numeric($average);
    }

    /** One decimal, cut as every screen cuts a result — for the student and the average alike. */
    protected function shown(mixed $value): string
    {
        return str_replace('.', ',', (string) PercentageDisplay::truncate($value));
    }
}
