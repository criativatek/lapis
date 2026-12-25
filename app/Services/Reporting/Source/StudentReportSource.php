<?php

namespace App\Services\Reporting\Source;

use App\Models\Enrollment;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\BuildClassStatistics;
use App\Services\Assessment\ClassCohort;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Assessment\InstrumentEligibility;
use App\Services\Assessment\PrimaryResultScope;
use App\Services\Interventions\AdaptationExceptions;
use App\Services\Lessons\ClassAttendanceSummary;
use App\Services\Lessons\StudentAttendanceHistory;

/**
 * The facts an individual report is built from.
 *
 * THE SAME SINGLE READ AS THE CLASS REPORT, then narrowed. A student's numbers
 * and their class's numbers come out of one call to BuildClassStatistics, which
 * is what guarantees that «72,1%, acima da média da turma (66,4%)» is two
 * figures from one moment rather than two reads that might disagree. Extending
 * the class source rather than writing a second one is the mechanism: there is
 * no other path to the numbers.
 *
 * WHAT IS NARROWED. The student's own row is lifted out under `student`, and
 * the logbook and the interventions are scoped to them — a report about João
 * counts João's records, not the class's. The class-level figures stay in place
 * beside them, because that is what the comparison sentences need.
 *
 * A STUDENT WHO IS NOT IN THE READ IS NOT INVENTED. If the enrolment has no row
 * — they left, or the class has no results at all — `student` is null and every
 * section says so rather than printing a document about nobody (§41).
 */
class StudentReportSource extends ClassReportSource
{
    public function __construct(
        BuildClassStatistics $statistics,
        PrimaryResultScope $scope,
        ClassAttendanceSummary $attendanceSummary,
        protected StudentAttendanceHistory $attendanceHistory,
        protected MeasureFacts $measures,
        protected AdaptationExceptions $exceptions,
    ) {
        parent::__construct($statistics, $scope, $attendanceSummary);
    }

    /**
     * @return array<string, mixed>
     */
    public function factsFor(Report $report): array
    {
        $facts = parent::factsFor($report);

        return [
            ...$facts,
            'student' => $this->studentRow($facts, (int) $report->enrollment_id),
            'enrollment' => $this->enrollmentFacts($report),
            // A LEITURA DA TURMA NARROWED A UM ALUNO — nunca a fotografia da
            // turma inteira que `ClassReportSource::attendanceFacts()`
            // acabou de calcular. Um relatório individual reporta a
            // assiduidade DESTE aluno, através da inscrição, tal como
            // `StudentAttendanceHistory` já faz para Evolução do Aluno.
            'attendance' => $this->studentAttendanceFacts($report),
            'measures' => $this->measureFacts($report),
        ];
    }

    /**
     * AS MEDIDAS DO ALUNO, uma a uma, para a secção opcional dos três blocos (EE21): as da turma
     * que lhe chegam (individual, grupo, turma — a regra única), disponíveis para relatórios, com
     * vigência no âmbito do relatório. As exceções à aplicação são lidas como o autor as pode ler.
     *
     * @return list<array<string, mixed>>
     */
    protected function measureFacts(Report $report): array
    {
        $author = User::query()->find($report->created_by);

        if ($report->class_id === null || $report->enrollment_id === null || ! $author instanceof User) {
            return [];
        }

        $from = $report->starts_on?->toDateString();
        $to = $report->ends_on?->toDateString();

        $measures = Intervention::query()
            ->where('class_id', $report->class_id)
            ->where('available_for_reports', true)
            ->where('status', '!=', InterventionStatus::Cancelled->value)
            ->forEnrollment((int) $report->enrollment_id)
            ->when($to !== null, fn ($query) => $query->whereDate('started_on', '<=', $to))
            ->when($from !== null, fn ($query) => $query
                ->where(fn ($inner) => $inner->whereNull('expected_end_on')->orWhereDate('expected_end_on', '>=', $from))
                ->where(fn ($inner) => $inner->whereNull('concluded_on')->orWhereDate('concluded_on', '>=', $from)))
            ->with(['supportMeasures', 'reviews'])
            ->orderBy('started_on')
            ->orderBy('id')
            ->get();

        $exceptions = $this->exceptions->forReport($author, array_values($measures->modelKeys()), [(int) $report->enrollment_id], $from, $to, (bool) $report->option('exception_notes', false));

        // Quem escreveu pode já não lecionar a turma: então diz-se que não lê, não que não há.
        $teaches = SchoolClass::query()->inSchool()->taughtBy($author)->whereKey($report->class_id)->exists();

        return array_values($measures->map(fn (Intervention $measure): array => [
            'exceptions_withheld' => ! $teaches,
            'exceptions' => $exceptions[(int) $measure->getKey()] ?? [],
        ] + $this->measures->row($measure, $report->organization, $from, $to, detail: true))->all());
    }

