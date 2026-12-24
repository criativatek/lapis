<?php

namespace App\Services\Reporting\Source;

use App\Models\AcademicCalendarException;
use App\Models\AcademicYear;
use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Intervention;
use App\Models\InterventionStatus;
use App\Models\Organization;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\StudentGoalReview;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\TimetableActivitySessionStatus;
use App\Models\User;
use App\Services\Interventions\AdaptationExceptions;
use App\Services\Interventions\AssessmentAdaptations;
use App\Services\Lessons\ScheduleOccurrences;
use App\Services\Reporting\ReportNotices;
use App\Services\Reporting\Sections\MeasureBlocks;
use App\Support\Interventions\MeasuresReachingEnrollment;
use App\Support\Interventions\PedagogicalText;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * OS FACTOS DE UMA SÍNTESE DE AVALIAÇÃO (E13, contributo 1, decisão 1;
 * docs/domain-model.md §10.17): o que foi registado sobre UM aluno acompanhado num
 * intervalo de datas, e SÓ o que o autor da síntese pode ler — a tabela de leitura
 * (StudentReadingTable) aplicada linha a linha. Nada aqui escreve uma frase nem
 * calcula uma apreciação: os composers (Sections/Synthesis*) dizem os factos.
 *
 * QUEM LÊ é o autor da síntese (`created_by`), que acompanha hoje o aluno — só ele
 * gera ou regenera (ReportPolicy). O que se lê, por tipo:
 *
 *  - SESSÕES (SUPPORT_STUDENT_SLICE): as de QUALQUER autor em que o aluno participou —
 *    data, estado, presença, apreciação (DIARY_APPRAISAL) e a observação sobre ele. O
 *    motivo de uma sessão não realizada, só nas do próprio. NUNCA o sumário (fala do
 *    grupo) nem a nota sobre outro aluno. Os próximos passos: os do próprio e os que o
 *    autor marcou partilhar (SUPPORT_SHARED_NOTES).
 *  - PREVISTAS: as ocorrências dos apoios do aluno (SUPPORTS_PLANNED) em dias letivos
 *    do calendário, enquanto o aluno é participante — a mesma regra do Diário.
 *  - ETIQUETAS (DIARY_SESSION_TAGS): só as das sessões do PRÓPRIO — as de outro autor
 *    são dele, como o sumário. As do sistema pelo nome; as PESSOAIS (só do dono) só
 *    contadas — a síntese lê-a quem acompanha o aluno, e o nome não sai do dono.
 *  - OBJETIVOS (GOALS_*, DIARY_WORKED_GOALS): os ativos (âncora em vigor) por inteiro,
 *    de qualquer autor; a história por inteiro só ao seu autor; a história de outro
 *    autor só com o que foi partilhado, sem observações nem revisões.
 *  - MEDIDAS: as ancoradas no aluno (ANCHORED_MEASURE_DETAIL / _HISTORY) com o
 *    pormenor e as revisões; as da turma que chegam ao aluno (MeasuresReachingEnrollment)
 *    — por inteiro (estratégia e revisões) só se o autor leciona a turma
 *    (MEASURE_DETAIL), senão só as ATIVAS, com designação, estado e datas
 *    (ACTIVE_MEASURES). As exceções à aplicação de uma adaptação só entram quando o autor
 *    leciona a turma do elemento (AdaptationExceptions::forReport). As da turma respeitam `available_for_reports` (o documento sai
 *    da aplicação); as excluídas contam-se, nunca se listam.
 *
 * CONSTANTE EM CONSULTAS: cada tipo lê-se de uma vez, seja qual for o número de
 * sessões, objetivos, observações, medidas ou revisões. Os dias letivos leem-se com os
 * anos e as exceções do intervalo de uma só vez.
 */
