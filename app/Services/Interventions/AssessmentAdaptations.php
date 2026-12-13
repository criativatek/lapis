<?php

namespace App\Services\Interventions;

use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Intervention;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\SupportMeasureCode;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Interventions\MeasureReferences;
use App\Support\Interventions\MeasuresReachingEnrollment;
use App\Support\Interventions\StudentAnchoredMeasures;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Que alunos de uma turma têm adaptações ao processo de avaliação — uma LEITURA
 * DERIVADA das medidas que já existem, sem tabela nova nem matriz (EE07).
 *
 * O QUE CONTA COMO ADAPTAÇÃO. Uma medida com `evaluation_adaptation_code`
 * decidido (a família «adaptação à avaliação», que o enquadramento grava ao
 * registar) ou cujo código legal é uma adaptação curricular. Nada se deduz do
 * texto livre.
 *
 * QUE ESTADOS CONTAM: «Planeada» e «Em curso». Todos os caminhos de criação
 * começam em «Planeada», pelo que filtrar só «Em curso» esconderia quase tudo
 * (docs/reports-class-documents.md). Concluídas, suspensas e canceladas ficam
 * de fora: já não se aplicam.
 *
 * QUANDO: com a data do elemento de avaliação, conta a medida que já tinha
 * começado nessa data e cuja vigência (`expected_end_on`) não tinha terminado.
 * Sem data (ou para o documento da turma) a referência é hoje e só se exclui o
 * que a vigência já terminou.
 *
 * QUEM A MEDIDA ALCANÇA: a regra única de MeasuresReachingEnrollment —
 * individual, grupo (só participantes) ou turma. Uma adaptação da turma inteira
 * não é repetida em cada aluno: vem à parte, em `class_wide`, e não entra na
 * contagem de alunos.
 *
 * PRIVACIDADE. Só a DESIGNAÇÃO do catálogo (nunca motivo, objetivo, descrição,
 * notas de revisão nem texto escrito pelo professor). Nunca vai para páginas
 * públicas, exportações que saem da turma nem contextos de IA. Um número
 * constante de consultas, qualquer que seja o tamanho da turma.
 */
class AssessmentAdaptations
{
    /** @var array<string, InterventionLegalFramework> */
    private array $frameworkByDate = [];

    public function __construct(
        private readonly LegalFrameworkResolver $frameworks,
        private readonly AnchoredMeasuresForClass $anchored,
    ) {}

    /**
     * Códigos legais que são, eles próprios, uma adaptação.
     *
     * @var list<SupportMeasureCode>
     */
    public const ADAPTATION_MEASURES = [
        SupportMeasureCode::NonSignificantCurricularAdaptation,
        SupportMeasureCode::SignificantCurricularAdaptation,
    ];

    /**
     * @param  bool  $respectReportFlag  verdadeiro no documento impresso: uma medida que o
     *                                   professor marcou como não disponível para relatórios não sai
     *                                   da aplicação nesse documento (como no Mapa de Medidas)
     * @param  bool  $elementDated  a data é a do elemento de avaliação (conta também o início)
     * @return array{count: int, students: list<array{number: int|null, name: string, adaptations: list<string>}>, class_wide: list<string>}
     */
    public function forClass(
        SchoolClass $class,
        ?CarbonInterface $on = null,
        bool $respectReportFlag = false,
        bool $elementDated = false,
    ): array {
        $detailed = $this->forClassWithEnrollments($class, $on, $respectReportFlag, $elementDated);

        return [
            'count' => $detailed['count'],
            'students' => array_map(fn (array $row): array => [
                'number' => $row['number'],
                'name' => $row['name'],
                'adaptations' => $row['adaptations'],
            ], $detailed['students']),
            'class_wide' => $detailed['class_wide'],
        ];
    }

    /**
     * A mesma leitura de `forClass`, com a inscrição e o aluno de cada linha — para quem,
     * NO SERVIDOR, precisa de decidir algo por aluno (a sugestão de pedido de colaboração
     * no elemento de avaliação, §10.23). Estas chaves internas nunca vão para a página:
     * quem as usa escolhe o que serve.
     *
     * @return array{count: int, students: list<array{number: int|null, name: string, adaptations: list<string>, enrollment_id: int, student_id: int, student_ulid: string}>, class_wide: list<string>}
     */
    public function forClassWithEnrollments(
        SchoolClass $class,
        ?CarbonInterface $on = null,
        bool $respectReportFlag = false,
        bool $elementDated = false,
    ): array {
        [$byEnrollment, $classWide] = $this->collect($class, $on, $respectReportFlag, $elementDated);

        if ($byEnrollment === [] && $classWide === []) {
            return ['count' => 0, 'students' => [], 'class_wide' => []];
        }

        // Quem está na turma hoje: uma adaptação de quem já saiu não é um
        // aviso para quem corrige agora.
        $roster = $class->activeEnrollments()->inClassOrder()->get()
            ->filter(fn (Enrollment $enrollment): bool => isset($byEnrollment[$enrollment->id]))
            ->values();

        // A identidade só se decifra para quem aparece.
        $roster->load('student.identity');

        $students = [];

        foreach ($roster as $enrollment) {
            $students[] = [
                'number' => $enrollment->class_number,
                'name' => (string) ($enrollment->student->identity->display_name ?? __('(sem identidade)')),
                'adaptations' => $this->sorted(array_map('strval', array_keys($byEnrollment[$enrollment->id]))),
                'enrollment_id' => (int) $enrollment->id,
                'student_id' => (int) $enrollment->student_id,
                'student_ulid' => (string) $enrollment->student->ulid,
            ];
        }

        return [
            'count' => count($students),
            'students' => $students,
            'class_wide' => $this->sorted($classWide),
        ];
    }

