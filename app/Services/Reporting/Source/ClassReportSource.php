<?php

namespace App\Services\Reporting\Source;

use App\Models\AssessmentMoment;
use App\Models\EvidenceRecord;
use App\Models\HomeworkStatus;
use App\Models\Intervention;
use App\Models\InterventionTargetType;
use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\SchoolClass;
use App\Services\Assessment\BuildClassStatistics;
use App\Services\Assessment\FullAbsence;
use App\Services\Assessment\PrimaryResultScope;
use App\Services\Lessons\ClassAttendanceSummary;
use App\Services\Lessons\ClassLessonRecord;
use App\Services\Reporting\MomentReportBasis;
use App\Services\Reporting\Source\Concerns\ReadsRecordsByPeriodDates;
use App\Services\Reporting\YearEnd\YearEndReading;
use App\Support\Interventions\MeasuresReachingEnrollment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The facts a class report is built from.
 *
 * ONE CALL INTO THE ASSESSMENT CORE, or none at all when the report is about a
 * kept photograph. BuildClassStatistics already guarantees it agrees with
 * Resultados because it reads the same numbers rather than deriving them again;
 * this inherits that guarantee by making exactly one call and reshaping the
 * answer. If a figure in a report ever disagrees with the same figure on
 * Estatística, the bug is here and nowhere else.
 *
 * WHAT IS ADDED BESIDE THE RESULTS. Three things the assessment core does not
 * hold and a report needs: how many students the class actually has, what was
 * written in the logbook, and which interventions were registered. All three
 * are counted, never interpreted (§12, §19).
 *
 * THE PRIMARY READING IS NOT DECIDED HERE (§7). Whether «como está a turma» is
 * answered by the period's own weighted average or by the accumulated one is
 * PrimaryResultScope's answer, read from the profile version's own periods.
 * This copies it into the facts so that every sentence downstream names the
 * right figure, and no composer re-derives the rule.
 */
class ClassReportSource implements ReportSource
{
    use ReadsRecordsByPeriodDates;

