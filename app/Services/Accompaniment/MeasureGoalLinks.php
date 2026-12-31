<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionTargetType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Interventions\MeasureReferences;
use App\Support\Interventions\MeasuresReachingEnrollment;
use App\Support\SupportSessions\ReservedAreas;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * MEDIDA ↔ OBJETIVOS INDIVIDUAIS (EE06, parte 1; docs/domain-model.md §10.15): que objetivos
 * uma medida serve, e que medidas suportam um objetivo. Uma medida do acompanhamento liga-se aos
 * objetivos do seu aluno; uma medida da turma, aos dos alunos que NOMEIA (aluno ou grupo).
 *
 * A LIGAÇÃO NÃO ABRE NADA. Cada leitura passa pelas regras que já existiam (StudentReadingTable):
 *  - quem acompanha HOJE o aluno lê os objetivos ativos (GOALS_ACTIVE) e, da história, os que
 *    escreveu ou os que foram partilhados (GOALS_HISTORY, GOALS_HISTORY_DETAIL);
 *  - quem só leciona a turma lê os objetivos ativos PARTILHADOS com a turma (GOALS_SHARED).
 * O que quem lê não alcança fica de fora sem aviso nenhum — nem uma contagem.
 *
 * ESCREVER nunca desfaz às escondidas: quem edita uma medida sem poder ler um dos objetivos
 * ligados deixa essa ligação como estava.
 *
 * A auditoria leva só o número de ligações acrescentadas e retiradas.
 */