    /**
     * @return array<string, mixed>
     */
    protected function studentAttendanceFacts(Report $report): array
    {
        if ($report->scope_kind === ReportScopeKind::Interim || ($report->scope_kind === ReportScopeKind::Moment && $this->momentWindow($report) === null)) {
            return ['available' => false];
        }

        $enrollment = $report->enrollment;

        if ($enrollment === null) {
            return ['available' => false];
        }

        [$from, $to] = $this->attendanceDateRange($report);
        $history = $this->attendanceHistory->for($enrollment, $from, $to);

        return [
            'available' => true,
            'from' => $from,
            'to' => $to,
            ...$history,
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>|null
     */
    protected function studentRow(array $facts, int $enrollmentId): ?array
    {
        foreach ((array) ($facts['students'] ?? []) as $student) {
            if (is_array($student) && (int) ($student['enrollment_id'] ?? 0) === $enrollmentId) {
                return $student;
            }
        }

        return null;
    }

    /**
     * The enrolment's own facts — the ones the class read model has no reason
     * to carry.
     *
     * @return array<string, mixed>
     */
    protected function enrollmentFacts(Report $report): array
    {
        $enrollment = $report->enrollment;

        if ($enrollment === null) {
            return ['available' => false];
        }

        return [
            'available' => true,
            'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
            'class_number' => $enrollment->class_number,
            'is_late_entry' => (bool) $enrollment->is_late_entry,
            'enrolled_on' => $enrollment->enrolled_on->toDateString(),
            'left_on' => $enrollment->left_on?->toDateString(),
            'status' => $enrollment->status->value,
            'status_label' => $enrollment->status->label(),
            'is_current' => $enrollment->status->isCurrent(),
            'status_reason' => $enrollment->status_reason?->label(),
            // Só quando há: o relatório já guardado (e quem não tem nenhum) fica com a forma de antes.
            ...$this->notApplicableFacts($report, $enrollment),
        ];
    }

    /**
     * PORQUE é que elementos deste âmbito não se aplicaram a este aluno (A11, 13.6): entrou depois,
     * já tinha saído, não frequentava a disciplina — pelas datas de cada elemento que conta, com a
     * mesma regra do motor (InstrumentCompleteness::notApplicableReason). Não lista nem exclui
     * ninguém e não mexe em nenhum número: só diz o motivo para a frase da identificação.
     *
     * @return array<string, list<string>>
     */
    protected function notApplicableFacts(Report $report, Enrollment $enrollment): array
    {
        if ($report->class_id === null) {
            return [];
        }

        [$from, $to] = $this->attendanceDateRange($report);

        $instruments = app(InstrumentEligibility::class)->constrain(Instrument::query())
            ->where('class_id', $report->class_id)
            ->when($from !== null, fn ($query) => $query->whereDate('applied_on', '>=', $from))
            ->when($to !== null, fn ($query) => $query->whereDate('applied_on', '<=', $to))
            ->get(['id', 'class_id', 'applied_on']);

        if ($instruments->isEmpty()) {
            return [];
        }

        $windows = ClassCohort::windowsFor(collect([(int) $enrollment->getKey()]));
        $reasons = [];

        foreach ($instruments as $instrument) {
            $reason = InstrumentCompleteness::notApplicableReason($enrollment, $instrument, $windows);

            if ($reason !== null) {
                $reasons[$reason->value] = true;
            }
        }

        return $reasons === [] ? [] : ['not_applicable_reasons' => array_keys($reasons)];
    }

    /**
     * This student's logbook, not the class's.
     *
     * The `enrollment_id IS NULL` entries — the ones about the class as a
     * whole — are deliberately left out: an individual report that counted
     * class-wide observations as the student's own would attribute to one
     * person what was written about twenty-six.
     *
     * @return array<string, mixed>
     */
    protected function recordFacts(Report $report, SchoolClass $class): array
    {
        $window = $this->momentWindow($report);
        $outsidePeriods = null;

        // #415: só o que o professor não excluiu dos relatórios; #407: pelo período da ocorrência.
        $query = EvidenceRecord::query()
            ->reportable()
            ->forClass($class->id)
            ->where('enrollment_id', $report->enrollment_id);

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
                'students_involved' => 1,
            ];

            $byKind[$key]['records']++;
        }

        usort($byKind, fn (array $a, array $b) => $b['records'] <=> $a['records']);

        return [
            'total' => $records->count(),
            'students_involved' => $records->isEmpty() ? 0 : 1,
            'kinds' => $byKind,
            'homework' => $this->homeworkFacts($records),
            ...($outsidePeriods === null ? [] : ['outside_periods' => $outsidePeriods]),
        ];
    }

