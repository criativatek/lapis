<?php

namespace App\Services\Interventions;

use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Accompaniment\MeasureGoalLinks;
use App\Support\Interventions\CurricularAdaptationContent;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Interventions\MeasureDesignations;
use App\Support\Interventions\MeasureReferences;
use App\Support\Interventions\PedagogicalText;
use App\Support\Interventions\StudentAnchoredMeasures;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * «MEDIDAS DO ACOMPANHAMENTO DO ALUNO», do lado da turma (E13, incremento F; D7).
 *
 * As medidas ancoradas no aluno que se aplicam a esta turma
 * (StudentAnchoredMeasures: vivas, ativas, disciplina da turma ou quem lê nomeado
 * responsável), lidas pelos professores da turma — observadores incluídos — SÓ
 * NAQUILO QUE LHES SERVE (StudentReadingTable::ANCHORED_MEASURES): designação,
 * nível, estado, datas, estratégia, contexto, disciplinas, responsáveis e adaptações
 * à avaliação. Nunca o motivo, a descrição, o objetivo, a frequência, o indicador
 * nem as revisões. Só leitura: escreve-as quem acompanha o aluno.
 *
 * UMA medida, muitos leitores: nada se copia para a turma. Um número constante de
 * consultas, qualquer que seja o tamanho da turma.
 */
class AnchoredMeasuresForClass
{
    /** @var array<string, InterventionLegalFramework> */
    private array $frameworkByDate = [];

    public function __construct(
        private readonly LegalFrameworkResolver $frameworks,
        private readonly MeasureGoalLinks $goals,
    ) {}

    /**
     * @return Collection<int, Intervention>
     */
    public function measures(SchoolClass $class, ?User $viewer = null, ?CarbonInterface $on = null): Collection
    {
        $class->loadMissing('organization');
        $today = $on ?? $class->organization->today();

        return StudentAnchoredMeasures::forClass($class, $today, $viewer)
            ->with(['supportMeasures', 'subjects:id,name', 'responsibles:id,name'])
            ->orderBy('started_on')
            ->orderBy('id')
            ->get();
    }

    /**
     * As linhas da página «Estratégias e Medidas» da turma.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(SchoolClass $class, User $viewer, ?int $onlyStudentId = null): array
    {
        $measures = $this->measures($class, $viewer);

        if ($onlyStudentId !== null) {
            $measures = $measures->filter(fn (Intervention $intervention): bool => (int) $intervention->student_id === $onlyStudentId)->values();
        }

        if ($measures->isEmpty()) {
            return [];
        }

        $enrollments = $this->enrollmentsOf($class, $measures);
        $goals = $this->goals->forMeasures($measures, $viewer);
        $rows = [];

        foreach ($measures as $intervention) {
            $enrollment = $enrollments->get((int) $intervention->student_id);

            if (! $enrollment instanceof Enrollment) {
                continue;
            }

            $rows[] = [
                'ulid' => $intervention->ulid,
                'student_name' => (string) ($enrollment->student->identity->display_name ?? __('(sem identidade)')),
                'class_number' => $enrollment->class_number,
                // «Adaptações necessárias em aula» — o que a turma lê primeiro.
                'class_guidance' => $intervention->class_guidance,
                'measures' => $this->designations($class, $intervention),
                'adaptation' => $intervention->evaluation_adaptation_code?->label(),
                'references' => MeasureReferences::forIntervention($intervention, $this->frameworkFor($class, $intervention)),
                'status' => $intervention->status->value,
                'status_label' => $intervention->status->label(),
                'started_on' => $intervention->started_on->toDateString(),
                'expected_end_on' => $intervention->expected_end_on?->toDateString(),
                // «Adaptação curricular»: o que serve a quem a implementa (CURRICULAR_ADAPTATION). Só
                // nestas linhas; o Mapa de Medidas não as usa.
                'curricular_adaptation' => CurricularAdaptationContent::for($intervention),
                // Os objetivos que a medida serve: numa turma, só os partilhados com ela.
                'goals' => $goals[$intervention->ulid] ?? [],
                'strategy' => PedagogicalText::meaningful($intervention->strategy_label),
                'context' => $intervention->application_context,
                'subjects' => $intervention->subjects->pluck('name')->values()->all(),
                'responsibles' => $intervention->responsibles->pluck('name')->values()->all(),
                'viewer_is_responsible' => $intervention->responsibles->contains(fn (User $user): bool => (int) $user->getKey() === (int) $viewer->getKey()),
            ];
        }

        return $rows;
    }

    /**
     * As inscrições ATIVAS na turma dos alunos destas medidas, por id de aluno. A
     * identidade só se decifra para quem aparece.
     *
     * @param  Collection<int, Intervention>  $measures
     * @return \Illuminate\Support\Collection<int, Enrollment>
     */
    public function enrollmentsOf(SchoolClass $class, Collection $measures): \Illuminate\Support\Collection
    {
        return $class->activeEnrollments()
            ->whereIn('student_id', $measures->pluck('student_id')->unique()->values()->all())
            ->with('student.identity')
            ->get()
            ->keyBy(fn (Enrollment $enrollment): int => (int) $enrollment->student_id);
    }

    /**
     * @return list<array{level: string|null, label: string}>
     */
    public function designations(SchoolClass $class, Intervention $intervention): array
    {
        return MeasureDesignations::for($intervention, $this->frameworkFor($class, $intervention));
    }

    public function frameworkFor(SchoolClass $class, Intervention $intervention): InterventionLegalFramework
    {
        $class->loadMissing('organization');
        $date = $intervention->started_on;

        return $this->frameworkByDate[$date->toDateString()] ??= $this->frameworks->for($class->organization, $date);
    }
}
