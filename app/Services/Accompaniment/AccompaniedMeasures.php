<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Interventions\CurricularAdaptationContent;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Interventions\MeasureDesignations;
use App\Support\Interventions\MeasureReferences;
use App\Support\Interventions\MeasuresReachingEnrollment;
use App\Support\Interventions\PedagogicalText;
use App\Support\Interventions\StudentAnchoredMeasures;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * As medidas ATIVAS e as adaptações à avaliação de um ou mais alunos, lidas para
 * quem os ACOMPANHA (E13, D6): designação, nível, estado e datas — nunca o
 * motivo, a descrição, o objetivo nem as notas de revisão, a não ser que quem lê
 * leccione também a turma da medida (StudentReadingTable::MEASURE_DETAIL).
 *
 * O ÚNICO LEITOR DESTA PÁGINA e da ficha individual: a lista agrupada por aluno
 * e a ficha de um aluno só diferem no filtro. Lê SÓ pelos campos públicos do
 * modelo `Intervention`.
 *
 * USA O LEITOR PARTILHADO DAS MEDIDAS: quem a medida alcança vem de
 * MeasuresReachingEnrollment (individual, grupo só participantes, turma inteira),
 * e o que conta como ativo segue AssessmentAdaptations — «Planeada» ou «Em curso»,
 * com a vigência (`expected_end_on`) por terminar —, para a área do acompanhamento e
 * os avisos do lado da turma nunca discordarem.
 */
class AccompaniedMeasures
{
    public function __construct(
        protected LegalFrameworkResolver $frameworks,
        protected CurrentOrganization $currentOrganization,
        protected MeasureGoalLinks $goals,
    ) {}

    /**
     * @param  array<int, int>  $studentIds
     * @param  bool  $withConcretisation  traz também o bloco «Adaptação curricular» (o de uma medida
     *                                    da turma só a quem a leciona) e os objetivos que a
     *                                    medida serve — só para a ficha e a lista das medidas
     * @return array<int, list<array<string, mixed>>> medidas por id de aluno
     */
    public function forStudents(array $studentIds, User $viewer, bool $withConcretisation = false): array
    {
        if ($studentIds === []) {
            return [];
        }

        $today = $this->currentOrganization->get()->today();
        $anchored = $this->anchoredForStudents($studentIds, $viewer, $today, withConcretisation: $withConcretisation);

        $enrollments = Enrollment::query()
            ->inSchool()
            ->whereIn('student_id', $studentIds)
            ->get(['id', 'student_id', 'class_id']);

        if ($enrollments->isEmpty()) {
            return $anchored;
        }

        $taught = SchoolClass::query()->inSchool()->taughtBy($viewer)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        // ESTADOS E VIGÊNCIA COMO AS ADAPTAÇÕES DA TURMA (AssessmentAdaptations): «Planeada» e
        // «Em curso», e a vigência (`expected_end_on`) ainda não terminada hoje. Assim a área
        // do acompanhamento e os avisos do lado da turma nunca discordam.
        $interventions = $this->classMeasuresQuery($enrollments->pluck('class_id')->unique()->all(), $today, needingReview: false)
            ->with(['supportMeasures', 'participants', 'schoolClass.subject', 'schoolClass.academicYear'])
            ->orderBy('started_on')
            ->orderBy('id')
            ->get();

        $result = [];

        foreach ($interventions as $intervention) {
            $teaches = in_array((int) $intervention->class_id, $taught, true);
            $row = $this->row($intervention, $teaches);

            if ($withConcretisation && $teaches) {
                $row['curricular_adaptation'] = CurricularAdaptationContent::for($intervention);
            }

            // QUEM A MEDIDA ALCANÇA: a regra única de MeasuresReachingEnrollment (individual,
            // grupo só participantes, turma inteira), dentro da turma da medida.
            foreach ($enrollments as $enrollment) {
                if ((int) $enrollment->class_id === (int) $intervention->class_id
                    && MeasuresReachingEnrollment::reaches($intervention, (int) $enrollment->id)) {
                    $result[(int) $enrollment->student_id][$intervention->ulid] = $row;
                }
            }
        }

        if ($withConcretisation) {
            foreach ($result as $studentId => $rows) {
                // Por aluno: numa medida de grupo, nunca os objetivos de um colega.
                $goals = $this->goals->forMeasures($interventions->whereIn('ulid', array_keys($rows)), $viewer, $studentId);

                foreach ($goals as $ulid => $measureGoals) {
                    $result[$studentId][$ulid]['goals'] = $measureGoals;
                }
            }
        }

        return $this->merged(array_map('array_values', $result), $anchored);
    }