    /**
     * O cálculo único: as designações por inscrição e as da turma inteira.
     *
     * @return array{0: array<int, array<string, true>>, 1: list<string>}
     */
    protected function collect(SchoolClass $class, ?CarbonInterface $on, bool $respectReportFlag, bool $elementDated, bool $withAnchored = true): array
    {
        $reference = ($on ?? Carbon::now())->copy()->startOfDay();
        $class->loadMissing('organization');

        $interventions = Intervention::query()
            ->forClass($class->getKey())
            ->whereIn('status', [InterventionStatus::New->value, InterventionStatus::InProgress->value])
            ->when($respectReportFlag, fn ($query) => $query->where('available_for_reports', true))
            ->when($elementDated, fn ($query) => $query->whereDate('started_on', '<=', $reference))
            ->where(fn ($query) => $query
                ->whereNull('expected_end_on')
                ->orWhereDate('expected_end_on', '>=', $reference))
            ->where(fn ($query) => $query
                ->whereNotNull('evaluation_adaptation_code')
                ->orWhereIn('support_measure_code', $this->adaptationMeasureValues())
                ->orWhereHas('supportMeasures', fn ($measures) => $measures
                    ->whereIn('support_measure_code', $this->adaptationMeasureValues())))
            ->with(['participants:enrollments.id', 'supportMeasures'])
            ->get();

        // AS ADAPTAÇÕES LIGADAS AO ALUNO NUM ACOMPANHAMENTO (E13, incremento F): a mesma
        // regra (estado, vigência, data do elemento) e só as que se aplicam a esta
        // turma. Só no aviso dentro da aplicação: o documento impresso
        // (`respectReportFlag`) leva só as medidas da turma, como os relatórios.
        $anchored = $respectReportFlag || ! $withAnchored ? [] : $this->anchoredAdaptations($class, $reference, $elementDated);

        if ($interventions->isEmpty() && $anchored === []) {
            return [[], []];
        }

        $classWide = [];
        $byEnrollment = $anchored;

        foreach ($interventions as $intervention) {
            $designations = $this->designations($class, $intervention);

            if ($designations === []) {
                continue;
            }

            if ($intervention->target_type === InterventionTargetType::SchoolClass) {
                array_push($classWide, ...$designations);

                continue;
            }

            foreach (MeasuresReachingEnrollment::participantIds($intervention) as $enrollmentId) {
                foreach ($designations as $designation) {
                    $byEnrollment[$enrollmentId][$designation] = true;
                }
            }
        }

        return [$byEnrollment, $classWide];
    }

    /**
     * As adaptações à avaliação de UM aluno nesta turma — as da turma (individual,
     * grupo, turma inteira) e as ligadas ao aluno no acompanhamento que se aplicam a
     * ela (E13, incremento F) —, só as designações. A «consulta rápida» da Evolução do
     * aluno lê daqui, a mesma fonte do aviso.
     *
     * @return list<string>
     */
    public function forEnrollment(SchoolClass $class, Enrollment $enrollment, ?CarbonInterface $on = null): array
    {
        [$byEnrollment, $classWide] = $this->collect($class, $on, false, false);

        return $this->sorted([...array_map('strval', array_keys($byEnrollment[(int) $enrollment->getKey()] ?? [])), ...$classWide]);
    }