class AccompanimentSynthesisSource implements ReportSource
{
    public function __construct(
        protected MeasureFacts $measures,
        protected ScheduleOccurrences $schedule,
        protected AdaptationExceptions $exceptions,
        protected AssessmentAdaptations $adaptations,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function factsFor(Report $report): array
    {
        $student = $report->student;
        $viewer = User::query()->find($report->created_by);

        if (! $student instanceof Student || ! $viewer instanceof User || $report->starts_on === null || $report->ends_on === null) {
            return ['available' => false];
        }

        $from = $report->starts_on->toDateString();
        $to = $report->ends_on->toDateString();
        $student->loadMissing('identity');
        $accompaniment = $report->accompaniment;

        $sessions = $this->sessions($student, $viewer, $from, $to);
        $selection = (array) $report->option(ReportNotices::SELECTION, []);
        $goals = $this->goals($student, $viewer, $from, $to, $sessions['worked'], $this->chosen($selection, 'goals'));
        $measures = $this->measures($student, $viewer, $report->organization, $from, $to, $this->chosen($selection, 'measures'), (bool) $report->option('exception_notes', false));

        return [
            'available' => true,
            'origin' => 'live',
            'student' => ['identification' => $student->identificationLabel()],
            'author' => ['name' => $viewer->name],
            'accompaniment' => $accompaniment === null ? null : [
                // Todas as responsabilidades do acompanhamento, pela ordem do vocabulário.
                'responsibility_label' => $accompaniment->responsibilitiesLabel(),
                'responsibility_count' => count($accompaniment->responsibilities()),
                'starts_on' => $accompaniment->starts_on->toDateString(),
                'ends_on' => $accompaniment->ends_on?->toDateString(),
            ],
            'interval' => ['from' => $from, 'to' => $to, 'label' => $report->scope_label],
            'sessions' => $sessions['summary'],
            'tags' => $sessions['tags'],
            'personal_tag_sessions' => $sessions['personal_tag_sessions'],
            'appraisals' => $sessions['appraisals'],
            'observations' => $sessions['observations'],
            'next_steps' => $sessions['next_steps'],
            'goals' => $goals['rows'],
            'measures' => $measures['rows'],
            'measures_not_for_reports' => $measures['not_for_reports'],
            'strategies' => [...$measures['strategies'], ...$goals['strategies']],
            // Só quando o autor escolheu (EE21-4): quantos entram e quantos havia para ele.
            'partial' => $selection === [] ? null : [
                'measures' => [count($measures['rows']), $measures['total']],
                'goals' => [count($goals['rows']), $goals['total']],
            ],
        ];
    }

    /**
     * AS MEDIDAS E OS OBJETIVOS POR ONDE ESCOLHER ao preparar uma síntese (EE21-4): exatamente os
     * que ela levaria, lidos pela mesma regra. Só o que os identifica.
     *
     * @return array{measures: list<array{ulid: string, label: string, scope: string}>, goals: list<array{ulid: string, label: string}>}
     */
    public function choices(Student $student, User $viewer, Organization $organization, string $from, string $to): array
    {
        $worked = $this->sessions($student, $viewer, $from, $to)['worked'];

        return [
            'measures' => array_map(fn (array $row): array => [
                'ulid' => $row['ulid'],
                'label' => MeasureBlocks::title($row),
                'scope' => $row['anchor'] === 'class' ? 'Turma '.($row['class_label'] ?? '') : 'Acompanhamento',
            ], $this->measures($student, $viewer, $organization, $from, $to)['rows']),
            'goals' => array_map(fn (array $row): array => [
                'ulid' => $row['ulid'],
                'label' => (string) ($row['description'] ?? $row['area_label'] ?? __('Objetivo')),
            ], $this->goals($student, $viewer, $from, $to, $worked)['rows']),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $selection
     * @return list<string>|null null: todos
     */
    private function chosen(array $selection, string $kind): ?array
    {
        return is_array($selection[$kind] ?? null) ? array_values(array_filter($selection[$kind], 'is_string')) : null;
    }

    /**
     * @return array{summary: array<string, mixed>, tags: list<array{label: string, sessions: int}>, personal_tag_sessions: int, appraisals: array<string, mixed>, observations: list<array<string, mixed>>, next_steps: list<array<string, mixed>>, worked: array<int, int>}
     */
    protected function sessions(Student $student, User $viewer, string $from, string $to): array
    {
        /** @var Collection<int, TimetableActivityParticipant> $memberships */
        $memberships = TimetableActivityParticipant::query()
            ->where('student_id', $student->getKey())
            ->whereDate('starts_on', '<=', $to)
            ->where(fn (Builder $inner) => $inner->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from))
            ->with('activity.schoolClass')
            ->get();

        $activityIds = $memberships->pluck('timetable_activity_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();

        /** @var Collection<int, TimetableActivitySession> $candidates */
        $candidates = TimetableActivitySession::query()
            ->whereDate('occurs_on', '>=', $from)
            ->whereDate('occurs_on', '<=', $to)
            ->where(fn (Builder $inner) => $inner
                ->whereHas('participants', fn (Builder $rows) => $rows->where('student_id', $student->getKey()))
                ->when($activityIds !== [], fn (Builder $query) => $query->orWhereIn('timetable_activity_id', $activityIds)))
            ->with([
                'user:id,name',
                'participants' => fn ($rows) => $rows->where('student_id', $student->getKey()),
                'tags',
                // Só os objetivos DESTE aluno trabalhados na sessão.
                'workedGoals' => fn ($goals) => $goals->where('student_goals.student_id', $student->getKey()),
            ])
            ->orderBy('occurs_on')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        // A sessão conta para o aluno quando ele tem linha nela, ou quando era participante
        // do apoio nessa data (uma sessão não realizada não leva linhas por aluno).
        $sessions = $candidates->filter(function (TimetableActivitySession $session) use ($memberships): bool {
            if ($session->participants->isNotEmpty()) {
                return true;
            }

            $day = $session->occurs_on->toDateString();

            return $memberships->contains(fn (TimetableActivityParticipant $membership): bool => (int) $membership->timetable_activity_id === (int) $session->timetable_activity_id
                && $membership->isOn($day));
        })->values();

        $foreseen = $this->foreseen($memberships, $from, $to);
        $recordedKeys = [];

        $byStatus = ['done' => 0, 'partial' => 0, 'not_held' => 0, 'planned' => 0];
        $presence = ['present' => 0, 'partial' => 0, 'absent' => 0];
        $reasons = [];
        $reasonsNotShown = 0;
        $rows = [];
        $tagCounts = [];
        $personalTagSessions = 0;
        $appraisalCounts = [];
        $appraisalSequence = [];
        $observations = [];
        $nextSteps = [];
        $worked = [];
        $ownSessions = 0;

        foreach ($sessions as $session) {
            $day = $session->occurs_on->toDateString();
            $own = (int) $session->user_id === (int) $viewer->getKey();
            $professional = (string) ($session->user->name ?? '');
            $line = $session->participants->first();
            $status = $session->status;

            if ($session->timetable_activity_id !== null) {
                $recordedKeys[$session->timetable_activity_id.'|'.$day] = $status;
            }

            $byStatus[$status->value]++;
            $reasonLabel = null;

            if ($status === TimetableActivitySessionStatus::NotHeld) {
                if ($own && $session->not_held_reason !== null) {
                    $reasonLabel = $session->not_held_reason->label();
                    $reasons[$reasonLabel] = ($reasons[$reasonLabel] ?? 0) + 1;
                } else {
                    $reasonsNotShown++;
                }
            }

            $presenceLabel = null;

            if ($status->wasHeld() && $line instanceof TimetableActivitySessionParticipant) {
                $presence[$line->presence->value]++;
                $presenceLabel = $line->presence->label();
            }

            if ($own) {
                $ownSessions++;

                $withPersonal = false;

                foreach ($session->tags as $tag) {
                    // UMA ETIQUETA PESSOAL É SÓ DO DONO (DIARY_*, §10.16), e a síntese lê-a
                    // quem acompanha o aluno: entra contada, nunca pelo nome.
                    if (! $tag->isSystem()) {
                        $withPersonal = true;

                        continue;
                    }

                    $label = trim((string) $tag->label);

                    if ($label !== '') {
                        $tagCounts[$label] = ($tagCounts[$label] ?? 0) + 1;
                    }
                }

                if ($withPersonal) {
                    $personalTagSessions++;
                }
            }

            if ($line instanceof TimetableActivitySessionParticipant && $line->appraisal !== null && $status->wasHeld()) {
                $label = $line->appraisal->label();
                $appraisalCounts[$line->appraisal->value] = [
                    'label' => $label,
                    'count' => ($appraisalCounts[$line->appraisal->value]['count'] ?? 0) + 1,
                ];
                $appraisalSequence[] = ['date' => $day, 'label' => $label];
            }

            if ($line instanceof TimetableActivitySessionParticipant && trim((string) $line->observation) !== '') {
                $observations[] = [
                    'date' => $day,
                    'professional' => $professional,
                    'is_own' => $own,
                    'text' => trim((string) $line->observation),
                ];
            }

            $steps = trim((string) $session->next_steps);

            if ($steps !== '' && ($own || $session->share_next_steps)) {
                $nextSteps[] = ['date' => $day, 'professional' => $professional, 'is_own' => $own, 'text' => $steps];
            }

            foreach ($session->workedGoals as $goal) {
                $worked[(int) $goal->getKey()] = ($worked[(int) $goal->getKey()] ?? 0) + 1;
            }

            $rows[] = [
                'date' => $day,
                'status' => $status->value,
                'status_label' => $status->label(),
                'presence_label' => $presenceLabel,
                'appraisal_label' => $line instanceof TimetableActivitySessionParticipant && $status->wasHeld() ? $line->appraisal?->label() : null,
                'reason_label' => $reasonLabel,
                'professional' => $professional,
            ];
        }

        $withoutRecord = 0;

        foreach ($foreseen['keys'] as $key) {
            $recorded = $recordedKeys[$key] ?? null;

            if ($recorded === null || $recorded === TimetableActivitySessionStatus::Planned) {
                $withoutRecord++;
            }
        }

        ksort($tagCounts, SORT_STRING | SORT_FLAG_CASE);
        $tags = [];

        foreach ($tagCounts as $label => $count) {
            $tags[] = ['label' => (string) $label, 'sessions' => $count];
        }

        usort($tags, fn (array $a, array $b): int => [$b['sessions'], mb_strtolower($a['label'])] <=> [$a['sessions'], mb_strtolower($b['label'])]);

        $orderedAppraisals = [];

        foreach (['with_difficulty', 'with_some_support', 'as_expected', 'above_expected'] as $value) {
            if (isset($appraisalCounts[$value])) {
                $orderedAppraisals[] = $appraisalCounts[$value];
            }
        }

        $reasonRows = [];

        foreach ($reasons as $label => $count) {
            $reasonRows[] = ['label' => (string) $label, 'count' => $count];
        }

        return [
            'summary' => [
                'foreseen' => $foreseen['count'],
                'recorded' => $sessions->count(),
                'by_status' => $byStatus,
                'not_held_reasons' => $reasonRows,
                'not_held_reasons_not_shown' => $reasonsNotShown,
                'without_record' => $withoutRecord,
                'presence' => $presence,
                'own_sessions' => $ownSessions,
                'rows' => $rows,
            ],
            'tags' => $tags,
            'personal_tag_sessions' => $personalTagSessions,
            'appraisals' => ['counts' => $orderedAppraisals, 'sequence' => $appraisalSequence],
            'observations' => $observations,
            // Os mais recentes primeiro: «Próximos passos» parte do último registado.
            'next_steps' => array_reverse($nextSteps),
            'worked' => $worked,
        ];
    }

    /**
     * As ocorrências previstas pelo horário dos apoios do aluno, em dias letivos, nas
     * datas em que ele é participante. Os anos letivos e as exceções do calendário do
     * intervalo leem-se de uma vez (a mesma regra de ActivityOccurrences::isRegistrable).
     *
     * @param  Collection<int, TimetableActivityParticipant>  $memberships
     * @return array{count: int, keys: list<string>}
     */
    protected function foreseen(Collection $memberships, string $from, string $to): array
    {
        if ($memberships->isEmpty()) {
            return ['count' => 0, 'keys' => []];
        }

        $years = AcademicYear::query()
            ->forSchool()
            ->whereDate('starts_on', '<=', $to)
            ->whereDate('ends_on', '>=', $from)
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();

        $classYearIds = $memberships
            ->map(fn (TimetableActivityParticipant $membership): ?int => $membership->activity?->schoolClass?->academic_year_id === null ? null : (int) $membership->activity->schoolClass->academic_year_id)
            ->filter()
            ->all();

        $exceptions = [];

        foreach (AcademicCalendarException::query()
            ->whereIn('academic_year_id', [...$years->pluck('id')->map(fn ($id): int => (int) $id)->all(), ...$classYearIds])
            ->whereDate('starts_on', '<=', $to)
            ->whereDate('ends_on', '>=', $from)
            ->get() as $exception) {
            $exceptions[(int) $exception->academic_year_id][] = $exception;
        }

        $keys = [];
        $end = CarbonImmutable::parse($to);

        foreach ($memberships as $membership) {
            $activity = $membership->activity;

            if (! $activity instanceof TimetableActivity) {
                continue;
            }

            for ($date = CarbonImmutable::parse($from); $date->lessThanOrEqualTo($end); $date = $date->addDay()) {
                $day = $date->toDateString();

                if (! $activity->occursOn($day) || ! $membership->isOn($day)) {
                    continue;
                }

                $yearId = $activity->schoolClass->academic_year_id
                    ?? $years->first(fn (AcademicYear $year): bool => $year->starts_on->toDateString() <= $day && $year->ends_on->toDateString() >= $day)?->getKey();

                if ($yearId !== null && $this->schedule->isNonTeachingDay($date, collect($exceptions[(int) $yearId] ?? []))) {
                    continue;
                }

                $keys[$activity->getKey().'|'.$day] = true;
            }
        }

        return ['count' => count($keys), 'keys' => array_keys($keys)];
    }

    /**
     * @param  array<int, int>  $worked  sessões do intervalo em que cada objetivo foi trabalhado
     * @param  list<string>|null  $only  os escolhidos, por ulid; null são todos
     * @return array{rows: list<array<string, mixed>>, total: int, strategies: list<array<string, string>>}
     */
    protected function goals(Student $student, User $viewer, string $from, string $to, array $worked, ?array $only = null): array
    {
        $goals = StudentGoal::query()
            ->where('student_id', $student->getKey())
            ->whereDate('starts_on', '<=', $to)
            ->with([
                'accompaniment', 'author:id,name',
                'observations' => fn ($query) => $query->with('author:id,name')->orderBy('observed_on')->orderBy('id'),
                'reviews' => fn ($query) => $query->orderBy('reviewed_on')->orderBy('id'),
            ])
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get();

        $rows = [];
        $strategies = [];
        $total = 0;

        foreach ($goals as $goal) {
            $observations = $goal->observations->filter(fn (StudentGoalObservation $observation): bool => $this->within($observation->observed_on->toDateString(), $from, $to))->values();
            $reviews = $goal->reviews->filter(fn (StudentGoalReview $review): bool => $this->within($review->reviewed_on->toDateString(), $from, $to))->values();
            $sessionsWorked = $worked[(int) $goal->getKey()] ?? 0;
            $changed = $goal->status_changed_on?->toDateString();
            $relevant = $goal->status->value === 'in_progress'
                || $changed === null || $changed >= $from
                || $observations->isNotEmpty() || $reviews->isNotEmpty() || $sessionsWorked > 0;

            if (! $relevant) {
                continue;
            }

            $total++;

            if ($only !== null && ! in_array($goal->ulid, $only, true)) {
                continue;
            }

            $own = (int) $goal->created_by === (int) $viewer->getKey();
            $full = $goal->accompaniment->isCurrent() || $own;
            $shared = $goal->share_with_class_teachers;

            $rows[] = [
                'ulid' => $goal->ulid,
                'description' => $full || $shared ? $goal->description : null,
                'area_label' => $goal->area?->label(),
                'status_label' => $goal->status->label(),
                'starts_on' => $goal->starts_on->toDateString(),
                'due_on' => $goal->due_on?->toDateString(),
                'author' => (string) ($goal->author->name ?? ''),
                'is_own' => $own,
                'full' => $full,
                'indicator_label' => $goal->indicator_type->label(),
                'sessions_worked' => $sessionsWorked,
                'observations' => $full ? array_values($observations->map(fn (StudentGoalObservation $observation): array => [
                    'date' => $observation->observed_on->toDateString(),
                    'value_label' => $observation->value === null ? null : $this->valueLabel($goal, $observation->value),
                    'scale_label' => $observation->scale_level?->label(),
                    'autonomy_label' => $observation->autonomy_level?->label(),
                    'performance_label' => $observation->performance?->label(),
                    'note' => trim((string) $observation->note) === '' ? null : trim((string) $observation->note),
                    'professional' => (string) ($observation->author->name ?? ''),
                ])->all()) : [],
                'reviews' => $full ? array_values($reviews->map(fn (StudentGoalReview $review): array => [
                    'date' => $review->reviewed_on->toDateString(),
                    'decision_label' => $review->decision->label(),
                    'grounds' => trim((string) $review->grounds) === '' ? null : trim((string) $review->grounds),
                ])->all()) : [],
            ];

            $text = trim((string) $goal->strategies);

            if ($text !== '' && ($full || $shared)) {
                $strategies[] = [
                    'source' => 'goal',
                    'context' => (string) ($goal->description ?? $goal->area?->label() ?? 'Objetivo'),
                    'text' => $text,
                ];
            }
        }

        return ['rows' => $rows, 'total' => $total, 'strategies' => $strategies];
    }

    /**
     * @param  list<string>|null  $only  as escolhidas, por ulid; null são todas
     * @return array{rows: list<array<string, mixed>>, total: int, not_for_reports: int, strategies: list<array<string, string>>}
     */
    protected function measures(Student $student, User $viewer, Organization $organization, string $from, string $to, ?array $only = null, bool $exceptionNotes = false): array
    {
        $today = Accompaniment::tenantToday()->toDateString();
        $found = [];
        $notForReports = 0;

        $anchored = Intervention::query()
            ->studentAnchored()
            ->where('student_id', $student->getKey())
            ->where('status', '!=', InterventionStatus::Cancelled->value)
            ->with(['accompaniment', 'supportMeasures', 'reviews'])
            ->tap(fn (Builder $query) => $this->overlapping($query, $from, $to))
            ->orderBy('started_on')
            ->orderBy('id')
            ->get();

        $enrollments = Enrollment::query()->inSchool()->where('student_id', $student->getKey())->get(['id', 'class_id', 'status']);
        $taught = $enrollments->isEmpty() ? [] : SchoolClass::query()->inSchool()->taughtBy($viewer)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        // Há hoje uma turma do aluno que quem escreve não leciona: o que lá se registou sobre a
        // aplicação não se lê, e diz-se — exista ou não alguma exceção.
        $untaught = $enrollments->contains(fn (Enrollment $enrollment): bool => $enrollment->status === EnrollmentStatus::Active && ! in_array((int) $enrollment->class_id, $taught, true));

        foreach ($anchored as $intervention) {
            $found[] = [$intervention, $this->measures->row($intervention, $organization, $from, $to, detail: true) + [
                'anchor' => 'accompaniment',
                'history' => $intervention->accompaniment !== null && ! $intervention->accompaniment->isCurrent(),
                'class_label' => null,
            ], $untaught && $this->adaptations->isAdaptation($intervention)];
        }

        if ($enrollments->isNotEmpty()) {
            $classMeasures = Intervention::query()
                ->whereIn('class_id', $enrollments->pluck('class_id')->unique()->values()->all())
                ->where('status', '!=', InterventionStatus::Cancelled->value)
                ->with(['participants:id', 'supportMeasures', 'reviews', 'schoolClass.subject'])
                ->tap(fn (Builder $query) => $this->overlapping($query, $from, $to))
                ->orderBy('started_on')
                ->orderBy('id')
                ->get();

            foreach ($classMeasures as $intervention) {
                $reaches = $enrollments->contains(fn (Enrollment $enrollment): bool => (int) $enrollment->class_id === (int) $intervention->class_id
                    && MeasuresReachingEnrollment::reaches($intervention, (int) $enrollment->getKey()));

                if (! $reaches) {
                    continue;
                }

                $teaches = in_array((int) $intervention->class_id, $taught, true);

                // Quem não leciona a turma lê só as ATIVAS hoje (ACTIVE_MEASURES), como na
                // ficha do aluno: designação, estado e datas.
                if (! $teaches && ! $this->activeOn($intervention, $today)) {
                    continue;
                }

                // O documento sai da aplicação: a escolha do professor da turma sobre o que
                // vai para documentos vale aqui também. Conta-se, nunca se lista.
                if (! $intervention->available_for_reports) {
                    $notForReports++;

                    continue;
                }

                $class = $intervention->schoolClass;
                $found[] = [$intervention, $this->measures->row($intervention, $organization, $from, $to, detail: $teaches) + [
                    'anchor' => 'class',
                    'history' => false,
                    'class_label' => $class === null ? null : $class->label.' · '.$class->subject->name,
                ], false];
            }
        }

        $kept = array_values(array_filter($found, fn (array $entry): bool => $only === null || in_array($entry[0]->ulid, $only, true)));
        $exceptions = $this->exceptions->forReport(
            $viewer,
            array_map(fn (array $entry): int => (int) $entry[0]->getKey(), $kept),
            array_values($enrollments->modelKeys()),
            $from, $to, $exceptionNotes,
        );
        $rows = [];
        $strategies = [];

        foreach ($kept as [$intervention, $row, $withheld]) {
            $rows[] = ['exceptions' => $row['detail'] ? $exceptions[(int) $intervention->getKey()] ?? [] : [], 'exceptions_withheld' => $withheld] + $row;

            if ($row['detail']) {
                $this->collectStrategy($intervention, $strategies);
            }
        }

        return ['rows' => $rows, 'total' => count($found), 'not_for_reports' => $notForReports, 'strategies' => $strategies];
    }

    /**
     * @param  list<array<string, string>>  $strategies
     */
    protected function collectStrategy(Intervention $intervention, array &$strategies): void
    {
        $strategy = PedagogicalText::meaningful($intervention->strategy_label);

        if ($strategy === null) {
            return;
        }

        $strategies[] = ['source' => 'measure', 'context' => (string) ($intervention->typeLabel() ?? 'Medida'), 'text' => $strategy];
    }

    /**
     * A vigência da medida cruza o intervalo: começou até ao fim dele e não acabou (nem
     * foi concluída) antes do início.
     *
     * @param  Builder<Intervention>  $query
     */
    protected function overlapping(Builder $query, string $from, string $to): void
    {
        $query->whereDate('started_on', '<=', $to)
            ->where(fn (Builder $inner) => $inner->whereNull('expected_end_on')->orWhereDate('expected_end_on', '>=', $from))
            ->where(fn (Builder $inner) => $inner->whereNull('concluded_on')->orWhereDate('concluded_on', '>=', $from));
    }

    protected function activeOn(Intervention $intervention, string $today): bool
    {
        return in_array($intervention->status, [InterventionStatus::New, InterventionStatus::InProgress], true)
            && ($intervention->expected_end_on === null || $intervention->expected_end_on->toDateString() >= $today);
    }

    protected function within(string $day, string $from, string $to): bool
    {
        return $day >= $from && $day <= $to;
    }

    /** «12.00» → «12»; «12.50» → «12,5», com a unidade do indicador. */
    protected function valueLabel(StudentGoal $goal, string $raw): string
    {
        $number = rtrim(rtrim(number_format((float) $raw, 2, ',', ''), '0'), ',');
        $number = $number === '' ? '0' : $number;

        return match ($goal->indicator_type->value) {
            'percentage' => $number.' %',
            'duration' => $number.' min',
            'frequency' => $goal->indicator_unit === null || trim($goal->indicator_unit) === '' ? $number : $number.' '.$goal->indicator_unit,
            default => $number,
        };
    }
}