    /**
     * As medidas e adaptações a REVER dos alunos dados: a data de revisão chegou, ou a
     * vigência terminou sem revisão desde então (`Intervention::scopeNeedingReview`, a
     * regra única). Mesmo âmbito de `forStudents` (medidas de apoio e adaptações, a quem a
     * medida chega), e a mesma discrição: designação, nível e datas — nunca o motivo, a
     * descrição nem as notas de revisão.
     *
     * Cada linha diz se quem lê LECIONA a turma da medida (`teaches`) e qual é a turma
     * (`class_ulid`): só então a medida se pode rever, onde ela vive. Quem não leciona a
     * turma lê a informação e mais nada — rever é da turma.
     *
     * @param  array<int, int>  $studentIds
     * @return array<int, list<array<string, mixed>>> por id de aluno
     */
    public function needingReviewForStudents(array $studentIds, User $viewer, CarbonInterface $on): array
    {
        if ($studentIds === []) {
            return [];
        }

        $anchored = $this->anchoredForStudents($studentIds, $viewer, $on, needingReview: true);

        $enrollments = Enrollment::query()
            ->inSchool()
            ->whereIn('student_id', $studentIds)
            ->get(['id', 'student_id', 'class_id']);

        if ($enrollments->isEmpty()) {
            return $anchored;
        }

        $taught = SchoolClass::query()->inSchool()->taughtBy($viewer)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $interventions = $this->classMeasuresQuery($enrollments->pluck('class_id')->unique()->all(), $on, needingReview: true)
            ->with(['supportMeasures', 'participants', 'schoolClass.subject', 'schoolClass.academicYear'])
            ->orderBy('review_on')
            ->orderBy('id')
            ->get();

        $result = [];

        foreach ($interventions as $intervention) {
            $teaches = in_array((int) $intervention->class_id, $taught, true);
            $row = $this->row($intervention, $teaches) + [
                'teaches' => $teaches,
                'class_ulid' => $intervention->schoolClass->ulid,
                'review_on' => $intervention->review_on?->toDateString(),
                'validity_ended' => $intervention->validityEnded($on),
            ];

            foreach ($enrollments as $enrollment) {
                if ((int) $enrollment->class_id === (int) $intervention->class_id
                    && MeasuresReachingEnrollment::reaches($intervention, (int) $enrollment->id)) {
                    $result[(int) $enrollment->student_id][$intervention->ulid] = $row;
                }
            }
        }

        return $this->merged(array_map('array_values', $result), $anchored);
    }

