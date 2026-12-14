<?php

namespace App\Services\Interventions;

use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\EvaluationAdaptationCode;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\Intervention;
use App\Models\InterventionTargetType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\SupportMeasureCode;
use App\Support\Interventions\AdaptationValidity;
use App\Support\Interventions\CurricularAdaptationContent;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Interventions\MeasureReferences;
use App\Support\Interventions\MeasuresReachingEnrollment;
use App\Support\Interventions\StudentAnchoredMeasures;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
 * QUE ESTADOS CONTAM, E QUANDO: a regra única de AdaptationValidity — medidas
 * «Planeadas» ou «Em curso» (docs/reports-class-documents.md), já começadas à
 * data do elemento de avaliação e cuja vigência (`expected_end_on`) não tinha
 * terminado. Sem data (ou para o documento da turma) a referência é hoje e só
 * se exclui o que a vigência já terminou. O formulário, a grelha, a folha de
 * preparação, o Painel e a leitura «Desde o início desta medida» passam todos
 * por aqui.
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
 *
 * A ÚNICA EXCEÇÃO é «Como se avalia» (o bloco opcional de uma adaptação curricular):
 * só `forElement()` o lê, quando lho pedem, para os professores da turma, dentro da
 * aplicação. Nenhuma das outras leituras desta classe o devolve.
 *
 * @phpstan-type AdaptationEntry array{label: string, reference: string|null, curricular: bool, how: list<string>, sources: non-empty-list<array{id: int, ulid: string, code: string}>}
 * @phpstan-type AdaptationRow array{number: int|null, name: string, adaptations: list<string>, entries: list<AdaptationEntry>, enrollment_id: int, enrollment_ulid: string, student_id: int, student_ulid: string}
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
        $students = array_map(function (array $row): array {
            unset($row['entries'], $row['enrollment_ulid']);

            return $row;
        }, $this->rows($class, $byEnrollment, $elementDated ? $on : null));

        return [
            'count' => count($students),
            'students' => $students,
            'class_wide' => $this->sorted(array_map('strval', array_keys($classWide))),
        ];
    }

    /**
     * A LEITURA DE UM ELEMENTO DE AVALIAÇÃO, com a data dele: por aluno (como a do aviso) e
     * AGRUPADA POR ADAPTAÇÃO, que é como se prepara uma prova — «Leitura de enunciados: n.º 4,
     * n.º 17». As do processo de avaliação primeiro, as adaptações curriculares depois. Uma
     * adaptação da turma inteira aparece uma vez (`class_wide`), nunca em cada aluno.
     *
     * @param  bool  $withHow  levar também «Como se avalia» das adaptações curriculares
     * @return array{count: int, students: list<AdaptationRow>, class_wide: list<string>, by_adaptation: list<array{label: string, reference: string|null, curricular: bool, class_wide: bool, how: list<string>, students: list<array{number: int|null, name: string, how: list<string>}>}>}
     */
    public function forElement(SchoolClass $class, CarbonInterface $on, bool $withHow = false): array
    {
        [$byEnrollment, $classWide] = $this->collect($class, $on, false, true, withHow: $withHow);
        $rows = $this->rows($class, $byEnrollment, $on);
        $entries = $classWide;
        $students = [];

        foreach ($rows as $row) {
            foreach ($row['entries'] as $entry) {
                $key = MeasureReferences::text($entry);
                $entries[$key] ??= $entry;
                $students[$key][] = ['number' => $row['number'], 'name' => $row['name'], 'how' => $entry['how']];
            }
        }

        $sorted = array_map(fn (string $key): array => [
            'label' => $entries[$key]['label'],
            'reference' => $entries[$key]['reference'],
            'curricular' => $entries[$key]['curricular'],
            'class_wide' => isset($classWide[$key]),
            'how' => $classWide[$key]['how'] ?? [],
            'students' => $students[$key] ?? [],
        ], $this->sorted(array_map('strval', array_keys($entries))));

        return [
            'count' => count($rows),
            'students' => $rows,
            'class_wide' => $this->sorted(array_map('strval', array_keys($classWide))),
            'by_adaptation' => [
                ...array_values(array_filter($sorted, fn (array $group): bool => ! $group['curricular'])),
                ...array_values(array_filter($sorted, fn (array $group): bool => $group['curricular'])),
            ],
        ];
    }

    /**
     * QUANTOS ALUNOS têm adaptações em cada um destes elementos, pela mesma regra de
     * `forElement` — UMA consulta para todos (o Painel tem um orçamento de consultas), e
     * nenhuma quando não há elementos. Cada elemento é um ramo da mesma consulta, com a
     * turma e a data dele; nada se decifra e nenhum nome sai daqui.
     *
     * @param  Collection<int, Instrument>  $elements  com `schoolClass` carregada
     * @return array<int, array{students: int, class_wide: bool}> por id do elemento; só os que têm algo
     */
    public function countsForElements(Collection $elements): array
    {
        $query = null;

        foreach ($elements as $element) {
            $class = $element->schoolClass;
            $on = $element->applied_on;

            $students = $this->rosterOn($class, $on)->reorder()->selectRaw('count(*)')
                ->where(fn (Builder $any) => $any
                    ->whereExists($this->classAdaptations($class, $on)->tap(MeasuresReachingEnrollment::constrainToOuterEnrollment(...)))
                    ->orWhereExists($this->constrainToAdaptations(StudentAnchoredMeasures::forClass($class, $on))
                        ->tap(fn (Builder $anchored) => AdaptationValidity::constrain($anchored, $on))
                        ->whereColumn('interventions.student_id', 'enrollments.student_id')));
            $classWide = $this->classAdaptations($class, $on)
                ->where('target_type', InterventionTargetType::SchoolClass->value)
                ->selectRaw('count(*)');

            $branch = DB::query()
                ->selectRaw('? as element_id', [$element->getKey()])
                ->selectSub($students, 'students')
                ->selectSub($classWide, 'class_wide');
            $query = $query === null ? $branch : $query->unionAll($branch);
        }

        if ($query === null) {
            return [];
        }

        $counts = [];

        foreach ($query->get() as $row) {
            if ((int) $row->students > 0 || (int) $row->class_wide > 0) {
                $counts[(int) $row->element_id] = ['students' => (int) $row->students, 'class_wide' => (int) $row->class_wide > 0];
            }
        }

        return $counts;
    }

    /**
     * Os elementos de avaliação da turma, até hoje, em que ESTA medida esteve em vigor — a
     * mesma pergunta, feita do lado da medida. Os rascunhos e os anulados ficam de fora.
     *
     * Uma medida ancorada no aluno só conta para os elementos das turmas a que se aplica
     * (StudentAnchoredMeasures) e enquanto o acompanhamento dela estava em vigor.
     *
     * @return Collection<int, Instrument>
     */
    public function elementsUnder(Intervention $intervention, SchoolClass $class, CarbonInterface $today): Collection
    {
        if (! $this->isAdaptation($intervention)) {
            return new Collection;
        }

        if ($intervention->isStudentAnchored()) {
            $query = Intervention::query()->whereKey($intervention->getKey());
            StudentAnchoredMeasures::constrainApplicableToClass($query, $class);

            if (! $query->exists()) {
                return new Collection;
            }
        } elseif ((int) $intervention->class_id !== (int) $class->getKey()) {
            return new Collection;
        }

        return $class->instruments()
            ->whereDate('applied_on', '>=', $intervention->started_on->toDateString())
            ->whereDate('applied_on', '<=', $today->toDateString())
            ->whereNotIn('status', [InstrumentStatus::Draft->value, InstrumentStatus::Cancelled->value])
            ->orderByDesc('applied_on')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Instrument $element): bool => AdaptationValidity::holds($intervention, $element->applied_on)
                && (! $intervention->isStudentAnchored() || $intervention->accompaniment?->isCurrent($element->applied_on) === true))
            ->values();
    }

    /**
     * A medida é uma adaptação — ao processo de avaliação ou curricular? Exige
     * `supportMeasures` carregado para não haver uma consulta por medida.
     */
    public function isAdaptation(Intervention $intervention): bool
    {
        return $intervention->evaluation_adaptation_code !== null
            || in_array($intervention->support_measure_code, self::ADAPTATION_MEASURES, true)
            || $intervention->supportMeasures->contains(fn ($measure): bool => in_array($measure->support_measure_code, self::ADAPTATION_MEASURES, true));
    }

    /**
     * Quem está na turma hoje — uma adaptação de quem já saiu não é um aviso para quem
     * corrige agora — e, com a data de um elemento, já estava inscrito nesse dia: a quem
     * entrou depois o elemento não se aplica (§11.4 da avaliação).
     *
     * @return Builder<Enrollment>
     */
    protected function rosterOn(SchoolClass $class, ?CarbonInterface $on): Builder
    {
        return $class->activeEnrollments()->inClassOrder()->getQuery()
            ->when($on !== null, fn (Builder $query) => $query->whereDate('enrollments.enrolled_on', '<=', $on?->toDateString()));
    }

    /**
     * @param  array<int, array<string, AdaptationEntry>>  $byEnrollment
     * @return list<AdaptationRow>
     */
    protected function rows(SchoolClass $class, array $byEnrollment, ?CarbonInterface $on): array
    {
        if ($byEnrollment === []) {
            return [];
        }

        $roster = $this->rosterOn($class, $on)->get()
            ->filter(fn (Enrollment $enrollment): bool => isset($byEnrollment[$enrollment->id]))
            ->values();

        // A identidade só se decifra para quem aparece.
        $roster->load('student.identity');

        $students = [];

        foreach ($roster as $enrollment) {
            $entries = $byEnrollment[$enrollment->id];
            $designations = $this->sorted(array_map('strval', array_keys($entries)));
            $students[] = [
                'number' => $enrollment->class_number,
                'name' => (string) ($enrollment->student->identity->display_name ?? __('(sem identidade)')),
                'adaptations' => $designations,
                'entries' => array_map(fn (string $designation): array => $entries[$designation], $designations),
                'enrollment_id' => (int) $enrollment->id,
                'enrollment_ulid' => $enrollment->ulid,
                'student_id' => (int) $enrollment->student_id,
                'student_ulid' => (string) $enrollment->student->ulid,
            ];
        }

        return $students;
    }

    /**
     * As medidas da turma que são adaptações em vigor na data de referência.
     *
     * @return Builder<Intervention>
     */
    protected function classAdaptations(SchoolClass $class, CarbonInterface $reference, bool $started = true): Builder
    {
        $query = Intervention::query()->forClass($class->getKey());
        AdaptationValidity::constrain($query, $reference, $started);

        return $this->constrainToAdaptations($query);
    }

    /**
     * @param  Builder<Intervention>  $query
     * @return Builder<Intervention>
     */
    protected function constrainToAdaptations(Builder $query): Builder
    {
        return $query->where(fn (Builder $adaptation) => $adaptation
            ->whereNotNull('evaluation_adaptation_code')
            ->orWhereIn('support_measure_code', $this->adaptationMeasureValues())
            ->orWhereHas('supportMeasures', fn ($measures) => $measures
                ->whereIn('support_measure_code', $this->adaptationMeasureValues())));
    }

    /**
     * O cálculo único: as designações por inscrição e as da turma inteira, pela chave
     * «designação · referência».
     *
     * @return array{0: array<int, array<string, AdaptationEntry>>, 1: array<string, AdaptationEntry>}
     */
    protected function collect(SchoolClass $class, ?CarbonInterface $on, bool $respectReportFlag, bool $elementDated, bool $withAnchored = true, bool $withHow = false): array
    {
        $reference = ($on ?? Carbon::now())->copy()->startOfDay();
        $class->loadMissing('organization');

        $interventions = $this->classAdaptations($class, $reference, $elementDated)
            ->when($respectReportFlag, fn ($query) => $query->where('available_for_reports', true))
            ->with(['participants:enrollments.id', 'supportMeasures'])
            ->get();

        // AS ADAPTAÇÕES LIGADAS AO ALUNO NUM ACOMPANHAMENTO (E13, incremento F): a mesma
        // regra (estado, vigência, data do elemento) e só as que se aplicam a esta
        // turma. Só no aviso dentro da aplicação: o documento impresso
        // (`respectReportFlag`) leva só as medidas da turma, como os relatórios.
        $anchored = $respectReportFlag || ! $withAnchored ? [] : $this->anchoredAdaptations($class, $reference, $elementDated, $withHow);

        if ($interventions->isEmpty() && $anchored === []) {
            return [[], []];
        }

        $classWide = [];
        $byEnrollment = $anchored;

        foreach ($interventions as $intervention) {
            $entries = $this->entries($this->frameworkFor($class, $intervention), $intervention, $withHow);

            if ($intervention->target_type === InterventionTargetType::SchoolClass) {
                $classWide = $this->merge($classWide, $entries);

                continue;
            }

            foreach (MeasuresReachingEnrollment::participantIds($intervention) as $enrollmentId) {
                $byEnrollment[$enrollmentId] = $this->merge($byEnrollment[$enrollmentId] ?? [], $entries);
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

        return $this->sorted([...array_map('strval', array_keys(($byEnrollment[(int) $enrollment->getKey()] ?? []) + $classWide))]);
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

            foreach ($this->sorted([...array_map('strval', array_keys(($byEnrollment[(int) $enrollment->getKey()] ?? []) + $classWide))]) as $designation) {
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
     * @return array<int, array<string, AdaptationEntry>>
     */
    protected function anchoredAdaptations(SchoolClass $class, CarbonInterface $reference, bool $elementDated, bool $withHow = false): array
    {
        $measures = $this->anchored->measures($class, on: $reference)
            ->filter(fn (Intervention $intervention): bool => AdaptationValidity::holds($intervention, $reference, $elementDated));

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

            $byEnrollment[(int) $enrollmentId] = $this->merge(
                $byEnrollment[(int) $enrollmentId] ?? [],
                $this->entries($this->frameworkFor($class, $intervention), $intervention, $withHow),
            );
        }

        return $byEnrollment;
    }

    /**
     * Duas medidas com a mesma designação são UMA linha; os «Como se avalia» de ambas ficam.
     *
     * @param  array<string, AdaptationEntry>  $into
     * @param  list<AdaptationEntry>  $entries
     * @return array<string, AdaptationEntry>
     */
    protected function merge(array $into, array $entries): array
    {
        foreach ($entries as $entry) {
            $key = MeasureReferences::text($entry);
            $entry['how'] = array_values(array_unique([...($into[$key]['how'] ?? []), ...$entry['how']]));
            $entry['sources'] = [...($into[$key]['sources'] ?? []), ...$entry['sources']];
            $into[$key] = $entry;
        }

        return $into;
    }

    /**
     * @return list<string>
     */
    protected function labelsUnder(InterventionLegalFramework $framework, Intervention $intervention): array
    {
        return array_values(array_unique(array_map(MeasureReferences::text(...), $this->entries($framework, $intervention))));
    }

    /**
     * As designações do catálogo desta medida com a referência legal, na redação da data de
     * início da própria medida (uma de 2026 lê-se como em 2026): o professor que corrige a
     * prova reconhece a alínea do RTP. Nunca texto do professor, salvo «Como se avalia»
     * quando pedido, e só numa adaptação curricular.
     *
     * @return list<AdaptationEntry>
     */
    protected function entries(InterventionLegalFramework $framework, Intervention $intervention, bool $withHow = false): array
    {
        $entries = [];

        if ($intervention->evaluation_adaptation_code !== null) {
            $row = MeasureReferences::forAdaptation($framework, $intervention->evaluation_adaptation_code);
            $entries[] = ['label' => $row['label'], 'reference' => $row['reference'], 'curricular' => false, 'how' => [], 'sources' => [$this->source($intervention, $intervention->evaluation_adaptation_code)]];
        }

        $codes = $intervention->supportMeasures->pluck('support_measure_code')->all();

        if ($intervention->support_measure_code !== null) {
            $codes[] = $intervention->support_measure_code;
        }

        $assessment = $withHow ? CurricularAdaptationContent::assessmentFor($intervention) : null;

        foreach (array_unique($codes, SORT_REGULAR) as $code) {
            if (in_array($code, self::ADAPTATION_MEASURES, true)) {
                $row = MeasureReferences::forMeasure($framework, $code);
                $entries[] = ['label' => $row['label'], 'reference' => $row['reference'], 'curricular' => true, 'how' => $assessment === null ? [] : [$assessment], 'sources' => [$this->source($intervention, $code)]];
            }
        }

        return $entries;
    }

    /**
     * De que medida e de que código do catálogo vem uma linha: a identidade de uma adaptação
     * para lhe registar uma exceção.
     *
     * @return array{id: int, ulid: string, code: string}
     */
    protected function source(Intervention $intervention, EvaluationAdaptationCode|SupportMeasureCode $code): array
    {
        return ['id' => (int) $intervention->getKey(), 'ulid' => $intervention->ulid, 'code' => $code->value];
    }

    /**
     * A designação de um código de adaptação, na redação dada.
     */
    public function labelOf(InterventionLegalFramework $framework, string $code): string
    {
        $adaptation = EvaluationAdaptationCode::tryFrom($code);

        return $adaptation !== null ? $framework->adaptationLabel($adaptation) : $framework->measureLabel(SupportMeasureCode::from($code));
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