    /**
     * The interventions registered FOR this student, plus the class-wide ones
     * they were part of — named apart, because «uma medida dirigida a si» and
     * «uma medida dirigida à turma» are different facts about the same student.
     *
     * @return array<string, mixed>
     */
    protected function interventionFacts(Report $report, SchoolClass $class): array
    {
        $window = $this->momentWindow($report);

        $interventions = Intervention::query()
            ->where('class_id', $class->id)
            ->where('available_for_reports', true)
            // A regra única de alcance: individual, grupo (só participantes) ou
            // turma — nunca «enrollment_id nulo = turma inteira».
            ->forEnrollment((int) $report->enrollment_id)
            ->when($this->momentWindow($report) !== null,
                fn ($query) => $this->withinWindow($query, $window ?? ['', '']),
                fn ($query) => $query->when($report->academic_period_id !== null, fn ($inner) => $inner
                    ->where(fn ($either) => $either
                        ->where('academic_period_id', $report->academic_period_id)
                        ->orWhereNull('academic_period_id'))))
            ->with(['domain', 'reviews'])
            ->orderBy('started_on')
            ->get();

        // «Dirigidas a si» inclui as de grupo em que participa: o âmbito já foi
        // decidido na consulta.
        $isClassWide = fn (Intervention $intervention): bool => $intervention->target_type === InterventionTargetType::SchoolClass;
        $classWide = $interventions->filter($isClassWide);
        $individual = $interventions->reject($isClassWide);

        $byType = [];

        foreach ($individual as $intervention) {
            $key = $intervention->intervention_type->value ?? 'uncategorised';

            $byType[$key] ??= [
                'type' => $key,
                // Never the title — see ClassReportSource::interventionFacts.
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

        usort($byType, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return [
            'total' => $individual->count(),
            'class_wide' => $classWide->count(),
            'students_involved' => $individual->isEmpty() ? 0 : 1,
            'types' => $byType,
            'concluded' => $individual->filter(fn (Intervention $intervention) => $intervention->status->value === 'concluded')->count(),
            'highlighted' => array_values($individual
                // Typed AND with something a person wrote — see
                // ClassReportSource::interventionFacts for why the second
                // condition is the one doing the work.
                ->filter(fn (Intervention $intervention) => $intervention->include_in_report
                    && $intervention->intervention_type !== null
                    && $intervention->pedagogicalTitle() !== null)
                ->map(fn (Intervention $intervention) => [
                    // pedagogicalTitle(), not displayTitle(): the filter above
                    // has already excluded the null case, so the «Intervenção»
                    // stand-in displayTitle() falls back to would only ever be a
                    // generic word standing where a name should be.
                    'title' => $intervention->pedagogicalTitle(),
                    'type' => $intervention->typeLabel(),
                    'domain' => $intervention->domain?->name,
                    'status' => $intervention->status->label(),
                    'started_on' => $intervention->started_on->toDateString(),
                    // THE TEACHER'S REASONING, WHEN THERE IS ONE (§32). Each of
                    // these is null on an intervention recorded before the
                    // module asked for it, and a composer that finds a null
                    // writes nothing rather than a placeholder.
                    'motive' => $intervention->motive_label,
                    'objective' => $intervention->objective,
                    // What the teacher OBSERVED, in their words. Never derived
                    // from a result that moved: «no acompanhamento efetuado, o
                    // professor registou uma evolução parcial» is reportable
                    // because somebody wrote it; «a intervenção melhorou a
                    // escrita» is not (§26, §34).
                    // Sem apreciação lê-se «Não avaliada» quando já houve revisões:
                    // a ausência nunca se apresenta como um resultado.
                    'appraisal' => $intervention->currentEffectiveness()?->label()
                        ?? ($intervention->reviews->isEmpty() ? null : __('Não avaliada')),
                    'followups' => $intervention->reviews->count(),
                    // Só quando existem: o fim de vigência que o professor indicou e
                    // o que registou na revisão mais recente. Ausente nunca é
                    // «não implementada» nem «sem decisão» — simplesmente não há.
                    ...($intervention->expected_end_on === null ? [] : ['expected_end_on' => $intervention->expected_end_on->toDateString()]),
                    ...$this->latestReviewFacts($intervention),
                ])->all()),
        ];
    }

    /**
     * Implementação, adequação e decisão da revisão mais recente, só os
     * elementos que foram registados. Nunca a nota (texto sobre o aluno).
     *
     * @return array<string, string>
     */
    protected function latestReviewFacts(Intervention $intervention): array
    {
        $review = $intervention->reviews->first();

        if ($review === null) {
            return [];
        }

        return array_filter([
            'implementation' => $review->implementation?->label(),
            'adequacy' => $review->adequacy?->label(),
            'decision' => $review->decision?->label(),
        ], fn (?string $value): bool => $value !== null);
    }
}
