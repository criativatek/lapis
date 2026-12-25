<?php

namespace App\Services\Assessment;

use App\Models\AcademicPeriod;
use App\Models\InterimAssessment;
use App\Models\SchoolClass;
use App\Support\Assessment\AssessmentCutoff;
use Illuminate\Support\Carbon;

/**
 * O DOCUMENTO DE UMA LEITURA ESTATÍSTICA CONGELADA, com a forma da fotografia
 * de uma avaliação intercalar.
 *
 * NADA SE CALCULA AQUI. Recebe o resultado de BuildClassStatistics e guarda-o
 * com a identidade histórica (rótulos copiados ao lado dos ids, escala com os
 * códigos do Inovar, nomes dos alunos como estavam). É o mesmo documento que a
 * avaliação intercalar sempre guardou — extraído para que a leitura estatística
 * de um momento consolidado (M5) seja EXATAMENTE a mesma forma, byte a byte, e
 * um relatório sobre ela leia sempre da mesma maneira (ClassReportSource).
 *
 * `$cutoff` é o corte com que a leitura foi feita: com ele, a explicação das
 * coberturas lê-se na mesma data; sem ele (uma Pauta final), sem corte.
 */
class BuildStatisticsSnapshot
{
    public function __construct(
        protected ClassResultsCalculator $calculator,
        protected CoverageExplanation $coverage,
    ) {}

    /**
     * @param  array<string, mixed>  $statistics
     * @return array<string, mixed>
     */
    public function for(
        SchoolClass $class,
        AcademicPeriod $period,
        Carbon $referenceDate,
        array $statistics,
        ?AssessmentCutoff $cutoff = null,
    ): array {
        $scale = $class->profileVersion?->scale()->with('levels')->first();

        // The reason behind each ⚠, from the service that already answers it —
        // read under the SAME cutoff, so the explanation belongs to the same
        // moment as the flag (§17).
        $notes = $this->coverage->forResults($this->calculator->forPeriod($class, $period, $cutoff));

        $domainLabels = [];

        foreach ($statistics['domains'] as $domain) {
            $domainLabels[$domain['id']] = $domain['name'];
        }

        return [
            'version' => InterimAssessment::CURRENT_VERSION,
            'reference_date' => $referenceDate->toDateString(),
            'captured_at' => now()->toIso8601String(),
            'class' => [
                'id' => (int) $class->id,
                'label_snapshot' => (string) $class->label,
                'subject_label_snapshot' => (string) $class->subject->name,
            ],
            'period' => [
                'id' => (int) $period->id,
                'label_snapshot' => (string) $period->label,
                'sequence' => (int) $period->sequence,
            ],
            // The scale as it stood, INCLUDING each band's INOVAR code: the grid
            // produced from this photograph months later must carry the code the
            // band had at the time.
            'scale' => $scale === null ? null : [
                'id' => (int) $scale->id,
                'name_snapshot' => (string) $scale->name,
                'kind' => (string) $scale->kind,
                'bands' => $scale->levels->sortBy('sequence')->values()->map(fn ($level): array => [
                    'scale_level_id' => (int) $level->id,
                    'code_snapshot' => (string) $level->code,
                    'label_snapshot' => (string) $level->label,
                    'sequence' => (int) $level->sequence,
                    'is_negative' => (bool) $level->is_negative,
                    'inovar_code_snapshot' => $level->inovar_code,
                ])->all(),
            ],
            'domains' => array_map(fn (array $domain): array => [
                'domain_id' => $domain['id'],
                'label_snapshot' => $domain['name'],
            ], $statistics['domains']),

            // The class-level figures, exactly as the screen showed them.
            'summary' => $statistics['summary'],
            'evolution' => $statistics['evolution'],
            // The grades as they stood, and the averages as they stood. Both
            // kept, because a photograph that recorded only one of them cannot
            // later be asked the other (§12).
            'assigned_distribution' => $statistics['assigned_distribution'],
            'distribution' => $statistics['distribution'],
            'domain_statistics' => $statistics['domain_statistics'],

            'students' => array_map(
                fn (array $student): array => $this->studentRow($student, $notes, $domainLabels),
                $statistics['students'],
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $student
     * @param  array<int, array<string, mixed>>  $notes
     * @param  array<int, string>  $domainLabels
     * @return array<string, mixed>
     */
    protected function studentRow(array $student, array $notes, array $domainLabels): array
    {
        $enrollmentId = (int) $student['enrollment_id'];

        return [
            'enrollment_id' => $enrollmentId,
            // The name as it read then. Enough to show the photograph again
            // without joining anything live, and nothing beyond that (§45).
            'name_snapshot' => (string) $student['name'],
            'class_number' => $student['class_number'],
            'weighted_average' => $student['weighted_average'],
            'accumulated_average' => $student['accumulated_average'],
            'coverage_warning' => (bool) $student['coverage_warning'],
            'evolution' => $student['evolution'],
            'band' => $this->bandRow($student['band']),
            'domains' => array_map(function (array $cell) use ($enrollmentId, $notes, $domainLabels): array {
                $domainId = (int) $cell['domain_id'];

                return [
                    'domain_id' => $domainId,
                    'label_snapshot' => $domainLabels[$domainId] ?? null,
                    'weighted_average' => $cell['weighted_average'],
                    'accumulated_average' => $cell['accumulated_average'],
                    'coverage_warning' => (bool) $cell['coverage_warning'],
                    'evolution' => $cell['evolution'],
                    'mention' => $this->bandRow($cell['mention']),
                    'self_assessment' => $cell['self_assessment'],
                    // Instrument, date and the state RECORDED against it —
                    // never a state inferred from a missing score.
                    'coverage_elements' => $notes[$enrollmentId]['domains'][$domainId]['absences'] ?? [],
                    ...FullAbsence::key($cell['full_absence'] ?? null),
                    ...FullAbsence::key($cell['accumulated_full_absence'] ?? null, 'accumulated_full_absence'),
                ];
            }, $student['domains']),
            'self_assessment' => $student['self_assessment'],
            // What the teacher had decided BY THEN. Kept apart from the
            // proposal and from the mention: three different statements (§19).
            'classification' => $student['classification'],
            // Quem faltou a tudo nesse momento. Uma fotografia anterior não o tem e não o ganha.
            ...FullAbsence::key($student['full_absence'] ?? null),
            ...FullAbsence::key($student['accumulated_full_absence'] ?? null, 'accumulated_full_absence'),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $band
     * @return array<string, mixed>|null
     */
    protected function bandRow(?array $band): ?array
    {
        return $band === null ? null : [
            'scale_level_id' => $band['scale_level_id'] ?? null,
            'code_snapshot' => $band['code'] ?? null,
            'label_snapshot' => $band['label'] ?? null,
            'sequence' => $band['sequence'] ?? null,
            'is_negative' => $band['is_negative'] ?? null,
        ];
    }
}