final class MeasureGoalLinks
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly LegalFrameworkResolver $frameworks,
        private readonly CurrentOrganization $currentOrganization,
    ) {}

    /**
     * Os objetivos que o formulário da medida de um aluno acompanhado oferece.
     *
     * @return list<array<string, mixed>>
     */
    public function optionsForStudent(Student $student, User $user): array
    {
        return array_values($this->linkable([(int) $student->getKey()], $user)
            ->map(fn (StudentGoal $goal): array => $this->row($goal, true) + ['enrollment_id' => null])
            ->all());
    }

    /**
     * Os que o formulário da medida da turma oferece, com a inscrição do aluno: só se mostram
     * os dos alunos escolhidos.
     *
     * @return list<array<string, mixed>>
     */
    public function optionsForClass(SchoolClass $class, User $user): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $enrollments = $class->activeEnrollments()->pluck('id', 'student_id');
        $studentIds = $enrollments->keys()->all();
        $accompanied = $this->accompaniedToday($user, $studentIds);

        return array_values($this->linkable($studentIds, $user)
            ->map(fn (StudentGoal $goal): array => $this->row($goal, in_array((int) $goal->student_id, $accompanied, true)) + ['enrollment_id' => (int) $enrollments[$goal->student_id]])
            ->all());
    }

    /**
     * Liga a medida aos objetivos pedidos (`null` = o pedido não os trouxe) e retira os de alunos
     * que a medida já não nomeia. Só se acrescentam objetivos ATIVOS que quem escreve pode ler.
     *
     * @param  list<string>|null  $ulids
     * @return array{added: int, removed: int}
     */
    public function sync(Intervention $measure, User $user, ?array $ulids): array
    {
        $linked = $measure->goals()->with('accompaniment')->get();

        if ($linked->isEmpty() && ($ulids === null || $ulids === [])) {
            return ['added' => 0, 'removed' => 0];
        }

        $studentIds = $this->studentIdsOf($measure);
        $still = $linked->filter(fn (StudentGoal $goal): bool => in_array((int) $goal->student_id, $studentIds, true));
        $keep = $still->modelKeys();

        if ($ulids !== null) {
            $accompanied = $this->accompaniedToday($user, $studentIds);
            $visible = $still->filter(fn (StudentGoal $goal): bool => $this->enabled() && $this->readable($goal, $user, $accompanied));
            $allowed = $this->linkable($studentIds, $user)->concat($visible)->keyBy('ulid');
            $wanted = [];

            foreach (array_unique($ulids) as $ulid) {
                $goal = $allowed->get($ulid);

                // Já estava ligado, mas a medida deixou de nomear o aluno: sai, sem recusar a edição.
                if ($goal === null && $linked->contains('ulid', $ulid)) {
                    continue;
                }

                if (! $goal instanceof StudentGoal) {
                    throw ValidationException::withMessages(['goal_ulids' => __('O objetivo indicado não existe para os alunos desta medida.')]);
                }

                $wanted[] = (int) $goal->getKey();
            }

            // As ligações que quem escreve não lê ficam como estavam.
            $keep = [...array_diff($keep, $visible->modelKeys()), ...$wanted];
        }

        $changes = $measure->goals()->sync(array_values(array_unique(array_map('intval', $keep))));

        return ['added' => count($changes['attached']), 'removed' => count($changes['detached'])];
    }

    /**
     * Os objetivos de cada medida que ESTA pessoa pode ler, por ulid da medida. Quem chama já
     * decidiu que ela lê a medida (pela turma ou pelo acompanhamento). Consultas constantes.
     *
     * @param  iterable<Intervention>  $measures
     * @param  int|null  $onlyStudentId  na página de um aluno, nunca os de um colega do grupo
     * @return array<string, list<array<string, mixed>>>
     */
    public function forMeasures(iterable $measures, User $viewer, ?int $onlyStudentId = null): array
    {
        $measures = EloquentCollection::make($measures);

        if ($measures->isEmpty()) {
            return [];
        }

        // Sem ligações — o caso de quase todas as páginas — fica-se por uma consulta.
        $measures->loadMissing('goals');

        if ($measures->every(fn (Intervention $measure): bool => $measure->goals->isEmpty()) || ! $this->enabled()) {
            return [];
        }

        $measures->loadMissing('goals.accompaniment');
        $accompanied = $this->accompaniedToday($viewer, $measures
            ->flatMap(fn (Intervention $measure): array => $measure->goals->pluck('student_id')->all())
            ->unique()->values()->all());
        $result = [];

        foreach ($measures as $measure) {
            $rows = array_values($measure->goals
                ->filter(fn (StudentGoal $goal): bool => ($onlyStudentId === null || (int) $goal->student_id === $onlyStudentId)
                    && $this->readable($goal, $viewer, $accompanied))
                ->map(fn (StudentGoal $goal): array => $this->row($goal, in_array((int) $goal->student_id, $accompanied, true)))
                ->all());

            if ($rows !== []) {
                $result[$measure->ulid] = $rows;
            }
        }

        return $result;
    }

    /**
     * As medidas que servem um objetivo, para quem o lê POR INTEIRO (quem acompanha hoje o
     * aluno). As do acompanhamento leem-se todas, também a história; as da turma, só as ativas —
     * ou todas, se quem lê leciona a turma (ACTIVE_MEASURES): designação, estado e datas.
     *
     * @return list<array<string, mixed>>
     */
    public function measuresFor(StudentGoal $goal, User $viewer): array
    {
        $organization = $this->currentOrganization->get();
        $today = $organization->today()->toDateString();
        $taught = SchoolClass::query()->inSchool()->taughtBy($viewer)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $rows = [];

        $measures = $goal->measures()
            // Só medidas da escola (ou ancoradas ao aluno, sem turma): nunca de uma UC do superior.
            ->where(fn ($query) => $query->whereNull('interventions.class_id')
                ->orWhereIn('interventions.class_id', SchoolClass::query()->inSchool()->select('classes.id')))
            ->with(['supportMeasures', 'schoolClass.subject', 'student:id,ulid'])
            ->orderBy('interventions.started_on')
            ->orderBy('interventions.id')
            ->get();

        foreach ($measures as $measure) {
            $anchored = $measure->isStudentAnchored();
            $teaches = ! $anchored && in_array((int) $measure->class_id, $taught, true);
            $active = $measure->status->isOpen() && ($measure->expected_end_on === null || $measure->expected_end_on->toDateString() >= $today);

            if (! $anchored && ! $teaches && ! $active) {
                continue;
            }

            $class = $anchored ? null : $measure->schoolClass;

            $rows[] = [
                'ulid' => $measure->ulid,
                'references' => MeasureReferences::forIntervention($measure, $this->frameworks->for($organization, $measure->started_on)),
                'type_label' => $measure->typeLabel(),
                'status_label' => $measure->status->label(),
                'started_on' => $measure->started_on->toDateString(),
                'class_label' => $class === null ? null : $class->label.' · '.$class->subject->name,
                'href' => match (true) {
                    $anchored && $measure->student !== null => route('accompaniment.students.measures.index', $measure->student->ulid).'#medida-'.$measure->ulid,
                    $teaches && $class !== null => route('interventions.show', $class->ulid).'#medida-'.$measure->ulid,
                    default => null,
                },
            ];
        }

        return $rows;
    }

    /**
     * Os alunos a quem um objetivo desta medida pode pertencer: o da âncora, ou os que a medida da
     * turma NOMEIA. Uma medida de toda a turma não nomeia ninguém.
     *
     * @return list<int>
     */
    public static function studentIdsOf(Intervention $measure): array
    {
        if ($measure->isStudentAnchored()) {
            return [(int) $measure->student_id];
        }

        if ($measure->target_type === InterventionTargetType::SchoolClass) {
            return [];
        }

        $measure->load('participants');

        return array_values(Enrollment::query()
            ->whereKey(MeasuresReachingEnrollment::participantIds($measure))
            ->pluck('student_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all());
    }

    /**
     * Os objetivos ATIVOS que esta pessoa pode ler destes alunos. Quem chama já decidiu que ela
     * escreve medidas destes alunos (leciona-lhes a turma ou acompanha-os hoje).
     *
     * @param  array<int, int|string>  $studentIds
     * @return Collection<int, StudentGoal>
     */
    private function linkable(array $studentIds, User $user): Collection
    {
        if ($studentIds === [] || ! $this->enabled()) {
            return collect();
        }

        $accompanied = $this->accompaniedToday($user, $studentIds);

        return StudentGoal::query()
            ->whereIn('student_id', $studentIds)
            ->whereIn('accompaniment_id', Accompaniment::query()->current()->select('id'))
            ->where(fn (Builder $query) => $query
                ->whereIn('student_id', $accompanied)
                ->orWhere('share_with_class_teachers', true))
            ->with('accompaniment')
            ->orderBy('id')
            ->limit(StudentGoalReader::MAX_ROWS)
            ->get()
            ->filter(fn (StudentGoal $goal): bool => $this->readable($goal, $user, $accompanied))
            ->values()
            ->toBase();
    }

    /**
     * @param  list<int>  $accompanied
     */
    private function readable(StudentGoal $goal, User $viewer, array $accompanied): bool
    {
        if (trim((string) $goal->description) === '') {
            return false;
        }

        $active = $goal->isActive();

        return in_array((int) $goal->student_id, $accompanied, true)
            ? $active || $goal->share_with_class_teachers || (int) $goal->created_by === (int) $viewer->getKey()
            : $active && $goal->share_with_class_teachers;
    }

    /**
     * @param  array<int, int|string>  $studentIds
     * @return list<int>
     */
    private function accompaniedToday(User $user, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        return array_values(Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->whereIn('student_id', $studentIds)
            ->pluck('student_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function row(StudentGoal $goal, bool $mayOpen): array
    {
        return [
            'ulid' => $goal->ulid,
            'description' => $goal->description,
            'area_label' => $goal->area?->label(),
            'status_label' => $goal->status->label(),
            // A página do objetivo só abre a quem acompanha hoje o aluno.
            'href' => $mayOpen ? route('accompaniment.goals.show', $goal->ulid) : null,
        ];
    }

    private function enabled(): bool
    {
        // Numa sessão de suporte, os objetivos do acompanhamento não se leem (área reservada).
        return $this->entitlements->allows('accompaniment') && ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT);
    }
}