    /**
     * AS MEDIDAS ANCORADAS NO ALUNO (E13, incremento F), lidas por quem o acompanha HOJE:
     * só dos alunos que o próprio acompanha, só as vivas (o acompanhamento a que estão
     * ancoradas continua em vigor) e, conforme o pedido, as ativas ou as que pedem
     * revisão. Com o pormenor (motivo e objetivo): quem acompanha hoje o aluno lê-o
     * (StudentReadingTable::ANCHORED_MEASURE_DETAIL). Um número constante de consultas.
     *
     * @param  array<int, int>  $studentIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function anchoredForStudents(array $studentIds, User $viewer, CarbonInterface $on, bool $needingReview = false, bool $withConcretisation = false): array
    {
        $accompanied = $this->accompaniedBy($viewer, $studentIds);

        if ($accompanied === []) {
            return [];
        }

        $query = $this->anchoredMeasuresQuery($accompanied, $on, $needingReview)
            ->orderBy($needingReview ? 'review_on' : 'started_on');

        $interventions = $query
            ->with(['supportMeasures', 'subjects:id,name', 'responsibles:id,name', 'student:id,ulid'])
            ->orderBy('id')
            ->get();

        $result = [];
        $goals = $withConcretisation ? $this->goals->forMeasures($interventions, $viewer) : [];

        foreach ($interventions as $intervention) {
            $row = $this->anchoredRow($intervention);

            if ($withConcretisation) {
                $row['curricular_adaptation'] = CurricularAdaptationContent::for($intervention);
                $row['goals'] = $goals[$intervention->ulid] ?? [];
            }

            if ($needingReview) {
                $row += [
                    'teaches' => false,
                    'class_ulid' => null,
                    // Direto à medida, na página das medidas do aluno no acompanhamento.
                    'manage_href' => route('accompaniment.students.measures.index', $intervention->student->ulid).'#medida-'.$intervention->ulid,
                    'review_on' => $intervention->review_on?->toDateString(),
                    'validity_ended' => $intervention->validityEnded($on),
                ];
            }

            $result[(int) $intervention->student_id][] = $row;
        }

        return $result;
    }

    /**
     * AS MEDIDAS, COMO MODELOS, QUE CHEGAM A CADA ALUNO — exatamente o âmbito de `forStudents`
     * (as ativas) ou de `needingReviewForStudents` (as que pedem revisão), pelas mesmas consultas
     * e pela mesma regra de alcance. Serve os filtros da lista «Alunos acompanhados»: o filtro
     * nunca encontra uma medida que a ficha do aluno não mostre, nem o contrário. Não devolve
     * texto nenhum; quem chama só olha para o nível e o código.
     *
     * @param  array<int, int>  $studentIds
     * @return array<int, list<Intervention>> por id de aluno
     */
    public function interventionsReaching(array $studentIds, User $viewer, CarbonInterface $on, bool $needingReview = false): array
    {
        if ($studentIds === []) {
            return [];
        }

        $result = [];

        $enrollments = Enrollment::query()
            ->inSchool()
            ->whereIn('student_id', $studentIds)
            ->get(['id', 'student_id', 'class_id']);

        if ($enrollments->isNotEmpty()) {
            $interventions = $this->classMeasuresQuery($enrollments->pluck('class_id')->unique()->all(), $on, $needingReview)
                ->with(['supportMeasures', 'participants'])
                ->get();

            foreach ($interventions as $intervention) {
                foreach ($enrollments as $enrollment) {
                    if ((int) $enrollment->class_id === (int) $intervention->class_id
                        && MeasuresReachingEnrollment::reaches($intervention, (int) $enrollment->id)) {
                        $result[(int) $enrollment->student_id][$intervention->ulid] = $intervention;
                    }
                }
            }
        }

        $accompanied = $this->accompaniedBy($viewer, $studentIds);

        if ($accompanied !== []) {
            foreach ($this->anchoredMeasuresQuery($accompanied, $on, $needingReview)->with('supportMeasures')->get() as $intervention) {
                $result[(int) $intervention->student_id][$intervention->ulid] = $intervention;
            }
        }

        return array_map('array_values', $result);
    }

    /**
     * As medidas registadas nas turmas dadas: as ATIVAS («Planeada» ou «Em curso», com a vigência
     * por terminar no dia dado — como AssessmentAdaptations) ou, com `$needingReview`, as que pedem
     * revisão (`Intervention::scopeNeedingReview`) entre as medidas de apoio e as adaptações.
     *
     * @param  array<int, mixed>  $classIds
     * @return Builder<Intervention>
     */
    private function classMeasuresQuery(array $classIds, CarbonInterface $on, bool $needingReview): Builder
    {
        $query = Intervention::query()->whereIn('class_id', $classIds);

        if ($needingReview) {
            return $query
                ->needingReview($on)
                ->where(fn (Builder $inner) => $inner
                    ->whereNotNull('support_measure_code')
                    ->orWhereNotNull('evaluation_adaptation_code')
                    ->orWhereHas('supportMeasures'));
        }

        return $query
            ->whereIn('status', [InterventionStatus::New->value, InterventionStatus::InProgress->value])
            ->where(fn (Builder $inner) => $inner
                ->whereNull('expected_end_on')
                ->orWhereDate('expected_end_on', '>=', $on));
    }

