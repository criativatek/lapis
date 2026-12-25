<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\GoalAutonomyLevel;
use App\Models\GoalIndicatorType;
use App\Models\GoalPerformance;
use App\Models\GoalScaleLevel;
use App\Models\GoalStatus;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\StudentGoalReview;
use App\Models\User;
use App\Support\Accompaniment\GoalTransition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * O que se LÊ dos objetivos individuais (E13; D6, D7, D8) — a implementação das linhas
 * `GOALS_*` de StudentReadingTable. Quem chama já decidiu o acesso ao aluno
 * (StudentGoalPolicy / StudentPolicy); isto decide só o que cada leitura devolve.
 *
 *  - Quem acompanha HOJE o aluno lê os objetivos ATIVOS (âncora em vigor) por inteiro —
 *    um só registo, lido e escrito por todos os que acompanham, nunca copiado.
 *  - Um objetivo que é HISTÓRIA (âncora terminada) lê-se como a história dos
 *    acompanhamentos: a existência, a área, o período, o estado, o autor e o que foi
 *    partilhado com a turma. Por inteiro só para quem o escreveu.
 *  - Os professores das turmas do aluno leem só os objetivos ativos MARCADOS «partilhar»:
 *    descrição, área, prazo, estado e estratégias. Nunca a situação inicial, o resultado
 *    pretendido, os critérios, as observações nem as revisões.
 *
 * CONSTANTE EM CONSULTAS: cada leitura carrega tudo de uma vez; nenhum ciclo consulta.
 * Nenhuma pontuação, nenhuma média, nenhuma ordenação por «desempenho».
 */
final class StudentGoalReader
{
    /** Cada objetivo mostra na ficha do aluno só a ÚLTIMA observação; as outras leem-se na sua página. */
    public const RECENT_OBSERVATIONS = 1;

    /** O máximo de objetivos que a lista «Objetivos» mostra de uma vez. */
    public const MAX_ROWS = 200;

    /** Quantos dias à frente a «Visão geral» avisa de um prazo. */
    public const DEADLINE_DAYS = 30;

    /**
     * Os objetivos do aluno, para a ficha de quem o acompanha hoje.
     *
     * @return list<array<string, mixed>>
     */
    public function forStudent(Student $student, User $viewer): array
    {
        $goals = StudentGoal::query()
            ->where('student_id', $student->getKey())
            ->with([
                'accompaniment', 'author:id,name', 'responsibles:id,name',
                'observations' => fn ($query) => $query->with(['author:id,name', 'session:id,occurs_on'])->orderByDesc('observed_on')->orderByDesc('id'),
                'reviews' => fn ($query) => $query->with('reviewer:id,name')->orderByDesc('reviewed_on')->orderByDesc('id'),
            ])
            ->withExists('continuations')
            ->orderBy('id')
            ->get();

        return array_values($this->sortForReading($goals)
            ->map(fn (StudentGoal $goal): array => $this->present($goal, $viewer, self::RECENT_OBSERVATIONS))
            ->all());
    }

    /**
     * O que a ficha do aluno acompanhado recebe: os objetivos e as listas fechadas das
     * observações em dois toques (um nível e «Registar»).
     *
     * @return array{goals: list<array<string, mixed>>, goalOptions: array<string, mixed>}
     */
    public function studentPageProps(Student $student, User $viewer): array
    {
        return [
            'goals' => $this->forStudent($student, $viewer),
            'goalOptions' => [
                'scaleLevels' => GoalScaleLevel::options(),
                'autonomyLevels' => GoalAutonomyLevel::options(),
                'performances' => GoalPerformance::options(),
                'today' => Accompaniment::tenantToday()->toDateString(),
            ],
        ];
    }

    /**
     * Um objetivo, por inteiro (página do objetivo), para quem o pode ver.
     *
     * @return array<string, mixed>
     */
    public function one(StudentGoal $goal, User $viewer): array
    {
        $goal->load([
            'accompaniment', 'author:id,name', 'responsibles:id,name', 'student.identity',
            'observations' => fn ($query) => $query->with(['author:id,name', 'session:id,occurs_on'])->orderByDesc('observed_on')->orderByDesc('id'),
            'reviews' => fn ($query) => $query->with('reviewer:id,name')->orderByDesc('reviewed_on')->orderByDesc('id'),
        ]);
        $goal->loadExists('continuations');

        return $this->present($goal, $viewer, null);
    }