    public function __construct(
        protected BuildClassStatistics $statistics,
        protected PrimaryResultScope $scope,
        protected ClassAttendanceSummary $attendanceSummary,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function factsFor(Report $report): array
    {
        $class = $report->schoolClass;

        if (! $class instanceof SchoolClass) {
            return ['available' => false];
        }

        $facts = match ($report->scope_kind) {
            ReportScopeKind::Interim => $this->fromSnapshot($report, $class),
            // M5: a leitura que o momento guardou — o motor nunca é chamado.
            ReportScopeKind::Moment => [...$this->fromMoment($report, $class), 'year_end' => $this->yearEndFacts($report)],
            default => $this->fromLive($report, $class),
        };

        $facts = $this->domainCoverageOnPrimaryScope($facts);

        return [
            ...$facts,
            'class' => $this->classFacts($class),
            'roster' => $this->rosterFacts($class),
            'records' => $this->recordFacts($report, $class),
            'interventions' => $this->interventionFacts($report, $class),
            'attendance' => $this->attendanceFacts($report, $class),
            'lessons' => $this->lessonFacts($report, $class),
        ];
    }

    /**
     * AS CONTAGENS DE CADA DOMÍNIO NO MESMO ÂMBITO E NA MESMA POPULAÇÃO DA MÉDIA QUE SE CITA.
     *
     * A leitura estatística conta `students_with_result` e `students_without_result` pela média do
     * PRÓPRIO período (`weighted_average`), mas a média, as menções e as positivas de um relatório
     * cuja leitura principal é a acumulada são as do ANO ATÉ AO MOMENTO. Quando a leitura principal é
     * a acumulada, «com resultado» passa a ser quantos alunos entram na média acumulada do domínio e
     * «sem resultado» o resto da MESMA população da média (`$covered`, a progressão completa — quem já
     * não frequenta mas tem evidência conta, H1). As contagens do período ficam em `period_students_*`.
     *
     * DE ONDE VEM A CONTAGEM (M1 da revisão da #379):
     *  - o motor guarda-a, desde esta versão, em `accumulated_students_with_result` — exata;
     *  - um momento congelado antes disso não a tem, e não se reescreve. Conta-se então nos alunos da
     *    leitura (`students`, só quem frequenta) — exato SÓ quando esses alunos são toda a população da
     *    média. Se não forem (um aluno que saiu tem evidência no domínio), a contagem não se pode
     *    determinar com rigor: fica null, mostra-se «n/d» (nunca o «—», que é zero) e uma nota diz porquê (`coverage_unknown`).
     * Com a leitura do período, nada muda.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    protected function domainCoverageOnPrimaryScope(array $facts): array
    {
        if (($facts['primary']['kind'] ?? null) !== 'accumulated' || ! is_array($facts['domains'] ?? null) || ! is_array($facts['students'] ?? null)) {
            return $facts;
        }

        $facts['domains'] = array_values(array_map(function (mixed $domain) use ($facts): mixed {
            if (! is_array($domain) || ! isset($domain['domain_id'], $domain['students_with_result'], $domain['students_without_result'])) {
                return $domain;
            }

            $covered = (int) $domain['students_with_result'] + (int) $domain['students_without_result'];
            $period = [
                ...$domain,
                'period_students_with_result' => (int) $domain['students_with_result'],
                'period_students_without_result' => (int) $domain['students_without_result'],
            ];

            if (isset($domain['accumulated_students_with_result']) && is_numeric($domain['accumulated_students_with_result'])) {
                $with = (int) $domain['accumulated_students_with_result'];

                return [...$period, 'students_with_result' => $with, 'students_without_result' => $covered - $with];
            }

            // Momento antigo: contar nos alunos da leitura, e só aceitar se forem toda a população da média.
            $with = 0;
            $readingCovered = 0;

            foreach ($facts['students'] as $student) {
                foreach ((array) ($student['domains'] ?? []) as $cell) {
                    if (is_array($cell) && (int) ($cell['domain_id'] ?? 0) === (int) $domain['domain_id']) {
                        $readingCovered++;

                        if (($cell['accumulated_average'] ?? null) !== null) {
                            $with++;
                        }

                        break;
                    }
                }
            }

            if ($readingCovered !== $covered) {
                return [...$period, 'students_with_result' => null, 'students_without_result' => null, 'coverage_unknown' => true];
            }

            return [...$period, 'students_with_result' => $with, 'students_without_result' => $covered - $with];
        }, $facts['domains']));

        return $facts;
    }

    /**
     * As contagens de aulas no âmbito temporal do relatório (0.146.0), com o
     * mesmo intervalo da assiduidade. Uma avaliação intercalar não as tem,
     * pela mesma razão que não tem assiduidade.
     *
     * @return array<string, mixed>
     */
    protected function lessonFacts(Report $report, SchoolClass $class): array
    {
        if ($report->scope_kind === ReportScopeKind::Interim || ($report->scope_kind === ReportScopeKind::Moment && $this->momentWindow($report) === null)) {
            return ['available' => false];
        }

        [$from, $to] = $this->attendanceDateRange($report);

        return [
            'available' => true,
            ...app(ClassLessonRecord::class)->for($class, $from, $to),
        ];
    }

    /**
     * A assiduidade da turma, no âmbito temporal do relatório — nunca a
     * consolidada com o `academic_period_id`, que é `null` para o âmbito
     * `year`/`accumulated` (§ do briefing de assiduidade).
     *
     * UMA AVALIAÇÃO INTERCALAR NÃO TEM ASSIDUIDADE PRÓPRIA (§30): a
     * fotografia não guardou nenhuma leitura de faltas, e inventar uma agora,
     * a partir de dados de hoje, seria exatamente o erro que `fromSnapshot()`
     * evita para todos os outros números.
     *
     * @return array<string, mixed>
     */
    protected function attendanceFacts(Report $report, SchoolClass $class): array
    {
        if ($report->scope_kind === ReportScopeKind::Interim || ($report->scope_kind === ReportScopeKind::Moment && $this->momentWindow($report) === null)) {
            return ['available' => false];
        }

        [$from, $to] = $this->attendanceDateRange($report);

        return [
            'available' => true,
            'from' => $from,
            'to' => $to,
            ...$this->attendanceSummary->for($class, $from, $to),
        ];
    }

    /**
     * O intervalo de datas a que a assiduidade se reporta, resolvido da
     * mesma forma que `Scope::clause()` resolve a frase temporal — para que a
     * tabela de assiduidade descreva exatamente o período que o cabeçalho do
     * relatório diz descrever, nunca um período diferente escolhido aqui.
     *
     * @return array{0: string|null, 1: string|null}
     */
    protected function attendanceDateRange(Report $report): array
    {
        return match ($report->scope_kind) {
            ReportScopeKind::Period => [
                $report->academicPeriod?->starts_on?->toDateString(),
                $report->academicPeriod?->ends_on?->toDateString(),
            ],
            ReportScopeKind::DateRange => [
                $report->starts_on?->toDateString(),
                $report->ends_on?->toDateString(),
            ],
            // Ano/acumulado: desde o início do ano letivo até hoje — o mesmo
            // fim em aberto que `Scope::clause()` já expressa como «até» a
            // data de hoje, nunca uma data futura.
            ReportScopeKind::Year, ReportScopeKind::Accumulated => [
                $report->academicYear?->starts_on?->toDateString(),
                null,
            ],
            ReportScopeKind::Interim => [null, null],
            // O intervalo do momento, o mesmo das aulas, dos registos e das medidas (D3).
            ReportScopeKind::Moment => $report->assessmentMoment === null
                ? [null, null]
                : app(MomentReportBasis::class)->window($report->assessmentMoment),
        };
    }

    /**
     * O intervalo de um relatório sobre um momento consolidado, ou null nos outros.
     *
     * @return array{0: string, 1: string}|null
     */
    protected function momentWindow(Report $report): ?array
    {
        if ($report->scope_kind !== ReportScopeKind::Moment || $report->assessmentMoment === null) {
            return null;
        }

        return app(MomentReportBasis::class)->window($report->assessmentMoment);
    }

    // ------------------------------------------------------------------ live

    /**
     * @return array<string, mixed>
     */
    protected function fromLive(Report $report, SchoolClass $class): array
    {
        $period = $report->academicPeriod;

        // THE ONE CALL.
        $statistics = $this->statistics->for($class, $period);

        $selected = $statistics['selected_period'] ?? null;

        if ($selected === null) {
            return ['available' => false, 'origin' => 'live'];
        }

        return [
            'available' => true,
            'origin' => 'live',
            'period_label' => $selected['label'] ?? null,
            'previous_period_label' => $statistics['previous_period']['label'] ?? null,
            'scale' => $statistics['scale'] ?? null,
            'primary' => $statistics['primary'] ?? null,
            'summary' => $statistics['summary'] ?? null,
            'assigned_distribution' => $statistics['assigned_distribution'] ?? null,
            'distribution' => $statistics['distribution'] ?? null,
            'domains' => $statistics['domain_statistics'] ?? [],
            'evolution' => $statistics['evolution'] ?? null,
            'continuous_evolution' => $statistics['continuous_evolution'] ?? null,
            'period_series' => $statistics['period_series'] ?? [],
            'students' => $statistics['students'] ?? [],
            // O universo desta leitura e os factos sobre quem não frequenta
            // (req 7): um relatório nunca gera esta frase sem saber quantos
            // ficaram de fora e porquê. Um relatório não tem, hoje, o seletor
            // que a Estatística tem — lê sempre `AttendingOnly`, que é o que
            // `BuildClassStatistics::for()` já usa por omissão.
            'universe' => $statistics['universe'] ?? null,
            'cohort' => $statistics['cohort'] ?? null,
            'notes' => $statistics['notes'] ?? null,
        ];
    }

    // -------------------------------------------------------------- snapshot

    /**
     * A report built ON a photograph reads the photograph, and never
     * reconstructs it from today's numbers (§30).
     *
     * WHAT AN OLD SNAPSHOT DOES NOT HAVE, IT NEVER GETS. A version-3 document
     * has no `assigned_distribution`; the fact here is null and the section
     * says so. Filling it from live data would silently answer a question about
     * November with an answer from March.
     *
     * @return array<string, mixed>
     */
    protected function fromSnapshot(Report $report, SchoolClass $class): array
    {
        $interim = $report->interimAssessment;

        if ($interim === null) {
            return ['available' => false, 'origin' => 'interim_snapshot'];
        }

        return [
            'available' => true,
            'origin' => 'interim_snapshot',
            'snapshot_version' => (int) $interim->snapshot_version,
            'snapshot_intact' => $interim->isIntact(),
            ...$this->fromDocument($interim->snapshot),
        ];
    }

    /**
     * A leitura estatística que um MOMENTO CONSOLIDADO guardou (M5), com a MESMA
     * transformação da fotografia intercalar — o documento tem a mesma forma.
     *
     * NUNCA O MOTOR. Se o momento não tem leitura, ou se o hash não confere, os
     * factos dizem que não estão disponíveis (e porquê), e nenhuma secção os
     * reconstrói a partir de hoje: seria responder sobre dezembro com números de março.
     *
     * @return array<string, mixed>
     */
    protected function fromMoment(Report $report, SchoolClass $class): array
    {
        $moment = $report->assessmentMoment;

        if (! $moment instanceof AssessmentMoment) {
            return ['available' => false, 'origin' => 'moment', 'moment_problem' => 'missing'];
        }

        $about = [
            'moment' => [
                'label' => $moment->label,
                'version' => (int) $moment->version,
                'reference_date' => $moment->reference_date->toDateString(),
                'kind' => $moment->kind->value,
            ],
        ];

        if (! $moment->hasStatistics()) {
            return ['available' => false, 'origin' => 'moment', 'moment_problem' => 'no_statistics', ...$about];
        }

        if (! $moment->statisticsAreIntact()) {
            return ['available' => false, 'origin' => 'moment', 'moment_problem' => 'not_intact', ...$about];
        }

        $document = (array) $moment->statistics;
        $facts = $this->fromDocument($document);

        // QUAL DAS DUAS LEITURAS RESPONDE, pela regra única (PrimaryResultScope) e com o
        // perfil em que o momento foi lido — não com o da turma hoje.
        $kind = app(PrimaryResultScope::class)->forClass($class, null, $moment->profileVersion)[(int) ($document['period']['id'] ?? 0)] ?? 'period';

        return [
            'available' => true,
            'origin' => 'moment',
            'snapshot_intact' => true,
            ...$about,
            ...$facts,
            'primary' => $this->primaryReading($kind),
            'students' => array_map(fn (array $student): array => $this->inLiveVocabulary($student, $kind), $facts['students']),
            // A data é a do momento, e não a em que a leitura foi tirada.
            'reference_date' => $moment->reference_date->toDateString(),
        ];
    }

    /**
     * A avaliação contínua que o final do ano congelou (síntese do momento), copiada —
     * nunca recalculada. Num momento que não é o final do ano diz `not_year_final`.
     *
     * @return array<string, mixed>
     */
    protected function yearEndFacts(Report $report): array
    {
        $moment = $report->assessmentMoment;

        return $moment instanceof AssessmentMoment
            ? app(YearEndReading::class)->for($moment)
            : ['available' => false, 'reason' => 'not_year_final'];
    }

    /**
     * O que a leitura principal se chama, como o ecrã da Estatística a diz.
     *
     * @return array<string, mixed>
     */
    protected function primaryReading(string $kind): array
    {
        $continuous = $kind === 'accumulated';

        return [
            'kind' => $kind,
            'label' => $continuous ? 'Média Ponderada Acumulada' : 'Média Ponderada',
            'short_label' => $continuous ? 'Média acumulada da turma' : 'Média da turma',
            'has_supplementary' => $continuous,
        ];
    }

    /**
     * Uma linha de aluno da leitura guardada, com os nomes que as secções leem na
     * leitura viva: só se ACRESCENTAM chaves a partir do que a linha já traz, nenhum
     * valor se calcula (a leitura principal escolhe entre as duas médias guardadas).
     *
     * @param  array<string, mixed>  $student
     * @return array<string, mixed>
     */
    protected function inLiveVocabulary(array $student, string $kind): array
    {
        $accumulated = $kind === 'accumulated';
        $final = $student['classification']['final'] ?? null;

        return [
            ...$student,
            ...FullAbsence::key($student[$accumulated ? 'accumulated_full_absence' : 'full_absence'] ?? null, 'primary_full_absence'),
            'primary_average' => $accumulated ? ($student['accumulated_average'] ?? null) : ($student['weighted_average'] ?? null),
            'supplementary_average' => $accumulated ? ($student['weighted_average'] ?? null) : null,
            'band' => $this->liveBand($student['band'] ?? null),
            'assigned' => is_array($final) ? $final : null,
            'domains' => array_values(array_map(fn ($cell): array => is_array($cell)
                ? [...$cell, 'mention' => $this->liveBand($cell['mention'] ?? null)]
                : [], (array) ($student['domains'] ?? []))),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $band
     * @return array<string, mixed>|null
     */
    protected function liveBand(?array $band): ?array
    {
        return $band === null ? null : [
            'scale_level_id' => $band['scale_level_id'] ?? null,
            'code' => $band['code_snapshot'] ?? null,
            'label' => $band['label_snapshot'] ?? null,
            'sequence' => $band['sequence'] ?? null,
            'is_negative' => $band['is_negative'] ?? null,
        ];
    }

    /**
     * Os factos de um documento congelado (fotografia intercalar ou leitura de um
     * momento): a ÚNICA transformação, para que as duas fontes nunca divirjam.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    protected function fromDocument(array $snapshot): array
    {
        return [
            'reference_date' => $snapshot['reference_date'] ?? null,
            'period_label' => $snapshot['period']['label_snapshot'] ?? null,
            'previous_period_label' => null,
            'scale' => $this->snapshotScale($snapshot),
            // A photograph never recorded which reading was primary at the
            // time. Saying «acumulado» now would be an assertion about a moment
            // nobody observed, so the fact is absent and the sentences that
            // depend on it name the figure they actually use.
            'primary' => null,
            'summary' => $snapshot['summary'] ?? null,
            'assigned_distribution' => $snapshot['assigned_distribution'] ?? null,
            'distribution' => $snapshot['distribution'] ?? null,
            'domains' => $this->snapshotDomains($snapshot),
            'evolution' => $snapshot['evolution'] ?? null,
            'continuous_evolution' => null,
            'period_series' => [],
            'students' => $this->snapshotStudents($snapshot),
            // A photograph never recorded a universe, or the external
            // results. Absent, never guessed as `AttendingOnly` (§30).
            'universe' => null,
            'cohort' => null,
            'notes' => null,
        ];
    }

    /**
     * Medidas com vigência dentro do intervalo: começaram até ao fim dele e não
     * terminaram antes do início.
     *
     * @param  Builder<Intervention>  $query
     * @param  array{0: string, 1: string}  $window
     */
    protected function withinWindow($query, array $window): void
    {
        $query->whereDate('started_on', '<=', $window[1])
            ->where(fn ($inner) => $inner->whereNull('expected_end_on')->orWhereDate('expected_end_on', '>=', $window[0]))
            ->where(fn ($inner) => $inner->whereNull('concluded_on')->orWhereDate('concluded_on', '>=', $window[0]));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>|null
     */
    protected function snapshotScale(array $snapshot): ?array
    {
        $scale = $snapshot['scale'] ?? null;

        if (! is_array($scale)) {
            return null;
        }

        return [
            'name' => $scale['name_snapshot'] ?? null,
            'kind' => $scale['kind'] ?? null,
            'bands' => array_map(fn (array $band): array => [
                'scale_level_id' => $band['scale_level_id'] ?? null,
                'code' => $band['code_snapshot'] ?? null,
                'label' => $band['label_snapshot'] ?? null,
                'sequence' => $band['sequence'] ?? null,
                'is_negative' => $band['is_negative'] ?? null,
            ], is_array($scale['bands'] ?? null) ? $scale['bands'] : []),
        ];
    }

    /**
     * The snapshot's `domain_statistics` already matches the live shape except
     * for the label, which travelled as `label_snapshot`.
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<array<string, mixed>>
     */
    protected function snapshotDomains(array $snapshot): array
    {
        $rows = $snapshot['domain_statistics'] ?? [];

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return list<array<string, mixed>>
     */
    protected function snapshotStudents(array $snapshot): array
    {
        $rows = is_array($snapshot['students'] ?? null) ? $snapshot['students'] : [];

        return array_values(array_map(fn (array $student): array => [
            ...$student,
            // The live shape calls it `name`; the photograph kept
            // `name_snapshot` on purpose. One vocabulary downstream.
            'name' => $student['name_snapshot'] ?? ($student['name'] ?? null),
        ], $rows));
    }

    // ------------------------------------------------------------- the class

    /**
     * @return array<string, mixed>
     */
    protected function classFacts(SchoolClass $class): array
    {
        return [
            'label' => $class->label,
            'grade_level' => $class->grade_level,
            'subject' => $class->subject->name,
            'academic_year' => $class->academicYear->label,
            'profile_version' => $class->profileVersion?->profile?->name,
        ];
    }

    /**
     * How many students the class has, and how many it has lost.
     *
     * ACTIVE AND HISTORICAL ARE COUNTED APART (§58). A student who transferred
     * out in February did not stop existing in January's results, and a student
     * who left is not deleted from history — but «a turma é constituída por 26
     * alunos» must mean the 26 who are in it, not 28 including two who left.
     *
     * KNOWN LIMITATION, STATED RATHER THAN GUESSED. `left_on` is nullable and
     * imports do not always fill it, so a report cannot always say WHEN somebody
     * left. Where the date is missing the fact is null and no sentence claims a
     * moment (§58).
     *
     * @return array<string, mixed>
     */
    protected function rosterFacts(SchoolClass $class): array
    {
        $enrollments = $class->enrollments()->get();

        $active = $enrollments->filter(fn ($enrollment) => $enrollment->status->isCurrent());
        $departed = $enrollments->reject(fn ($enrollment) => $enrollment->status->isCurrent());

        return [
            'active' => $active->count(),
            'total_ever' => $enrollments->count(),
            'departed' => $departed->count(),
            'departed_with_known_date' => $departed->filter(fn ($enrollment) => $enrollment->left_on !== null)->count(),
            'late_entries' => $active->filter(fn ($enrollment) => $enrollment->is_late_entry)->count(),
        ];
    }

    // ------------------------------------------------------- logbook & action

    /**
     * The logbook, COUNTED (§12, §22).
     *
     * Counts of records, per kind. Never a conclusion: «existem 8 registos
     * associados a atenção/concentração» is a fact about the logbook, and «a
     * turma tem problemas de concentração» is a claim about the class that only
     * a teacher may make.
     *
     * THE UNIT IS THE RECORD, NOT THE STUDENT (§70, §71). Both counts are
     * returned, separately named, so a sentence can never convert one into the
     * other.
     *
     * @return array<string, mixed>
     */
    protected function recordFacts(Report $report, SchoolClass $class): array
    {
        $query = EvidenceRecord::query()->reportable()->forClass($class->id);

        $window = $this->momentWindow($report);
        $outsidePeriods = null;

        if ($window !== null) {
            // D3: lido no dia, limitado ao intervalo do momento.
            $query->whereDate('occurred_at', '>=', $window[0])->whereDate('occurred_at', '<=', $window[1]);
        } elseif ($report->academic_period_id !== null) {
            // V1: pela data da ocorrência, não pela coluna que a interface nunca preencheu.
            $outsidePeriods = $this->recordsOutsidePeriods($query, $report);
            $this->limitRecordsToPeriod($query, $report);
        }

        $records = $query->get(['id', 'kind', 'enrollment_id', 'homework_status', 'occurred_at']);

        $byKind = [];

        foreach ($records as $record) {
            $key = $record->kind->value;

            $byKind[$key] ??= [
                'kind' => $key,
                'label' => $record->kind->label(),
                'group' => $record->kind->group()->value,
                'records' => 0,
                'students' => [],
            ];

            $byKind[$key]['records']++;

            if ($record->enrollment_id !== null) {
                $byKind[$key]['students'][$record->enrollment_id] = true;
            }
        }

        $kinds = array_values(array_map(fn (array $row): array => [
            'kind' => $row['kind'],
            'label' => $row['label'],
            'group' => $row['group'],
            'records' => $row['records'],
            // How many DIFFERENT students the records concern — a second,
            // separately-named unit, never a rewrite of the first.
            'students_involved' => count($row['students']),
        ], $byKind));

        usort($kinds, fn (array $a, array $b) => $b['records'] <=> $a['records']);

        return [
            'total' => $records->count(),
            'students_involved' => $records->whereNotNull('enrollment_id')->pluck('enrollment_id')->unique()->count(),
            'kinds' => $kinds,
            'homework' => $this->homeworkFacts($records),
            ...($outsidePeriods === null ? [] : ['outside_periods' => $outsidePeriods]),
        ];
    }

    /**
     * Homework verifications, which have their own unit and their own trap.
     *
     * «Foram realizadas 126 verificações de trabalho de casa. Em 82% dos
     * registos, o trabalho encontrava-se realizado» is what the data supports.
     * «18% dos alunos não trabalham» is a different claim about different
     * objects, and the numbers here are named so it cannot be made by accident
     * (§70).
     *
     * @param  Collection<int, EvidenceRecord>  $records
     * @return array<string, mixed>|null
     */
    protected function homeworkFacts(Collection $records): ?array
    {
        // «Não aplicável» não é uma verificação: fica fora do denominador (Fase 1).
        $homework = $records->filter(fn (EvidenceRecord $record) => $record->homework_status !== null && $record->homework_status->isCheck());

        if ($homework->isEmpty()) {
            return null;
        }

        $done = $homework->filter(fn (EvidenceRecord $record) => $record->homework_status === HomeworkStatus::Done)->count();
        $checks = $homework->count();

        return [
            'checks' => $checks,
            'done' => $done,
            // Só o «não realizado» explícito: o parcialmente realizado nunca conta como tal.
            'not_done' => $homework->filter(fn (EvidenceRecord $record) => $record->homework_status === HomeworkStatus::NotDone)->count(),
            'partially_done' => $homework->filter(fn (EvidenceRecord $record) => $record->homework_status === HomeworkStatus::PartiallyDone)->count(),
            'students_involved' => $homework->whereNotNull('enrollment_id')->pluck('enrollment_id')->unique()->count(),
            'done_rate' => $checks === 0 ? null : (string) round($done * 100 / $checks, 1),
        ];
    }

    /**
     * The interventions ACTUALLY REGISTERED (§19).
     *
     * Only those the teacher marked as available for reports: an intervention
     * is a record of a pedagogical action, and whether it belongs in a document
     * that leaves the classroom is their call, not the system's. Nothing is ever
     * invented here — a class with no registered intervention produces no list,
     * and the section says «não foram registadas», never «não foram
     * necessárias» (§41).
     *
     * @return array<string, mixed>
     */
    protected function interventionFacts(Report $report, SchoolClass $class): array
    {
        $query = Intervention::query()
            ->where('class_id', $class->id)
            ->where('available_for_reports', true);

        $window = $this->momentWindow($report);

        if ($window !== null) {
            $this->withinWindow($query, $window);
        } elseif ($report->academic_period_id !== null) {
            $query->where(function ($query) use ($report): void {
                $query->where('academic_period_id', $report->academic_period_id)
                    ->orWhereNull('academic_period_id');
            });
        }

        $interventions = $query->with(['domain', 'participants:enrollments.id'])->orderBy('started_on')->get();

        $byType = [];

        foreach ($interventions as $intervention) {
            // `->` rather than `?->`: the left side of ?? already tolerates a
            // null object, and the nullsafe would be dead weight.
            $key = $intervention->intervention_type->value ?? 'uncategorised';

            $byType[$key] ??= [
                'type' => $key,
                // NEVER THE TITLE. A title is the teacher's words about ONE
                // intervention; using it as a category label is how «Legado sem
                // dominio» — the title of a row that predates the type column —
                // ended up printed as a kind of pedagogical action. A record
                // with no type is reported as having none (§10, §11).
                // typeLabel(), not the live enum: the designation as it read
                // WHEN THIS WAS RECORDED. Reading the enum here meant renaming
                // a label rewrote how records made years earlier are
                // described. Still not the title — see the note above; the
                // snapshot lives in its own column precisely because `title`
                // cannot tell a designation from free text.
                'label' => $intervention->typeLabel(),
                'count' => 0,
            ];

            $byType[$key]['count']++;
        }

        // usort reindexes, so this is already a list.
        usort($byType, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return [
            'total' => $interventions->count(),
            // Quem as medidas nomeiam (pivô; coluna antiga só sem pivô) e a turma
            // inteira decidida por `target_type`: um grupo também tem
            // `enrollment_id` nulo e não é «a turma».
            'students_involved' => $interventions
                ->flatMap(fn (Intervention $intervention): array => MeasuresReachingEnrollment::participantIds($intervention))
                ->unique()
                ->count(),
            'class_wide' => $interventions
                ->filter(fn (Intervention $intervention): bool => $intervention->target_type === InterventionTargetType::SchoolClass)
                ->count(),
            'types' => $byType,
            'concluded' => $interventions->filter(fn (Intervention $intervention) => $intervention->status->value === 'concluded')->count(),
            // Marked by the teacher for inclusion in the document itself, as
            // opposed to merely counted.
            'highlighted' => array_values($interventions
                // TWO CONDITIONS, AND THE SECOND IS THE ONE THAT GUARDS (§10).
                //
                // A type is evidence that somebody curated this row, and
                // `include_in_report` predates the type column, so requiring one
                // keeps the untouched imports out. But it is not a guard against
                // the placeholder itself: assigning a type to an imported
                // intervention is an ordinary thing to do in the UI, and the
                // moment somebody does it the row becomes quotable and prints
                // the title an old process wrote to fill a NOT NULL column —
                // which is how «Legado sem dominio» reached a printed document.
                //
                // So what decides is whether the row has anything a person
                // wrote: `pedagogicalTitle()` reads the strategy, then the
                // title, then the type's own label, each through
                // PedagogicalText, and answers null when none of them says
                // anything. A row with nothing to quote is counted, never
                // quoted — as it was before it had a type.
                ->filter(fn (Intervention $intervention) => $intervention->include_in_report
                    && $intervention->intervention_type !== null
                    && $intervention->pedagogicalTitle() !== null)
                ->map(fn (Intervention $intervention) => [
                    // The accessor, never the column: see above.
                    'title' => $intervention->pedagogicalTitle(),
                    'type' => $intervention->typeLabel(),
                    // No domain is no domain. The absence never becomes a
                    // category of its own (§2).
                    'domain' => $intervention->domain?->name,
                    'status' => $intervention->status->label(),
                    'started_on' => $intervention->started_on->toDateString(),
                ])->all()),
        ];
    }
}