    /**
     * As medidas ancoradas nos alunos dados, só as vivas, e as ativas ou as que pedem revisão.
     *
     * @param  list<int>  $accompanied
     * @return Builder<Intervention>
     */
    private function anchoredMeasuresQuery(array $accompanied, CarbonInterface $on, bool $needingReview): Builder
    {
        $query = Intervention::query()->whereIn('student_id', $accompanied);
        StudentAnchoredMeasures::constrainLive($query);

        if ($needingReview) {
            $query->needingReview($on);
        } else {
            StudentAnchoredMeasures::constrainActive($query, $on);
        }

        return $query;
    }

    /**
     * Dos alunos dados, os que o próprio acompanha HOJE.
     *
     * @param  array<int, int>  $studentIds
     * @return list<int>
     */
    private function accompaniedBy(User $viewer, array $studentIds): array
    {
        return array_values(Accompaniment::query()
            ->current()
            ->forProfessional($viewer)
            ->whereIn('student_id', $studentIds)
            ->pluck('student_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all());
    }

    /**
     * @param  array<int, list<array<string, mixed>>>  $byClass
     * @param  array<int, list<array<string, mixed>>>  $anchored
     * @return array<int, list<array<string, mixed>>>
     */
    private function merged(array $byClass, array $anchored): array
    {
        foreach ($anchored as $studentId => $rows) {
            $byClass[$studentId] = [...($byClass[$studentId] ?? []), ...$rows];
        }

        return $byClass;
    }

    /**
     * @return array<string, mixed>
     */
    private function anchoredRow(Intervention $intervention): array
    {
        return [
            'ulid' => $intervention->ulid,
            'anchor' => 'accompaniment',
            'measures' => $this->designations($intervention),
            'adaptation' => $intervention->evaluation_adaptation_code?->label(),
            // «Grupo · designação · referência», na redação da data de início da medida.
            'references' => $this->references($intervention),
            'status' => $intervention->status->value,
            'status_label' => $intervention->status->label(),
            'started_on' => $intervention->started_on->toDateString(),
            'expected_end_on' => $intervention->expected_end_on?->toDateString(),
            'class_label' => null,
            'subject' => null,
            'academic_year' => null,
            'strategy' => PedagogicalText::meaningful($intervention->strategy_label),
            'class_guidance' => $intervention->class_guidance,
            'context' => $intervention->application_context,
            'subjects' => $intervention->subjects->pluck('name')->values()->all(),
            'responsibles' => $intervention->responsibles->pluck('name')->values()->all(),
            'detail' => [
                'motive' => $intervention->motive_label,
                'objective' => $intervention->objective,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Intervention $intervention, bool $teachesIt): array
    {
        $class = $intervention->schoolClass;

        $row = [
            'ulid' => $intervention->ulid,
            'anchor' => 'class',
            'measures' => $this->designations($intervention),
            'adaptation' => $intervention->evaluation_adaptation_code?->label(),
            // «Grupo · designação · referência», na redação da data de início da medida.
            'references' => $this->references($intervention),
            'status' => $intervention->status->value,
            'status_label' => $intervention->status->label(),
            'started_on' => $intervention->started_on->toDateString(),
            'expected_end_on' => $intervention->expected_end_on?->toDateString(),
            'class_ulid' => $class->ulid,
            'class_label' => $class->label,
            'subject' => $class->subject->name,
            'academic_year' => $class->academicYear->label,
        ];

        // O pormenor (porquê e para quê) é de quem leciona a turma da medida.
        if ($teachesIt) {
            $row['detail'] = [
                'motive' => $intervention->motive_label,
                'objective' => $intervention->objective,
            ];
        }

        return $row;
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function references(Intervention $intervention): array
    {
        return MeasureReferences::forIntervention($intervention, $this->frameworks->for($this->currentOrganization->get(), $intervention->started_on));
    }

    /**
     * @return list<array{level: string|null, label: string}>
     */
    private function designations(Intervention $intervention): array
    {
        // CADA MEDIDA LÊ-SE NA REDAÇÃO DA SUA DATA DE INÍCIO, nunca na de hoje, e o nível é o
        // que ficou ESTAMPADO com ela — como no Mapa de Medidas da turma.
        return MeasureDesignations::for($intervention, $this->frameworks->for($this->currentOrganization->get(), $intervention->started_on));
    }
}