    /**
     * «AO LONGO DO TEMPO» (EE11): o objetivo ANTERIOR, de que este é a continuação (§10.19), com
     * as três leituras de cada observação. Só quando quem lê já lê os DOIS por inteiro
     * (`readsInFull`): a vista não abre nada. Nulo em qualquer outro caso, sem dizer porquê. Sem
     * notas nem autores — leem-se na página desse objetivo. Só o imediatamente anterior: três
     * consultas, seja qual for a história.
     *
     * @return array<string, mixed>|null
     */
    public function previousInTime(StudentGoal $goal, User $viewer): ?array
    {
        if ($goal->continued_from_goal_id === null || ! $this->readsInFull($goal, $viewer)) {
            return null;
        }

        $previous = $goal->continuedFrom()
            ->where('student_id', $goal->student_id)
            ->with(['accompaniment', 'observations' => fn ($query) => $query->orderBy('observed_on')->orderBy('id')])
            ->first();

        if ($previous === null || ! $this->readsInFull($previous, $viewer)) {
            return null;
        }

        return [
            'indicator' => $this->indicator($previous),
            'observations' => $previous->observations
                ->map(fn (StudentGoalObservation $observation): array => [
                    'ulid' => $observation->ulid,
                    'observed_on' => $observation->observed_on->toDateString(),
                    ...$this->readings($previous, $observation),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * A lista «Objetivos» da área: os objetivos ATIVOS dos alunos que o utilizador
     * acompanha hoje (os seus e os de quem acompanha com ele), com filtros por aluno e
     * por estado. Sem observações nem textos privados: só o necessário para escolher.
     *
     * @return array{rows: list<array<string, mixed>>, truncated: bool, toReview: list<array{student_ulid: string, identification: string, count: int, href: string}>, students: list<array{ulid: string, identification: string}>}
     */
    public function listFor(User $user, ?string $studentUlid, ?GoalStatus $status): array
    {
        $mine = Accompaniment::query()->current()->forProfessional($user)->with('student.identity')->get();
        $students = $mine->pluck('student')->unique('id')->values();
        $studentIds = $students->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $selected = $studentUlid === null ? null : $students->firstWhere('ulid', $studentUlid);

        $goals = $studentIds === [] ? collect() : StudentGoal::query()
            ->whereIn('student_id', $selected === null ? $studentIds : [(int) $selected->getKey()])
            ->whereIn('accompaniment_id', Accompaniment::query()->current()->select('id'))
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status->value))
            ->with(['student.identity', 'author:id,name'])
            ->withCount('observations')
            ->withMax('observations', 'observed_on')
            ->orderByDesc('id')
            ->limit(self::MAX_ROWS + 1)
            ->get();

        $truncated = $goals->count() > self::MAX_ROWS;
        $today = Accompaniment::tenantToday()->toDateString();

        $rows = array_values($this->sortForReading($goals->take(self::MAX_ROWS))
            ->map(fn (StudentGoal $goal): array => [
                'ulid' => $goal->ulid,
                'student_ulid' => $goal->student->ulid,
                'identification' => $goal->student->identificationLabel(),
                'description' => $goal->description,
                'area_label' => $goal->area?->label(),
                'due_on' => $goal->due_on?->toDateString(),
                'overdue' => $this->overdue($goal, $today),
                'status' => $goal->status->value,
                'status_label' => $goal->status->label(),
                'indicator_label' => $goal->indicator_type->label(),
                'shared' => $goal->share_with_class_teachers,
                'observations_count' => (int) $goal->getAttribute('observations_count'),
                'last_observed_on' => $this->dateOrNull($goal->getAttribute('observations_max_observed_on')),
                'author' => (int) $goal->created_by === (int) $user->getKey() ? (string) $user->name : ($goal->author->name ?? ''),
                'href' => route('accompaniment.goals.show', $goal->ulid),
            ])
            ->all());

        return [
            'rows' => $rows,
            'truncated' => $truncated,
            // Os objetivos de acompanhamentos terminados que ficaram «Por rever» (§10.19): não
            // entram na lista (não se escrevem), mas contam-se, por aluno, com a ligação à ficha.
            'toReview' => $this->toReviewByStudent($students, Accompaniment::tenantToday()),
            'students' => array_values($students
                ->map(fn (Student $student): array => ['ulid' => $student->ulid, 'identification' => $student->identificationLabel()])
                ->sortBy(fn (array $row): string => mb_strtolower($row['identification']))
                ->all()),
        ];
    }

    /**
     * Os prazos dos objetivos «em curso» que o utilizador pode escrever — dos alunos que
     * acompanha hoje, com a âncora em vigor — com o prazo nos próximos 30 dias ou já
     * passado. Uma consulta, seja qual for o número de alunos.
     *
     * @param  list<int>  $studentIds  os alunos que o utilizador acompanha hoje
     * @return list<array<string, mixed>>
     */
    public function deadlines(array $studentIds, CarbonImmutable $today): array
    {
        if ($studentIds === []) {
            return [];
        }

        $limit = $today->addDays(self::DEADLINE_DAYS)->toDateString();

        $goals = StudentGoal::query()
            ->whereIn('student_id', $studentIds)
            ->where('status', GoalStatus::InProgress->value)
            ->whereNotNull('due_on')
            ->whereDate('due_on', '<=', $limit)
            ->whereIn('accompaniment_id', Accompaniment::query()->current($today)->select('id'))
            ->with('student.identity')
            ->limit(self::MAX_ROWS)
            ->get();

        return array_values($goals
            ->map(fn (StudentGoal $goal): array => [
                'ulid' => $goal->ulid,
                'student_ulid' => $goal->student->ulid,
                'identification' => $goal->student->identificationLabel(),
                'description' => $goal->description,
                'due_on' => $goal->due_on?->toDateString(),
                'days_left' => (int) $today->diffInDays(CarbonImmutable::parse((string) $goal->due_on?->toDateString()), false),
                'href' => route('accompaniment.goals.show', $goal->ulid),
            ])
            ->sortBy(fn (array $row): string => $row['due_on'].'|'.mb_strtolower((string) $row['identification']).'|'.$row['ulid'])
            ->all());
    }

    /**
     * «POR REVER» (§10.19, GoalTransition) dos alunos que o utilizador acompanha hoje: quantos
     * objetivos «Em curso» de acompanhamentos TERMINADOS ninguém continuou, por aluno. Quem
     * acompanha hoje lê a existência desses objetivos (GOALS_HISTORY); aqui só se contam. Uma
     * consulta, seja qual for o número de alunos.
     *
     * @param  Collection<int, Student>  $students  os alunos que o utilizador acompanha hoje
     * @return list<array{student_ulid: string, identification: string, count: int, href: string}>
     */
    public function toReviewByStudent(Collection $students, CarbonImmutable $today): array
    {
        $studentIds = $students->map(fn (Student $student): int => (int) $student->getKey())->values()->all();

        if ($studentIds === []) {
            return [];
        }

        $counts = StudentGoal::query()
            ->whereIn('student_id', $studentIds)
            ->where('status', GoalStatus::InProgress->value)
            ->whereIn('accompaniment_id', Accompaniment::query()->ended($today)->select('id'))
            ->whereDoesntHave('continuations')
            ->selectRaw('student_id, count(*) as total')
            ->groupBy('student_id')
            ->pluck('total', 'student_id');

        return array_values($students
            ->filter(fn (Student $student): bool => (int) ($counts[$student->getKey()] ?? 0) > 0)
            ->map(fn (Student $student): array => [
                'student_ulid' => $student->ulid,
                'identification' => $student->identificationLabel(),
                'count' => (int) $counts[$student->getKey()],
                'href' => route('accompaniment.students.show', $student->ulid).'#seccao-continuidade',
            ])
            ->sortBy(fn (array $row): string => mb_strtolower($row['identification']))
            ->all());
    }

    /**
     * O que os professores das turmas do aluno leem (D7): os objetivos ATIVOS marcados
     * «partilhar» — descrição, área, prazo, estado e estratégias. Nada mais.
     *
     * @return list<array<string, mixed>>
     */
    public function sharedWithClassTeachers(Student $student): array
    {
        return array_values(StudentGoal::query()
            ->where('student_id', $student->getKey())
            ->where('share_with_class_teachers', true)
            ->whereIn('accompaniment_id', Accompaniment::query()->current()->select('id'))
            ->with('author:id,name')
            ->orderBy('id')
            ->get()
            ->map(fn (StudentGoal $goal): array => [
                'description' => $goal->description,
                'area_label' => $goal->area?->label(),
                'due_on' => $goal->due_on?->toDateString(),
                'status_label' => $goal->status->label(),
                'strategies' => $goal->strategies,
                'professional' => $goal->author->name ?? '',
            ])
            ->all());
    }

    /**
     * DIÁRIO COM ETIQUETAS (decisão 4 do contributo 1): os objetivos que o AUTOR de uma
     * sessão pode marcar como «trabalhados», por aluno — os ATIVOS (âncora em vigor) dos
     * alunos que ele acompanha HOJE, a mesma regra de `forStudent()` e de StudentGoalPolicy.
     * Um aluno que o autor não acompanha hoje não tem nenhum. Duas consultas, seja qual for o
     * número de alunos.
     *
     * @param  array<int, int>  $studentIds
     * @return array<int, list<StudentGoal>> por id do aluno
     */
    public function workableInSessions(User $author, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        $accompanied = Accompaniment::query()
            ->current()
            ->forProfessional($author)
            ->whereIn('student_id', $studentIds)
            ->pluck('student_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($accompanied === []) {
            return [];
        }

        $goals = StudentGoal::query()
            ->whereIn('student_id', $accompanied)
            ->whereIn('accompaniment_id', Accompaniment::query()->current()->select('id'))
            ->orderBy('id')
            ->limit(self::MAX_ROWS)
            ->get();

        $result = [];

        foreach ($this->sortForReading($goals) as $goal) {
            $result[(int) $goal->student_id][] = $goal;
        }

        return $result;
    }

    /**
     * Os profissionais que podem ser responsáveis por um objetivo deste aluno: quem o
     * acompanha hoje.
     *
     * @return list<array{id: int, name: string}>
     */
    public function possibleResponsibles(Student $student, User $viewer): array
    {
        return array_values(Accompaniment::query()
            ->current()
            ->where('student_id', $student->getKey())
            ->with('professional:id,name')
            ->get()
            ->unique('user_id')
            ->map(fn (Accompaniment $accompaniment): array => [
                'id' => (int) $accompaniment->user_id,
                'name' => (int) $accompaniment->user_id === (int) $viewer->getKey() ? (string) $viewer->name : $accompaniment->professional->name,
            ])
            ->sortBy(fn (array $row): string => ($row['id'] === (int) $viewer->getKey() ? '0' : '1').mb_strtolower($row['name']))
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function present(StudentGoal $goal, User $viewer, ?int $observationLimit): array
    {
        $active = $goal->isActive();
        $own = (int) $goal->created_by === (int) $viewer->getKey();
        $full = $this->readsInFull($goal, $viewer);
        $shared = $goal->share_with_class_teachers;
        $today = Accompaniment::tenantToday()->toDateString();

        $base = [
            'ulid' => $goal->ulid,
            'active' => $active,
            'full' => $full,
            'can_write' => $active,
            'area' => $goal->area?->value,
            'area_label' => $goal->area?->label(),
            'starts_on' => $goal->starts_on->toDateString(),
            'due_on' => $goal->due_on?->toDateString(),
            'overdue' => $this->overdue($goal, $today),
            'status' => $goal->status->value,
            'status_label' => $goal->status->label(),
            'status_changed_on' => $goal->status_changed_on?->toDateString(),
            // «Por rever» (§10.19): em curso, da história e por continuar — derivado, nunca guardado.
            'to_review' => GoalTransition::toReview($goal, $goal->accompaniment, (bool) $goal->getAttribute('continuations_exists')),
            'shared' => $shared,
            'author' => $own ? (string) $viewer->name : ($goal->author->name ?? ''),
            'indicator' => $this->indicator($goal),
            'observations_count' => $goal->observations->count(),
        ];

        if (! $full) {
            return $base + [
                'description' => $shared ? $goal->description : null,
                'strategies' => $shared ? $goal->strategies : null,
                'initial_situation' => null,
                'expected_outcome' => null,
                'monitoring_criteria' => null,
                'responsibles' => [],
                'responsible_ids' => [],
                'observations' => [],
                'reviews' => [],
            ];
        }

        $observations = $observationLimit === null ? $goal->observations : $goal->observations->take($observationLimit);

        return $base + [
            'description' => $goal->description,
            'strategies' => $goal->strategies,
            'initial_situation' => $goal->initial_situation,
            'expected_outcome' => $goal->expected_outcome,
            'monitoring_criteria' => $goal->monitoring_criteria,
            'responsibles' => $goal->responsibles
                ->map(fn (User $user): string => (int) $user->getKey() === (int) $viewer->getKey() ? (string) $viewer->name : $user->name)
                ->values()
                ->all(),
            'responsible_ids' => $goal->responsibles->map(fn (User $user): int => (int) $user->getKey())->values()->all(),
            'observations' => $observations
                ->map(fn (StudentGoalObservation $observation): array => $this->observationRow($goal, $observation, $viewer, $active))
                ->values()
                ->all(),
            'reviews' => $goal->reviews
                ->map(fn (StudentGoalReview $review): array => [
                    'ulid' => $review->ulid,
                    'reviewed_on' => $review->reviewed_on->toDateString(),
                    'decision' => $review->decision->value,
                    'decision_label' => $review->decision->label(),
                    'grounds' => $review->grounds,
                    'reviewer' => (int) $review->reviewed_by === (int) $viewer->getKey() ? (string) $viewer->name : ($review->reviewer->name ?? ''),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Uma observação apresentada como na ficha, só para consulta (o painel «Continuidade»,
     * §10.19). Quem chama já decidiu que a pode ler: um objetivo-história lido por inteiro,
     * isto é, escrito por quem lê (GOALS_HISTORY_DETAIL).
     *
     * @return array<string, mixed>
     */
    public function observationForReading(StudentGoal $goal, StudentGoalObservation $observation, User $viewer): array
    {
        return $this->observationRow($goal, $observation, $viewer, false);
    }

    /**
     * @return array<string, mixed>
     */
    private function observationRow(StudentGoal $goal, StudentGoalObservation $observation, User $viewer, bool $active): array
    {
        $own = (int) $observation->created_by === (int) $viewer->getKey();

        return [
            'ulid' => $observation->ulid,
            'observed_on' => $observation->observed_on->toDateString(),
            ...$this->readings($goal, $observation),
            'note' => $observation->note,
            'author' => $own ? (string) $viewer->name : ($observation->author->name ?? ''),
            'is_own' => $own,
            'can_remove' => $own && $active,
            'session_on' => $observation->session?->occurs_on->toDateString(),
        ];
    }

    /**
     * As três leituras de uma observação, SEPARADAS: o indicador, a autonomia, o desempenho.
     *
     * @return array<string, string|null>
     */
    private function readings(StudentGoal $goal, StudentGoalObservation $observation): array
    {
        return [
            'value' => $observation->value === null ? null : $this->number($observation->value),
            'value_label' => $observation->value === null ? null : $this->valueLabel($goal->indicator_type, $observation->value, $goal->indicator_unit),
            'scale_level' => $observation->scale_level?->value,
            'scale_label' => $observation->scale_level?->label(),
            'autonomy_level' => $observation->autonomy_level?->value,
            'autonomy_label' => $observation->autonomy_level?->label(),
            'performance' => $observation->performance?->value,
            'performance_label' => $observation->performance?->label(),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function indicator(StudentGoal $goal): array
    {
        return [
            'type' => $goal->indicator_type->value,
            'label' => $goal->indicator_type->label(),
            'unit' => $goal->indicator_unit,
            'target' => $goal->indicator_target === null ? null : $this->number($goal->indicator_target),
            'target_label' => $goal->indicator_target === null ? null : $this->valueLabel($goal->indicator_type, $goal->indicator_target, $goal->indicator_unit),
        ];
    }

    /**
     * Por inteiro: um objetivo ativo (quem acompanha hoje lê-o todo), ou a história que o
     * próprio escreveu. A história de outro autor lê-se como a dos acompanhamentos.
     */
    private function readsInFull(StudentGoal $goal, User $viewer): bool
    {
        return $goal->isActive() || (int) $goal->created_by === (int) $viewer->getKey();
    }

    /**
     * Ativos primeiro, depois os em curso, pelo prazo; nunca por «desempenho».
     *
     * @param  Collection<int, StudentGoal>  $goals
     * @return Collection<int, StudentGoal>
     */
    private function sortForReading(Collection $goals): Collection
    {
        return $goals->sortBy(fn (StudentGoal $goal): string => implode('|', [
            $goal->relationLoaded('accompaniment') && ! $goal->accompaniment->isCurrent() ? '1' : '0',
            $goal->status === GoalStatus::InProgress ? '0' : '1',
            $goal->due_on?->toDateString() ?? '9999-12-31',
            str_pad((string) $goal->getKey(), 12, '0', STR_PAD_LEFT),
        ]))->values();
    }

    private function overdue(StudentGoal $goal, string $today): bool
    {
        return $goal->status === GoalStatus::InProgress && $goal->due_on !== null && $goal->due_on->toDateString() < $today;
    }

    private function valueLabel(GoalIndicatorType $type, string $raw, ?string $unit): string
    {
        $number = $this->number($raw);

        return match ($type) {
            GoalIndicatorType::Percentage => $number.' %',
            GoalIndicatorType::Duration => $number.' min',
            GoalIndicatorType::Frequency => $unit === null || $unit === '' ? $number : $number.' '.$unit,
            default => $number,
        };
    }

    /** «12.00» → «12»; «12.50» → «12,5» (pt-PT). */
    private function number(string $raw): string
    {
        $formatted = rtrim(rtrim(number_format((float) $raw, 2, ',', ''), '0'), ',');

        return $formatted === '' ? '0' : $formatted;
    }

    private function dateOrNull(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
    }
}