    /**
     * O MAPA DE ADAPTAÇÕES AO PROCESSO DE AVALIAÇÃO de um aluno, para quem o acompanha
     * hoje (página do aluno no acompanhamento): por cada turma em que está inscrito, as
     * adaptações das medidas da turma (a mesma recolha do aviso, sem as do
     * acompanhamento) e, à parte, as ligadas ao aluno no acompanhamento, com o âmbito
     * (disciplinas, contexto) e a vigência. Só designações — nunca motivo nem notas.
     * Uma consulta por turma do aluno, mais duas.
     *
     * @return list<array{designation: string, scope: string, anchor: string, started_on: string|null, expected_end_on: string|null}>
     */
    public function forStudent(Student $student, ?CarbonInterface $on = null): array
    {
        $rows = [];
        $enrollments = $student->enrollments()
            ->where('status', EnrollmentStatus::Active)
            ->with(['schoolClass.subject', 'schoolClass.organization'])
            ->get();

        foreach ($enrollments as $enrollment) {
            $class = $enrollment->schoolClass;
            [$byEnrollment, $classWide] = $this->collect($class, $on, false, false, withAnchored: false);

            foreach ($this->sorted([...array_map('strval', array_keys($byEnrollment[(int) $enrollment->getKey()] ?? [])), ...$classWide]) as $designation) {
                $rows[] = ['designation' => $designation, 'scope' => $class->label.' · '.$class->subject->name, 'anchor' => 'class', 'started_on' => null, 'expected_end_on' => null];
            }
        }

        $query = Intervention::query()->where('student_id', $student->getKey());
        $today = ($on ?? Carbon::now())->copy()->startOfDay();
        StudentAnchoredMeasures::constrainLive($query);
        StudentAnchoredMeasures::constrainActive($query, $today);
        $anchored = $query->with(['supportMeasures', 'subjects:id,name'])->orderBy('started_on')->orderBy('id')->get();
        $student->loadMissing('organization');

        foreach ($anchored as $intervention) {
            $framework = $this->frameworkByDate[$intervention->started_on->toDateString()] ??= $this->frameworks->for($student->organization, $intervention->started_on);
            $scope = $intervention->subjects->isEmpty() ? (string) __('Todas as disciplinas') : $intervention->subjects->pluck('name')->implode(', ');

            if ($intervention->application_context !== null) {
                $scope .= ' · '.$intervention->application_context;
            }

            foreach ($this->labelsUnder($framework, $intervention) as $designation) {
                $rows[] = [
                    'designation' => $designation,
                    'scope' => $scope,
                    'anchor' => 'accompaniment',
                    'started_on' => $intervention->started_on->toDateString(),
                    'expected_end_on' => $intervention->expected_end_on?->toDateString(),
                ];
            }
        }

        return $rows;
    }

    /**
     * As adaptações das medidas ancoradas no aluno que se aplicam a esta turma, por id
     * de inscrição ATIVA na turma. Duas consultas, qualquer que seja o tamanho da turma.
     *
     * @return array<int, array<string, true>>
     */
    protected function anchoredAdaptations(SchoolClass $class, CarbonInterface $reference, bool $elementDated): array
    {
        $measures = $this->anchored->measures($class, on: $reference)
            ->filter(fn (Intervention $intervention): bool => ! $elementDated || ! $intervention->started_on->isAfter($reference));

        if ($measures->isEmpty()) {
            return [];
        }

        $enrollments = $class->activeEnrollments()
            ->whereIn('student_id', $measures->pluck('student_id')->unique()->values()->all())
            ->pluck('id', 'student_id');
        $byEnrollment = [];

        foreach ($measures as $intervention) {
            $enrollmentId = $enrollments->get((int) $intervention->student_id);

            if ($enrollmentId === null) {
                continue;
            }

            foreach ($this->designations($class, $intervention) as $designation) {
                $byEnrollment[(int) $enrollmentId][$designation] = true;
            }
        }

        return $byEnrollment;
    }

    /**
     * As designações do catálogo desta medida, nunca texto do professor.
     *
     * @return list<string>
     */
    protected function designations(SchoolClass $class, Intervention $intervention): array
    {
        return $this->labelsUnder($this->frameworkFor($class, $intervention), $intervention);
    }

    /**
     * @return list<string>
     */
    protected function labelsUnder(InterventionLegalFramework $framework, Intervention $intervention): array
    {
        $labels = [];

        // «Designação · referência» (MeasureReferences), na redação da data de início
        // da própria medida: o professor que corrige a prova reconhece a alínea do RTP.
        if ($intervention->evaluation_adaptation_code !== null) {
            $labels[] = MeasureReferences::text(MeasureReferences::forAdaptation($framework, $intervention->evaluation_adaptation_code));
        }

        $codes = $intervention->supportMeasures->pluck('support_measure_code')->all();

        if ($intervention->support_measure_code !== null) {
            $codes[] = $intervention->support_measure_code;
        }

        foreach ($codes as $code) {
            if (in_array($code, self::ADAPTATION_MEASURES, true)) {
                // Na redação da lei da data de início da própria medida: uma
                // medida de 2026 lê-se como em 2026, uma de 2027 como em 2027.
                $labels[] = MeasureReferences::text(MeasureReferences::forMeasure($framework, $code));
            }
        }

        return array_values(array_unique($labels));
    }

    protected function frameworkFor(SchoolClass $class, Intervention $intervention): InterventionLegalFramework
    {
        $date = $intervention->started_on;

        return $this->frameworkByDate[$date->toDateString()] ??= $this->frameworks->for($class->organization, $date);
    }

    /**
     * @param  list<string>  $labels
     * @return list<string>
     */
    protected function sorted(array $labels): array
    {
        $labels = array_values(array_unique($labels));
        usort($labels, fn (string $left, string $right): int => strcmp(Str::ascii(mb_strtolower($left)), Str::ascii(mb_strtolower($right))));

        return $labels;
    }

    /**
     * @return list<string>
     */
    protected function adaptationMeasureValues(): array
    {
        return array_map(fn (SupportMeasureCode $code): string => $code->value, self::ADAPTATION_MEASURES);
    }
}
