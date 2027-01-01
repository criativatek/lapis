<?php

namespace App\Actions\InternalDemo;

use App\Actions\Interventions\CreateIntervention;
use App\Actions\SubjectParticipation\MarkNotAttendingSubject;
use App\Domain\Assessment\ElementEligibility;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\ClassCharacterisation;
use App\Models\ClassificationScope;
use App\Models\DescriptorDimension;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\EnrollmentCharacterisation;
use App\Models\EvaluationSheetExport;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionOrigin;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\LegalMappingSource;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportLibraryEntry;
use App\Models\ReportType;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\StudentIdentity;
use App\Models\Subject;
use App\Models\SubjectParticipation;
use App\Models\SubjectParticipationReason;
use App\Models\SupportMeasureCode;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\CurrentPeriod;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\RecordScores;
use App\Services\Audit\AuditLog;
use App\Services\Characterisation\RecordCharacterisation;
use App\Services\ClassService;
use App\Services\Reporting\CreateReport;
use App\Services\StudentEnrollmentService;
use App\Support\Interventions\InterventionAuditProperties;
use App\Support\Interventions\LegalFrameworkResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * O cenário pedagógico ALARGADO da conta de demonstração interna: o que se junta à «7.º A»
 * (`ProvisionInternalDemoAccount`), que fica exatamente como era — o guião de ensaio da IA depende
 * dela, do seu relatório em rascunho e do aluno n.º 1.
 *
 * SÓ DADOS FICTÍCIOS. Todos os alunos são «Fictícia N»/«Fictício N», com N a continuar a numeração
 * da organização; nenhum n.º de processo, data de nascimento ou fotografia. Os textos
 * (caracterizações, descritores) são genéricos e inventados.
 *
 * SEMPRE PELOS CAMINHOS DA APLICAÇÃO: `ClassService`, `ProfileBuilder` + `ActivateProfileVersion`,
 * `StudentEnrollmentService`, `InstrumentBuilder`, `RecordScores`, `MarkNotAttendingSubject`,
 * `RecordCharacterisation`, `CreateIntervention`, `CreateReport` — o que um professor faria nos
 * ecrãs, com as mesmas regras e o mesmo rasto. Nunca inserções cruas em tabelas de domínio.
 *
 * O QUE MOSTRA:
 *  - três níveis de ensino: 2.º ciclo (Matemática, 5.º B), 3.º ciclo (Português, 7.º A e 7.º B) e
 *    secundário (Biologia e Geologia, 10.º A, escala de 0 a 20), com perfis e ponderações diferentes;
 *  - testes, fichas, questões-aula, trabalhos, uma grelha de observação com descritores por
 *    critério, um relatório laboratorial e um diagnóstico (que nunca conta para a classificação);
 *  - alunos com desempenhos diferentes, faltas (nunca zero), uma falta justificada, um item «não
 *    aplicável», entradas tardias (sem zeros nos elementos de antes) e itens por avaliar;
 *  - uma turma pequena com menos de cinco alunos, um dos quais em PLNM (disciplina alternativa);
 *  - uma turma de apoio com alunos que já existem noutra turma (a IA não lhe responde);
 *  - caracterizações da turma e de alunos, medidas de suporte (DL 54/2018) e descritores pessoais;
 *  - relatórios em rascunho: um por turma escolar e um de aluno.
 *
 * IDEMPOTENTE, como o resto: cada passo procura o que já existe e só cria o que falta. Noutro
 * período, cada turma ganha o elemento do período em curso; noutro ano letivo, o cenário desse ano.
 * As datas nunca ficam no futuro (`scenarioDate`).
 *
 * Chamado só dentro do `runFor` da organização de demonstração.
 *
 * @phpstan-type ItemSpec array{code: string, label: string, points: int, domains: array<string, int>, note?: string}
 * @phpstan-type MarkSpec array<int, array<int|string, int|float|string>|string>
 * @phpstan-type InstrumentSpec array{title: string, type: string, purpose: string, counts: bool, period: string, offset: int, total: int, items: list<ItemSpec>, marks: MarkSpec}
 * @phpstan-type ProfileSpec array{name: string, scale: string, grade_levels: list<string>, domains: list<array{name: string, weight: string}>}
 * @phpstan-type ClassSpec array{label: string, grade_level: string, subject_code: string, subject_name: string, profile: ProfileSpec|null, roster: int, late: array<int, int>, instruments: list<InstrumentSpec>}
 */
class InternalDemoScenario
{
    public const MATH_CLASS = '5.º B';

    public const BIOLOGY_CLASS = '10.º A';

    public const SMALL_CLASS = '7.º B';

    public const SUPPORT_CLASS = 'Apoio a Matemática – 5.º';

    public const STUDENT_REPORT_TITLE = 'Relatório do aluno (demonstração)';

    /** A posição, na turma pequena, do aluno que frequenta PLNM em vez de Português. */
    public const PLNM_POSITION = 4;

    public const PLNM_DETAIL = 'PLNM – Português Língua Não Materna';

    /** Os alunos do 5.º B que também frequentam o apoio (n.º na turma de origem). */
    public const SUPPORT_POSITIONS = [5, 6, 3];

    /** O aluno do 5.º B com relatório individual em rascunho. */
    public const STUDENT_REPORT_POSITION = 6;

    /** As chaves dos passos, pela ordem em que `describe()` os mostra. */
    public const STEPS = [
        'turma_matematica_5', 'elementos_matematica_5', 'relatorio_matematica_5',
        'turma_biologia_10', 'elementos_biologia_10', 'relatorio_biologia_10',
        'turma_pequena', 'elementos_turma_pequena', 'relatorio_turma_pequena', 'plnm',
        'turma_apoio', 'caracterizacoes', 'medidas_inclusao', 'descritores', 'relatorio_aluno',
        'turma_evolucao', 'elementos_evolucao', 'turma_um_aluno', 'elementos_um_aluno',
        'turma_ano_anterior', 'elementos_ano_anterior',
    ];

    /**
     * As turmas que mostram a leitura da evolução de um aluno: três momentos (duas intercalares
     * guardadas e o período em curso) no 1.º período, e uma turma com um só aluno.
     */
    public const EVOLUTION_CLASS = '8.º A';

    public const SINGLE_CLASS = '8.º B';

    /**
     * Uma turma do ano letivo ANTERIOR, já arquivada, com os dois semestres avaliados: é o que deixa
     * ver a evolução ao longo de vários períodos sem inventar resultados em datas futuras.
     */
    public const PREVIOUS_CLASS = '7.º C';

    /** As intercalares guardadas, pela ordem: uma depois do 1.º elemento, outra depois do 2.º. */
    public const INTERIM_LABELS = ['Intercalar 1 (demonstração)', 'Intercalar 2 (demonstração)'];

    public function __construct(
        protected ClassService $classes,
        protected StudentEnrollmentService $enrollments,
        protected AuditLog $audit,
    ) {}

    /**
     * Que passos já existem neste ano letivo, sem escrever.
     *
     * @return array<string, bool>
     */
    public function state(?AcademicYear $year, ?User $teacher): array
    {
        $state = array_fill_keys(self::STEPS, false);

        if ($year === null) {
            return $state;
        }

        foreach ($this->classSpecs() as $key => $spec) {
            $class = $this->findClass($year, $spec['label'], $spec['subject_code']);
            $state[$this->classStep($key)] = $class !== null && $class->enrollments()->exists();
            $state['elementos_'.$this->stepSuffix($key)] = $class !== null && $this->missingInstruments($class, $year, $spec) === [];
            $state['relatorio_'.$this->stepSuffix($key)] = $class !== null && $this->draftClassReport($class) !== null;
        }

        $small = $this->findClass($year, self::SMALL_CLASS, ProvisionInternalDemoAccount::SUBJECT_CODE);
        $state['plnm'] = $small !== null && $this->plnmParticipation($small) !== null;

        $support = $this->findClass($year, self::SUPPORT_CLASS, 'MAT5');
        $state['turma_apoio'] = $support !== null && $support->enrollments()->exists();

        $state['caracterizacoes'] = $this->characterisationsComplete($year);
        $state['medidas_inclusao'] = $this->measuresComplete($year);
        $state['descritores'] = $teacher !== null && $this->descriptorsComplete($teacher);

        foreach ($this->evolutionSpecs() as $key => $spec) {
            $class = $this->findClass($year, $spec['label'], $spec['subject_code']);
            $state['turma_'.$key] = $class !== null && $class->enrollments()->exists();
            $state['elementos_'.$key] = $class !== null && $this->missingInstruments($class, $year, $spec) === [];
        }

        $previous = AcademicYear::query()->where('label', $this->previousYearLabel($year))->first();
        $past = $previous === null ? null : $this->findClass($previous, self::PREVIOUS_CLASS, 'MAT7');
        $state['turma_ano_anterior'] = $past !== null && $past->enrollments()->exists();
        $state['elementos_ano_anterior'] = $past !== null && $this->missingInstruments($past, $previous, $this->previousYearSpec()) === [];

        $math = $this->findClass($year, self::MATH_CLASS, 'MAT5');
        $student = $math === null ? null : $this->enrollmentAt($math, self::STUDENT_REPORT_POSITION);
        $state['relatorio_aluno'] = $student !== null && $this->draftStudentReport($student) !== null;

        return $state;
    }

    /** Cria o que falta do cenário alargado neste ano letivo. */
    public function build(AcademicYear $year, User $teacher): void
    {
        $first = $this->firstPeriod($year);
        $current = $this->currentPeriod($year);
        $built = [];

        foreach ($this->classSpecs() as $key => $spec) {
            $class = $this->classWithStudents($year, $spec, $teacher);
            $built[$key] = $class;

            // A não-frequência entra ANTES dos elementos: o aluno em PLNM não tem notas em Português.
            if ($key === 'pequena') {
                $this->plnm($class, $first);
            }

            $this->instruments($class, $year, $spec, $teacher);

            if ($this->draftClassReport($class) === null) {
                app(CreateReport::class)->forClass(class: $class, author: $teacher, period: $current, title: ProvisionInternalDemoAccount::REPORT_TITLE);
            }
        }

        $this->supportClass($year, $built['matematica'], $teacher);
        $this->characterisations($built, $teacher);
        $this->measures($built, $first, $teacher);
        $this->descriptors($teacher);

        $student = $this->enrollmentAt($built['matematica'], self::STUDENT_REPORT_POSITION);

        if ($student !== null && $this->draftStudentReport($student) === null) {
            app(CreateReport::class)->forStudent(enrollment: $student, author: $teacher, period: $current, title: self::STUDENT_REPORT_TITLE);
        }

        // Sempre no fim: a numeração dos alunos que já existiam não se mexe.
        $this->evolution($year, $teacher);
        $this->previousYear($year, $teacher);
    }

    // ---------------------------------------------------------------------------------------------
    // A evolução de um aluno
    // ---------------------------------------------------------------------------------------------

    /**
     * Cada elemento novo é criado e, se for um dos dois primeiros, o momento é guardado logo a
     * seguir, como um professor faria numa intercalar. Nada é acrescentado a uma turma já completa.
     */
    protected function evolution(AcademicYear $year, User $teacher): void
    {
        $period = $this->firstPeriod($year);

        foreach ($this->evolutionSpecs() as $key => $spec) {
            $class = $this->classWithStudents($year, $spec, $teacher);

            foreach ($spec['instruments'] as $index => $instrument) {
                $one = [...$spec, 'instruments' => [$instrument]];

                if ($this->missingInstruments($class, $year, $one) === []) {
                    continue;
                }

                $this->instruments($class, $year, $one, $teacher);

                if ($key === 'evolucao' && isset(self::INTERIM_LABELS[$index])) {
                    $this->interim($class, $period, self::INTERIM_LABELS[$index], $instrument['offset'], $teacher);
                }
            }

            // Um relatório em rascunho, como cada turma escolar da conta.
            if ($this->draftClassReport($class) === null) {
                app(CreateReport::class)->forClass(class: $class, author: $teacher, period: $this->currentPeriod($year), title: ProvisionInternalDemoAccount::REPORT_TITLE);
            }
        }
    }

    protected function interim(SchoolClass $class, AcademicPeriod $period, string $label, int $offset, User $teacher): void
    {
        if (EvaluationSheetExport::query()->where('class_id', $class->id)->where('moment_label', $label)->exists()) {
            return;
        }

        app(CaptureEvaluationSheet::class)->capture(
            class: $class,
            period: $period,
            scope: ClassificationScope::Period,
            momentLabel: $label,
            effectiveAt: Carbon::parse($this->scenarioDate($period, $offset)),
            author: $teacher,
            moment: SheetMomentKind::Interim,
        );
    }

    /**
     * 8.º A, Matemática, três elementos no 1.º período:
     *  n.º 1 sobe de momento para momento; n.º 2 desce; n.º 3 tem domínios muito diferentes;
     *  n.º 4 entra depois do 2.º elemento (um só elemento e entrada tardia); n.º 5 tem elementos
     *  incompletos (uma falta e uma pergunta por avaliar); n.º 6 mantém-se.
     * 8.º B tem um único aluno: não há colegas com quem comparar.
     *
     * @return array<string, ClassSpec>
     */
    protected function evolutionSpecs(): array
    {
        $profile = [
            'name' => 'Matemática – 8.º Ano (demonstração)',
            'scale' => 'Escala 1 a 5',
            'grade_levels' => ['8.º'],
            'domains' => [
                ['name' => 'Números e Operações', 'weight' => '40'],
                ['name' => 'Álgebra', 'weight' => '30'],
                ['name' => 'Geometria e Medida', 'weight' => '30'],
            ],
        ];
        $element = fn (string $title, int $offset, array $labels, array $marks): array => [
            'title' => $title, 'type' => 'TEST', 'purpose' => 'summative', 'counts' => true,
            'period' => 'first', 'offset' => $offset, 'total' => 100,
            'items' => [
                ['code' => '1', 'label' => $labels[0], 'points' => 40, 'domains' => ['Números e Operações' => 100]],
                ['code' => '2', 'label' => $labels[1], 'points' => 30, 'domains' => ['Álgebra' => 100]],
                ['code' => '3', 'label' => $labels[2], 'points' => 30, 'domains' => ['Geometria e Medida' => 100]],
            ],
            'marks' => $marks,
        ];
        $row = fn (int $first, int $second, int $third): array => ['1' => $first, '2' => $second, '3' => $third];
        $labels = ['Potências e raízes', 'Equações do 1.º grau', 'Teorema de Pitágoras'];

        return [
            'evolucao' => [
                'label' => self::EVOLUTION_CLASS, 'grade_level' => '8.º', 'subject_code' => 'MAT8', 'subject_name' => 'Matemática',
                'profile' => $profile, 'roster' => 6, 'late' => [4 => 55],
                'instruments' => [
                    $element('Teste 1 – Evolução (demonstração)', 20, $labels, [
                        1 => $row(18, 12, 13), 2 => $row(34, 26, 25), 3 => $row(36, 20, 9),
                        5 => $row(26, 18, 17), 6 => $row(27, 21, 20),
                    ]),
                    $element('Teste 2 – Evolução (demonstração)', 45, $labels, [
                        1 => $row(25, 17, 17), 2 => $row(28, 20, 19), 3 => $row(37, 19, 8),
                        5 => ResultState::Absent->value, 6 => $row(27, 20, 21),
                    ]),
                    $element('Teste 3 – Evolução (demonstração)', 75, $labels, [
                        1 => $row(33, 24, 23), 2 => $row(20, 13, 12), 3 => $row(38, 21, 8),
                        4 => $row(29, 16, 18), 5 => ['1' => 24, '3' => 16], 6 => $row(27, 21, 20),
                    ]),
                ],
            ],
            'um_aluno' => [
                'label' => self::SINGLE_CLASS, 'grade_level' => '8.º', 'subject_code' => 'MAT8', 'subject_name' => 'Matemática',
                'profile' => $profile, 'roster' => 1, 'late' => [],
                'instruments' => [
                    $element('Ficha 1 – Um só aluno (demonstração)', 25, $labels, [1 => $row(30, 14, 19)]),
                ],
            ],
        ];
    }

    // ---------------------------------------------------------------------------------------------
    // O ano letivo anterior
    // ---------------------------------------------------------------------------------------------

    protected function previousYearLabel(AcademicYear $year): string
    {
        $start = (int) $year->starts_on->format('Y') - 1;

        return $start.'/'.($start + 1);
    }

    /**
     * O ano anterior, encerrado: nunca passa a ser «o ano em curso», e está dentro dos anos que a
     * retenção guarda. Se já existir (a conta atravessou um ano), fica como está.
     */
    protected function previousAcademicYear(AcademicYear $year): AcademicYear
    {
        $start = (int) $year->starts_on->format('Y') - 1;
        $previous = AcademicYear::query()->firstOrCreate(
            ['label' => $this->previousYearLabel($year)],
            ['starts_on' => "{$start}-09-14", 'ends_on' => ($start + 1).'-06-30', 'status' => 'closed', 'country_code' => 'PT'],
        );

        if ($previous->periods()->count() === 0) {
            $previous->periods()->createMany([
                ['label' => '1.º Semestre', 'kind' => 'semester', 'sequence' => 1, 'starts_on' => "{$start}-09-14", 'ends_on' => ($start + 1).'-01-29', 'status' => 'closed'],
                ['label' => '2.º Semestre', 'kind' => 'semester', 'sequence' => 2, 'starts_on' => ($start + 1).'-02-01', 'ends_on' => ($start + 1).'-06-16', 'status' => 'closed'],
            ]);
        }

        return $previous;
    }

    /**
     * Cria a turma, os seus quatro elementos e a intercalar, o relatório em rascunho e, no fim,
     * arquiva-a: um ano que já passou não ocupa o limite de turmas ativas. Nada é acrescentado a uma
     * turma já completa.
     */
    protected function previousYear(AcademicYear $year, User $teacher): void
    {
        $previous = $this->previousAcademicYear($year);
        $spec = $this->previousYearSpec();
        $class = $this->findClass($previous, $spec['label'], $spec['subject_code']);

        if ($class !== null && $this->missingInstruments($class, $previous, $spec) === []) {
            return;
        }

        $class = $this->classWithStudents($previous, $spec, $teacher);

        foreach ($spec['instruments'] as $index => $instrument) {
            $one = [...$spec, 'instruments' => [$instrument]];

            if ($this->missingInstruments($class, $previous, $one) === []) {
                continue;
            }

            $this->instruments($class, $previous, $one, $teacher);

            // A intercalar do 1.º semestre, depois do primeiro elemento.
            if ($index === 0) {
                $this->interim($class, $this->firstPeriod($previous), self::INTERIM_LABELS[0], $instrument['offset'], $teacher);
            }
        }

        if ($this->draftClassReport($class) === null) {
            app(CreateReport::class)->forClass(class: $class, author: $teacher, period: $this->periodFor($previous, 'second'), title: ProvisionInternalDemoAccount::REPORT_TITLE);
        }

        $class->forceFill(['archived_at' => now()])->save();
    }

    /**
     * 7.º C, Matemática: n.º 1 sobe ao longo do ano; n.º 2 desce; n.º 3 tem domínios muito diferentes;
     * n.º 4 mantém-se; n.º 5 faltou a um elemento.
     *
     * @return ClassSpec
     */
    protected function previousYearSpec(): array
    {
        $labels = ['Frações e decimais', 'Expressões algébricas', 'Áreas de figuras planas'];
        $element = fn (string $title, string $period, int $offset, array $marks): array => [
            'title' => $title, 'type' => 'TEST', 'purpose' => 'summative', 'counts' => true,
            'period' => $period, 'offset' => $offset, 'total' => 100,
            'items' => [
                ['code' => '1', 'label' => $labels[0], 'points' => 40, 'domains' => ['Números e Operações' => 100]],
                ['code' => '2', 'label' => $labels[1], 'points' => 30, 'domains' => ['Álgebra' => 100]],
                ['code' => '3', 'label' => $labels[2], 'points' => 30, 'domains' => ['Geometria e Medida' => 100]],
            ],
            'marks' => $marks,
        ];
        $row = fn (int $first, int $second, int $third): array => ['1' => $first, '2' => $second, '3' => $third];

        return [
            'label' => self::PREVIOUS_CLASS, 'grade_level' => '7.º', 'subject_code' => 'MAT7', 'subject_name' => 'Matemática',
            'profile' => [
                'name' => 'Matemática – 7.º Ano (demonstração, ano anterior)',
                'scale' => 'Escala 1 a 5',
                'grade_levels' => ['7.º'],
                'domains' => [
                    ['name' => 'Números e Operações', 'weight' => '40'],
                    ['name' => 'Álgebra', 'weight' => '30'],
                    ['name' => 'Geometria e Medida', 'weight' => '30'],
                ],
            ],
            'roster' => 5, 'late' => [],
            'instruments' => [
                $element('Teste 1 – Ano anterior (demonstração)', 'first', 25, [
                    1 => $row(15, 11, 12), 2 => $row(33, 25, 24), 3 => $row(35, 19, 10), 4 => $row(25, 19, 18), 5 => $row(22, 16, 17),
                ]),
                $element('Teste 2 – Ano anterior (demonstração)', 'first', 90, [
                    1 => $row(21, 15, 16), 2 => $row(29, 21, 20), 3 => $row(36, 20, 9), 4 => $row(24, 19, 19), 5 => ResultState::Absent->value,
                ]),
                $element('Teste 3 – Ano anterior (demonstração)', 'second', 40, [
                    1 => $row(28, 20, 20), 2 => $row(23, 16, 16), 3 => $row(37, 18, 9), 4 => $row(25, 18, 19), 5 => $row(24, 18, 18),
                ]),
                $element('Teste 4 – Ano anterior (demonstração)', 'second', 100, [
                    1 => $row(34, 25, 24), 2 => $row(18, 12, 11), 3 => $row(38, 19, 8), 4 => $row(25, 19, 18), 5 => $row(26, 19, 20),
                ]),
            ],
        ];
    }

    // ---------------------------------------------------------------------------------------------
    // As turmas
    // ---------------------------------------------------------------------------------------------

    /**
     * As três turmas escolares novas. A «pequena» usa o perfil de Português do 7.º que a «7.º A» já
     * usa (`profile` null): uma docente com duas turmas do mesmo ano.
     *
     * @return array<string, ClassSpec>
     */
    protected function classSpecs(): array
    {
        return [
            'matematica' => [
                'label' => self::MATH_CLASS,
                'grade_level' => '5.º',
                'subject_code' => 'MAT5',
                'subject_name' => 'Matemática',
                'profile' => [
                    'name' => 'Matemática – 5.º Ano (demonstração)',
                    'scale' => 'Escala 1 a 5',
                    'grade_levels' => ['5.º'],
                    'domains' => [
                        ['name' => 'Números e Operações', 'weight' => '35'],
                        ['name' => 'Geometria e Medida', 'weight' => '25'],
                        ['name' => 'Álgebra', 'weight' => '15'],
                        ['name' => 'Resolução de Problemas e Comunicação', 'weight' => '25'],
                    ],
                ],
                'roster' => 8,
                // O n.º 8 entra a meio do 1.º semestre: os elementos de antes não lhe contam.
                'late' => [8 => 50],
                'instruments' => $this->mathInstruments(),
            ],
            'biologia' => [
                'label' => self::BIOLOGY_CLASS,
                'grade_level' => '10.º',
                'subject_code' => 'BG10',
                'subject_name' => 'Biologia e Geologia',
                'profile' => [
                    'name' => 'Biologia e Geologia – 10.º Ano (demonstração)',
                    'scale' => 'Escala 0 a 20',
                    'grade_levels' => ['10.º'],
                    'domains' => [
                        ['name' => 'Conhecimento e Compreensão', 'weight' => '50'],
                        ['name' => 'Trabalho Prático e Laboratorial', 'weight' => '30'],
                        ['name' => 'Comunicação Científica', 'weight' => '20'],
                    ],
                ],
                'roster' => 7,
                'late' => [7 => 40],
                'instruments' => $this->biologyInstruments(),
            ],
            'pequena' => [
                'label' => self::SMALL_CLASS,
                'grade_level' => '7.º',
                'subject_code' => ProvisionInternalDemoAccount::SUBJECT_CODE,
                'subject_name' => 'Português',
                'profile' => null,
                'roster' => 4,
                'late' => [],
                'instruments' => $this->smallClassInstruments(),
            ],
        ];
    }

    /** O passo da turma: a chave da turma no passo (`turma_matematica_5`, …). */
    protected function classStep(string $key): string
    {
        return $key === 'pequena' ? 'turma_pequena' : 'turma_'.$this->stepSuffix($key);
    }

    protected function stepSuffix(string $key): string
    {
        return match ($key) {
            'matematica' => 'matematica_5',
            'biologia' => 'biologia_10',
            default => 'turma_pequena',
        };
    }

    protected function findClass(AcademicYear $year, string $label, string $subjectCode): ?SchoolClass
    {
        $subject = Subject::query()->where('code', $subjectCode)->first();

        if ($subject === null) {
            return null;
        }

        return SchoolClass::query()
            ->where('academic_year_id', $year->id)
            ->where('subject_id', $subject->id)
            ->where('label', $label)
            ->first();
    }

    /**
     * @param  ClassSpec  $spec
     */
    protected function classWithStudents(AcademicYear $year, array $spec, User $teacher): SchoolClass
    {
        $subject = Subject::query()->firstOrCreate(['code' => $spec['subject_code']], ['name' => $spec['subject_name']]);
        $class = $this->findClass($year, $spec['label'], $spec['subject_code']);

        if ($class === null) {
            $version = $spec['profile'] === null
                ? $this->portugueseProfile($year)
                : $this->activatedProfile($year, $subject, $spec['profile'], $teacher);

            $class = $this->classes->create([
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
                'grade_level' => $spec['grade_level'],
                'label' => $spec['label'],
                'is_support_class' => false,
                'assessment_profile_version_id' => $version->id,
                'status' => 'active',
            ], $teacher);
        }

        if ($class->enrollments()->exists()) {
            return $class;
        }

        $first = $this->firstPeriod($year);
        $number = $this->nextStudentNumber();

        for ($position = 1; $position <= $spec['roster']; $position++) {
            $this->enrollments->enrollNew($class, [
                'name' => $this->studentName($number++),
                'class_number' => $position,
                'enrolled_on' => isset($spec['late'][$position])
                    ? $this->scenarioDate($first, $spec['late'][$position])
                    : $year->starts_on->toDateString(),
            ]);
        }

        return $class;
    }

    /** A versão ativa do perfil de Português do 7.º, o mesmo da «7.º A». */
    protected function portugueseProfile(AcademicYear $year): AssessmentProfileVersion
    {
        $profile = AssessmentProfile::query()
            ->where('name', ProvisionInternalDemoAccount::PROFILE_NAME)
            ->where('academic_year_id', $year->id)
            ->first();

        return $profile->currentVersion ?? throw new InternalDemoRefused('O perfil de Português do 7.º ano não está ativo.');
    }

    /**
     * @param  ProfileSpec  $spec
     */
    protected function activatedProfile(AcademicYear $year, Subject $subject, array $spec, User $teacher): AssessmentProfileVersion
    {
        $existing = AssessmentProfile::query()->where('name', $spec['name'])->where('academic_year_id', $year->id)->first();

        if ($existing?->currentVersion !== null) {
            return $existing->currentVersion;
        }

        $profile = $existing ?? app(ProfileBuilder::class)->create(
            [
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
                'name' => $spec['name'],
                'description' => 'Perfil de demonstração, com dados fictícios.',
            ],
            Scale::query()->where('name', $spec['scale'])->firstOrFail()->id,
            $spec['domains'],
            $spec['grade_levels'],
        );

        $draft = $profile->draftVersion() ?? throw new InternalDemoRefused('O perfil '.$spec['name'].' não tem versão por ativar.');

        return app(ActivateProfileVersion::class)->activate($draft, $teacher);
    }

    /**
     * O próximo N livre na organização: a numeração dos alunos fictícios nunca se repete dentro do
     * cenário alargado. Os nomes estão cifrados em repouso, por isso leem-se e contam-se aqui.
     */
    protected function nextStudentNumber(): int
    {
        $highest = 0;

        foreach (StudentIdentity::query()->get(['id', 'display_name']) as $identity) {
            if (preg_match('/^Fict[ií]ci[oa] (\d+)$/u', (string) $identity->display_name, $match) === 1) {
                $highest = max($highest, (int) $match[1]);
            }
        }

        return $highest + 1;
    }

    /** Como na «7.º A»: ímpares «Fictícia», pares «Fictício». */
    protected function studentName(int $number): string
    {
        return ($number % 2 === 1 ? 'Fictícia ' : 'Fictício ').$number;
    }

    protected function enrollmentAt(SchoolClass $class, int $position): ?Enrollment
    {
        /** @var Enrollment|null $enrollment */
        $enrollment = $class->enrollments()->where('class_number', $position)->first();

        return $enrollment;
    }

    /**
     * Um grupo de apoio do 5.º B, com alunos que JÁ EXISTEM (a mesma pessoa, uma nova inscrição): é
     * assim que o ecrã «Adicionar aluno existente» o faz. Entram a meio do semestre, como no apoio
     * real: os elementos de antes não lhes contam. Sem perfil nem elementos: a turma de apoio serve
     * para o acompanhamento, e a IA não lhe responde (`AiExclusions`).
     */
    protected function supportClass(AcademicYear $year, SchoolClass $math, User $teacher): void
    {
        $class = $this->findClass($year, self::SUPPORT_CLASS, 'MAT5');

        if ($class === null) {
            $class = $this->classes->create([
                'academic_year_id' => $year->id,
                'subject_id' => $math->subject_id,
                'grade_level' => '5.º',
                'label' => self::SUPPORT_CLASS,
                'is_support_class' => true,
                'assessment_profile_version_id' => null,
                'status' => 'active',
            ], $teacher);
        }

        if ($class->enrollments()->exists()) {
            return;
        }

        $enrolledOn = $this->scenarioDate($this->firstPeriod($year), 35);

        foreach (self::SUPPORT_POSITIONS as $index => $position) {
            $source = $this->enrollmentAt($math, $position);

            if ($source === null) {
                continue;
            }

            $enrollment = $this->enrollments->enrollExisting($class, $source->student()->firstOrFail(), $enrolledOn);
            $enrollment->update(['class_number' => $index + 1]);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Os elementos de avaliação
    // ---------------------------------------------------------------------------------------------

    /**
     * Matemática do 5.º: uma ficha formativa que não conta, um teste com uma falta e uma pergunta
     * por corrigir, um trabalho de grupo com um item «não aplicável» e, no período em curso, uma
     * grelha de observação com os descritores de cada nível no próprio critério.
     *
     * @return list<InstrumentSpec>
     */
    protected function mathInstruments(): array
    {
        return [
            [
                'title' => 'Questão-aula – Frações (demonstração)',
                'type' => 'QUESTION_CLASS', 'purpose' => 'formative', 'counts' => false,
                'period' => 'first', 'offset' => 15, 'total' => 20,
                'items' => [
                    ['code' => 'Q1', 'label' => 'Representar frações', 'points' => 10, 'domains' => ['Números e Operações' => 100]],
                    ['code' => 'Q2', 'label' => 'Comparar frações', 'points' => 10, 'domains' => ['Números e Operações' => 100]],
                ],
                'marks' => [
                    1 => ['Q1' => 10, 'Q2' => 9], 2 => ['Q1' => 9, 'Q2' => 7], 3 => ['Q1' => 7, 'Q2' => 6],
                    4 => ['Q1' => 6, 'Q2' => 6], 5 => ['Q1' => 4, 'Q2' => 3], 6 => ['Q1' => 3, 'Q2' => 2],
                    7 => ['Q1' => 7, 'Q2' => 5],
                ],
            ],
            [
                'title' => 'Teste – Números racionais (demonstração)',
                'type' => 'TEST', 'purpose' => 'summative', 'counts' => true,
                'period' => 'first', 'offset' => 30, 'total' => 100,
                'items' => [
                    ['code' => '1', 'label' => 'Operações com números racionais', 'points' => 30, 'domains' => ['Números e Operações' => 100]],
                    ['code' => '2', 'label' => 'Perímetros e áreas', 'points' => 25, 'domains' => ['Geometria e Medida' => 100]],
                    ['code' => '3', 'label' => 'Sequências e regularidades', 'points' => 15, 'domains' => ['Álgebra' => 100]],
                    ['code' => '4', 'label' => 'Problema em contexto', 'points' => 30, 'domains' => ['Resolução de Problemas e Comunicação' => 70, 'Números e Operações' => 30]],
                ],
                'marks' => [
                    1 => ['1' => 29, '2' => 24, '3' => 15, '4' => 28],
                    2 => ['1' => 25, '2' => 20, '3' => 12, '4' => 22],
                    3 => ['1' => 20, '2' => 15, '3' => 9, '4' => 16],
                    4 => ['1' => 18, '2' => 16, '3' => 10, '4' => 14],
                    5 => ['1' => 11, '2' => 9, '3' => 5, '4' => 7],
                    6 => ['1' => 9, '2' => 8, '3' => 4],
                    7 => ResultState::Absent->value,
                ],
            ],
            [
                'title' => 'Trabalho de grupo – Sólidos geométricos (demonstração)',
                'type' => 'PROJECT', 'purpose' => 'summative', 'counts' => true,
                'period' => 'first', 'offset' => 60, 'total' => 40,
                'items' => [
                    ['code' => 'T1', 'label' => 'Construção e classificação dos sólidos', 'points' => 20, 'domains' => ['Geometria e Medida' => 100]],
                    ['code' => 'T2', 'label' => 'Apresentação à turma', 'points' => 20, 'domains' => ['Resolução de Problemas e Comunicação' => 100]],
                ],
                'marks' => [
                    1 => ['T1' => 19, 'T2' => 18], 2 => ['T1' => 17, 'T2' => 15], 3 => ['T1' => 14, 'T2' => 12],
                    4 => ['T1' => 13, 'T2' => 13], 5 => ['T1' => 10, 'T2' => 9], 6 => ['T1' => 9, 'T2' => 8],
                    // Fez o trabalho e faltou só à apresentação.
                    7 => ['T1' => 15, 'T2' => ResultState::Absent->value],
                    // Chegou depois de os grupos apresentarem: a apresentação não se lhe aplica.
                    8 => ['T1' => 14, 'T2' => ResultState::NotApplicable->value],
                ],
            ],
            [
                'title' => 'Grelha de observação – Resolução de problemas (demonstração)',
                'type' => 'OBSERVATION', 'purpose' => 'formative', 'counts' => true,
                'period' => 'current', 'offset' => 75, 'total' => 16,
                'items' => [
                    ['code' => 'C1', 'label' => 'Compreende o problema', 'points' => 4, 'domains' => ['Resolução de Problemas e Comunicação' => 100],
                        'note' => "4 – identifica sem ajuda os dados e o que é pedido.\n3 – identifica os dados com uma pista.\n2 – identifica parte dos dados.\n1 – precisa de apoio para começar."],
                    ['code' => 'C2', 'label' => 'Escolha da estratégia', 'points' => 4, 'domains' => ['Resolução de Problemas e Comunicação' => 100],
                        'note' => "4 – estratégia adequada e justificada.\n3 – estratégia adequada, sem justificação.\n2 – estratégias pouco organizadas, por tentativa.\n1 – sem estratégia definida."],
                    ['code' => 'C3', 'label' => 'Calcula com correção', 'points' => 4, 'domains' => ['Números e Operações' => 100],
                        'note' => "4 – sem erros de cálculo.\n3 – erros pontuais que não alteram a resposta.\n2 – erros que alteram a resposta.\n1 – cálculo por concluir."],
                    ['code' => 'C4', 'label' => 'Explica o raciocínio', 'points' => 4, 'domains' => ['Resolução de Problemas e Comunicação' => 100],
                        'note' => "4 – explica com clareza, por escrito e oralmente.\n3 – explica com algumas imprecisões.\n2 – explica só com ajuda.\n1 – não explica."],
                ],
                'marks' => [
                    1 => ['C1' => 4, 'C2' => 4, 'C3' => 4, 'C4' => 4], 2 => ['C1' => 4, 'C2' => 3, 'C3' => 3, 'C4' => 3],
                    3 => ['C1' => 3, 'C2' => 3, 'C3' => 2, 'C4' => 2], 4 => ['C1' => 3, 'C2' => 2, 'C3' => 3, 'C4' => 2],
                    5 => ['C1' => 2, 'C2' => 2, 'C3' => 1, 'C4' => 1], 6 => ['C1' => 2, 'C2' => 1, 'C3' => 2, 'C4' => 1],
                    7 => ['C1' => 3, 'C2' => 3, 'C3' => 3, 'C4' => 2], 8 => ['C1' => 3, 'C2' => 3, 'C3' => 3, 'C4' => 3],
                ],
            ],
        ];
    }

    /**
     * Biologia e Geologia do 10.º (escala de 0 a 20): um diagnóstico que nunca conta, um teste com
     * uma falta justificada e, no período em curso, um relatório de atividade laboratorial.
     *
     * @return list<InstrumentSpec>
     */
    protected function biologyInstruments(): array
    {
        return [
            [
                'title' => 'Diagnóstico inicial – Biologia e Geologia (demonstração)',
                'type' => 'DIAGNOSTIC', 'purpose' => 'diagnostic', 'counts' => false,
                'period' => 'first', 'offset' => 4, 'total' => 20,
                'items' => [
                    ['code' => 'D1', 'label' => 'Conceitos do 3.º ciclo', 'points' => 20, 'domains' => ['Conhecimento e Compreensão' => 100]],
                ],
                'marks' => [1 => ['D1' => 18], 2 => ['D1' => 14], 3 => ['D1' => 11], 4 => ['D1' => 12], 5 => ['D1' => 7], 6 => ['D1' => 13]],
            ],
            [
                'title' => 'Teste – Biodiversidade e células (demonstração)',
                'type' => 'TEST', 'purpose' => 'summative', 'counts' => true,
                'period' => 'first', 'offset' => 35, 'total' => 200,
                'items' => [
                    ['code' => 'G1', 'label' => 'Grupo I – Biodiversidade', 'points' => 70, 'domains' => ['Conhecimento e Compreensão' => 100]],
                    ['code' => 'G2', 'label' => 'Grupo II – A célula', 'points' => 70, 'domains' => ['Conhecimento e Compreensão' => 100]],
                    ['code' => 'G3', 'label' => 'Grupo III – Resposta extensa', 'points' => 60, 'domains' => ['Comunicação Científica' => 50, 'Conhecimento e Compreensão' => 50]],
                ],
                'marks' => [
                    1 => ['G1' => 66, 'G2' => 64, 'G3' => 55],
                    2 => ['G1' => 55, 'G2' => 52, 'G3' => 44],
                    3 => ['G1' => 44, 'G2' => 40, 'G3' => 33],
                    4 => ['G1' => 41, 'G2' => 43, 'G3' => 30],
                    5 => ['G1' => 30, 'G2' => 26, 'G3' => 17.5],
                    6 => ResultState::AbsentJustified->value,
                ],
            ],
            [
                'title' => 'Relatório de atividade laboratorial – Osmose (demonstração)',
                'type' => 'WRITTEN_WORK', 'purpose' => 'summative', 'counts' => true,
                'period' => 'current', 'offset' => 65, 'total' => 100,
                'items' => [
                    ['code' => 'R1', 'label' => 'Procedimento e registo', 'points' => 40, 'domains' => ['Trabalho Prático e Laboratorial' => 100]],
                    ['code' => 'R2', 'label' => 'Análise dos resultados', 'points' => 40, 'domains' => ['Trabalho Prático e Laboratorial' => 50, 'Conhecimento e Compreensão' => 50]],
                    ['code' => 'R3', 'label' => 'Conclusão e linguagem científica', 'points' => 20, 'domains' => ['Comunicação Científica' => 100]],
                ],
                'marks' => [
                    1 => ['R1' => 38, 'R2' => 37, 'R3' => 19], 2 => ['R1' => 33, 'R2' => 30, 'R3' => 15],
                    3 => ['R1' => 28, 'R2' => 24, 'R3' => 12], 4 => ['R1' => 30, 'R2' => 22, 'R3' => 11],
                    5 => ['R1' => 22, 'R2' => 14, 'R3' => 8], 6 => ['R1' => 32, 'R2' => 28, 'R3' => 14],
                    7 => ['R1' => 29, 'R2' => 25],
                ],
            ],
        ];
    }

    /**
     * A turma pequena de Português: quatro alunos, um deles em PLNM (sem notas em Português). Ficam
     * três com resultado — menos do que o mínimo da análise agregada da turma.
     *
     * @return list<InstrumentSpec>
     */
    protected function smallClassInstruments(): array
    {
        return [
            [
                'title' => 'Ficha de leitura – Conto tradicional (demonstração)',
                'type' => 'WORKSHEET', 'purpose' => 'formative', 'counts' => true,
                'period' => 'first', 'offset' => 25, 'total' => 50,
                'items' => [
                    ['code' => 'L1', 'label' => 'Localizar informação', 'points' => 20, 'domains' => ['Leitura' => 100]],
                    ['code' => 'L2', 'label' => 'Inferir sentidos', 'points' => 20, 'domains' => ['Leitura' => 50, 'Educação Literária' => 50]],
                    ['code' => 'L3', 'label' => 'Classe de palavras', 'points' => 10, 'domains' => ['Gramática' => 100]],
                ],
                'marks' => [
                    1 => ['L1' => 18, 'L2' => 16, 'L3' => 9], 2 => ['L1' => 13, 'L2' => 10, 'L3' => 6],
                    3 => ['L1' => 9, 'L2' => 6, 'L3' => 4],
                ],
            ],
            [
                'title' => 'Texto narrativo (demonstração)',
                'type' => 'WRITTEN_WORK', 'purpose' => 'summative', 'counts' => true,
                'period' => 'current', 'offset' => 55, 'total' => 40,
                'items' => [
                    ['code' => 'E1', 'label' => 'Estrutura e coerência', 'points' => 20, 'domains' => ['Escrita' => 100]],
                    ['code' => 'E2', 'label' => 'Correção linguística', 'points' => 20, 'domains' => ['Escrita' => 50, 'Gramática' => 50]],
                ],
                'marks' => [1 => ['E1' => 18, 'E2' => 17], 2 => ['E1' => 14, 'E2' => 12], 3 => ['E1' => 10, 'E2' => 8]],
            ],
        ];
    }

    /**
     * Os elementos que faltam a esta turma, por título e período: os do 1.º período, e os «do período
     * em curso» no período em curso (que pode ser o mesmo).
     *
     * @param  ClassSpec  $spec
     * @return list<InstrumentSpec>
     */
    protected function missingInstruments(SchoolClass $class, AcademicYear $year, array $spec): array
    {
        $missing = [];

        foreach ($spec['instruments'] as $instrument) {
            $period = $this->periodFor($year, $instrument['period']);

            if (! $class->instruments()->where('title', $instrument['title'])->where('academic_period_id', $period->id)->exists()) {
                $missing[] = $instrument;
            }
        }

        return $missing;
    }

    /**
     * @param  ClassSpec  $spec
     */
    protected function instruments(SchoolClass $class, AcademicYear $year, array $spec, User $teacher): void
    {
        foreach ($this->missingInstruments($class, $year, $spec) as $instrumentSpec) {
            $period = $this->periodFor($year, $instrumentSpec['period']);
            $domains = $this->domainIds((int) $class->subject_id, $instrumentSpec['items']);
            $items = [];

            foreach ($instrumentSpec['items'] as $item) {
                $allocations = [];

                foreach ($item['domains'] as $name => $percent) {
                    $allocations[] = ['domain_id' => $domains[$name], 'allocation_percent' => (float) $percent];
                }

                $entry = [
                    'code' => $item['code'],
                    'label' => $item['label'],
                    'points_possible' => (float) $item['points'],
                    'domains' => $allocations,
                ];

                // Os descritores de cada nível, na nota do critério (a grelha de observação).
                $items[] = isset($item['note']) ? [...$entry, 'criterion_note' => $item['note']] : $entry;
            }

            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $period->id,
                'instrument_type_id' => InstrumentType::query()->where('code', $instrumentSpec['type'])->whereNull('organization_id')->firstOrFail()->id,
                'title' => $instrumentSpec['title'],
                'applied_on' => $this->scenarioDate($period, $instrumentSpec['offset']),
                'status' => 'in_correction',
                'counts_toward_classification' => $instrumentSpec['counts'],
                'purpose' => $instrumentSpec['purpose'],
                'total_points' => $instrumentSpec['total'],
            ], $items);

            $this->score($instrument, $class, $teacher, $instrumentSpec['marks']);
        }
    }

    /**
     * Os domínios da disciplina DESTA turma, pelo nome: dois perfis podem ter domínios com o mesmo
     * nome e o código não é único fora da disciplina.
     *
     * @param  list<ItemSpec>  $items
     * @return array<string, int>
     */
    protected function domainIds(int $subjectId, array $items): array
    {
        $names = [];

        foreach ($items as $item) {
            foreach (array_keys($item['domains']) as $name) {
                $names[$name] = ProfileBuilder::domainCode($name, 0);
            }
        }

        $byCode = Domain::query()->where('subject_id', $subjectId)->whereIn('code', array_values($names))->pluck('id', 'code');
        $ids = [];

        foreach ($names as $name => $code) {
            $id = $byCode->get($code) ?? throw new InternalDemoRefused('O perfil de demonstração não tem o domínio '.$code.'.');
            $ids[$name] = (int) $id;
        }

        return $ids;
    }

    /**
     * As notas de cada aluno, pelo n.º na turma: pontos, ou um estado (`absent`, `absent_justified`,
     * `not_applicable`) — nunca zero no lugar de uma falta. Sem linha, o aluno fica «por avaliar».
     * Quem entrou depois da data do elemento não tem célula nenhuma (entrada tardia, §11.4), e quem
     * nesse dia não frequentava a disciplina (PLNM) também não.
     *
     * @param  MarkSpec  $marks
     */
    protected function score(Instrument $instrument, SchoolClass $class, User $teacher, array $marks): void
    {
        $items = $instrument->items->keyBy('code');
        $appliedOn = CarbonImmutable::parse($instrument->applied_on)->toDateString();
        $appliedAt = CarbonImmutable::parse($appliedOn);
        $cells = [];

        foreach ($class->enrollments()->orderBy('class_number')->get() as $enrollment) {
            /** @var Enrollment $enrollment */
            $position = (int) $enrollment->class_number;

            if (! array_key_exists($position, $marks)
                // A regra comum (`ElementEligibility`), e não outra cópia dela.
                || ! ElementEligibility::appliesTo($enrollment->enrolled_on, $enrollment->left_on, [], $appliedAt)
                || $this->notAttendingOn($enrollment, $appliedOn)) {
                continue;
            }

            $studentMarks = $marks[$position];

            if (is_string($studentMarks)) {
                foreach ($items as $item) {
                    $cells[] = $this->stateCell($enrollment, (int) $item->id, $studentMarks);
                }

                continue;
            }

            foreach ($studentMarks as $code => $value) {
                $itemId = (int) $items[(string) $code]->id;
                $cells[] = is_string($value)
                    ? $this->stateCell($enrollment, $itemId, $value)
                    : [
                        'enrollment_id' => $enrollment->id,
                        'instrument_item_id' => $itemId,
                        'result_state' => ResultState::Assessed->value,
                        'points_earned' => (float) $value,
                    ];
            }
        }

        if ($cells !== []) {
            app(RecordScores::class)->save($instrument, $cells, $teacher);
        }
    }

    /**
     * @return array{enrollment_id: int, instrument_item_id: int, result_state: string, state_reason: string}
     */
    protected function stateCell(Enrollment $enrollment, int $itemId, string $state): array
    {
        $resultState = ResultState::from($state);

        return [
            'enrollment_id' => $enrollment->id,
            'instrument_item_id' => $itemId,
            'result_state' => $resultState->value,
            'state_reason' => match ($resultState) {
                ResultState::Absent => 'Faltou.',
                ResultState::AbsentJustified => 'Falta justificada.',
                ResultState::NotApplicable => 'Não se aplica a este aluno.',
                default => $resultState->label(),
            },
        ];
    }

    protected function notAttendingOn(Enrollment $enrollment, string $date): bool
    {
        return SubjectParticipation::query()->where('enrollment_id', $enrollment->id)->inVigorOn($date)->exists();
    }

    // ---------------------------------------------------------------------------------------------
    // PLNM, caracterizações, medidas, descritores
    // ---------------------------------------------------------------------------------------------

    protected function plnmParticipation(SchoolClass $class): ?SubjectParticipation
    {
        $enrollment = $this->enrollmentAt($class, self::PLNM_POSITION);

        return $enrollment === null ? null : SubjectParticipation::query()->where('enrollment_id', $enrollment->id)->first();
    }

    /**
     * O n.º 4 da turma pequena frequenta PLNM em vez de Português desde a segunda semana: continua
     * inscrito na turma, mas deixa de ser avaliado na disciplina (`MarkNotAttendingSubject`).
     */
    protected function plnm(SchoolClass $class, AcademicPeriod $first): void
    {
        $enrollment = $this->enrollmentAt($class, self::PLNM_POSITION);

        if ($enrollment === null || $this->plnmParticipation($class) !== null) {
            return;
        }

        app(MarkNotAttendingSubject::class)->execute(
            $enrollment,
            SubjectParticipationReason::AlternativeSubject,
            $this->scenarioDate($first, 7),
            self::PLNM_DETAIL,
        );
    }

    /**
     * Os textos das caracterizações: da turma (`summary`) e de alguns alunos (as secções do aluno).
     * Genéricos e inventados, sem nada que identifique alguém.
     *
     * @return array{classes: array<string, string>, students: list<array{class: string, position: int, sections: array<string, string>}>}
     */
    protected function characterisationTexts(): array
    {
        return [
            'classes' => [
                'matematica' => 'Turma fictícia de demonstração. Grupo participativo nas atividades práticas; vários alunos precisam de apoio na interpretação de enunciados e na explicação do raciocínio.',
                'biologia' => 'Turma fictícia de demonstração. Interesse pelas atividades laboratoriais; a comunicação científica escrita é o aspeto a trabalhar ao longo do ano.',
                'pequena' => 'Turma fictícia de demonstração, com poucos alunos. Um aluno frequenta PLNM em vez de Português.',
            ],
            'students' => [
                ['class' => 'matematica', 'position' => 6, 'sections' => [
                    'summary' => 'Dificuldades no cálculo e na organização dos dados de um problema (dados fictícios).',
                    'strengths' => 'Persistente; gosta de trabalhar com materiais manipuláveis.',
                    'needs' => 'Tarefas curtas, com os passos indicados, e verificação frequente da compreensão.',
                ]],
                ['class' => 'matematica', 'position' => 1, 'sections' => [
                    'summary' => 'Desempenho muito bom; resolve problemas com autonomia (dados fictícios).',
                    'interests' => 'Desafios matemáticos e jogos de lógica.',
                ]],
                ['class' => 'biologia', 'position' => 5, 'sections' => [
                    'summary' => 'Dificuldades na resposta extensa e no vocabulário científico (dados fictícios).',
                    'needs' => 'Modelos de resposta e revisão orientada dos relatórios.',
                    'participation' => 'Participa bem nas atividades práticas.',
                ]],
                ['class' => 'pequena', 'position' => self::PLNM_POSITION, 'sections' => [
                    'summary' => 'Está a aprender português como língua não materna (dados fictícios).',
                    'strengths' => 'Muito interessado e colaborativo com os colegas.',
                ]],
            ],
        ];
    }

    protected function characterisationsComplete(AcademicYear $year): bool
    {
        $texts = $this->characterisationTexts();

        foreach ($this->classSpecs() as $key => $spec) {
            $class = $this->findClass($year, $spec['label'], $spec['subject_code']);

            if ($class === null || ! ClassCharacterisation::query()->where('class_id', $class->id)->whereNotNull('summary')->exists()) {
                return false;
            }

            foreach ($texts['students'] as $student) {
                if ($student['class'] !== $key) {
                    continue;
                }

                $enrollment = $this->enrollmentAt($class, $student['position']);

                if ($enrollment === null || ! EnrollmentCharacterisation::query()->where('enrollment_id', $enrollment->id)->exists()) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Só o que ainda não tem caracterização: uma que o professor tenha editado num ensaio não é
     * reescrita.
     *
     * @param  array<string, SchoolClass>  $classes
     */
    protected function characterisations(array $classes, User $teacher): void
    {
        $recorder = app(RecordCharacterisation::class);
        $texts = $this->characterisationTexts();

        foreach ($texts['classes'] as $key => $summary) {
            $class = $classes[$key];
            $characterisation = ClassCharacterisation::query()->firstOrNew(['class_id' => $class->getKey()]);

            if ($characterisation->exists) {
                continue;
            }

            $changed = $recorder->apply($characterisation, ['summary' => $summary], $teacher);
            $this->audit->record('characterisation.class.updated', $class, $teacher, "Caracterização da turma {$class->label} atualizada.", ['class_id' => $class->id, 'changed' => $changed]);
        }

        foreach ($texts['students'] as $student) {
            $class = $classes[$student['class']];
            $enrollment = $this->enrollmentAt($class, $student['position']);

            if ($enrollment === null) {
                continue;
            }

            $characterisation = EnrollmentCharacterisation::query()->firstOrNew(['enrollment_id' => $enrollment->getKey()]);

            if ($characterisation->exists) {
                continue;
            }

            $changed = $recorder->apply($characterisation, $student['sections'], $teacher);
            // As secções que mudaram, nunca o texto (como no ecrã).
            $this->audit->record('characterisation.student.updated', $enrollment, $teacher, "Caracterização pedagógica atualizada — {$class->label}.", ['class_id' => $class->id, 'enrollment_id' => $enrollment->id, 'changed' => $changed]);
        }
    }

    /**
     * Medidas de suporte à aprendizagem e à inclusão (DL 54/2018), associadas como no cartão da
     * caracterização: o nível vem do enquadramento legal na data de início, nunca daqui.
     *
     * @return list<array{class: string, position: int, code: SupportMeasureCode}>
     */
    protected function measureSpecs(): array
    {
        return [
            ['class' => 'matematica', 'position' => 6, 'code' => SupportMeasureCode::PedagogicalDifferentiation],
            ['class' => 'matematica', 'position' => 5, 'code' => SupportMeasureCode::AcademicFocusSmallGroup],
            ['class' => 'biologia', 'position' => 5, 'code' => SupportMeasureCode::TutorialSupport],
        ];
    }

    protected function measuresComplete(AcademicYear $year): bool
    {
        foreach ($this->measureSpecs() as $spec) {
            $classSpec = $this->classSpecs()[$spec['class']];
            $class = $this->findClass($year, $classSpec['label'], $classSpec['subject_code']);
            $enrollment = $class === null ? null : $this->enrollmentAt($class, $spec['position']);

            if ($enrollment === null || ! $this->hasMeasure($enrollment, $spec['code'])) {
                return false;
            }
        }

        return true;
    }

    /** Em qualquer estado: uma medida concluída num ensaio não nasce outra vez. */
    protected function hasMeasure(Enrollment $enrollment, SupportMeasureCode $code): bool
    {
        return Intervention::query()->where('enrollment_id', $enrollment->id)->where('support_measure_code', $code->value)->exists();
    }

    /**
     * @param  array<string, SchoolClass>  $classes
     */
    protected function measures(array $classes, AcademicPeriod $first, User $teacher): void
    {
        $startedOn = CarbonImmutable::parse($this->scenarioDate($first, 40));

        foreach ($this->measureSpecs() as $spec) {
            $class = $classes[$spec['class']];
            $enrollment = $this->enrollmentAt($class, $spec['position']);

            if ($enrollment === null || $this->hasMeasure($enrollment, $spec['code'])) {
                continue;
            }

            /** @var Organization $organization */
            $organization = $class->organization()->firstOrFail();
            $framework = app(LegalFrameworkResolver::class)->for($organization, $startedOn);
            $level = $framework->hasLegalTaxonomy() ? $framework->levelFor($spec['code']) : null;

            if ($level === null) {
                // Sem enquadramento que a preveja, a medida não se associa (como no ecrã): não se inventa um nível.
                continue;
            }

            $label = $framework->measureLabel($spec['code']);
            $intervention = app(CreateIntervention::class)->create(
                class: $class,
                attributes: [
                    'enrollment_id' => $enrollment->getKey(),
                    'target_type' => InterventionTargetType::Student,
                    'intervention_type' => InterventionType::tryFrom($spec['code']->value) ?? InterventionType::Other,
                    'intervention_type_label' => $label,
                    'domain_relation' => InterventionDomainRelation::None,
                    'title' => $label,
                    'description' => null,
                    'description_source' => InterventionDescriptionSource::Manual,
                    'status' => InterventionStatus::New,
                    'started_on' => $startedOn->toDateString(),
                    'available_for_reports' => true,
                    'include_in_report' => true,
                    'support_measure_level' => $level,
                    'support_measure_code' => $spec['code'],
                    'legal_mapping_source' => LegalMappingSource::Manual,
                    'legal_framework_code' => $framework->code(),
                    'origin' => InterventionOrigin::Manual,
                ],
                supportMeasures: [['level' => $level->value, 'code' => $spec['code']->value]],
                participantIds: [(int) $enrollment->getKey()],
                createdBy: $teacher,
            );

            $this->audit->record('intervention.created', $intervention, $teacher, 'Medida associada a partir da caracterização pedagógica.', [
                ...InterventionAuditProperties::base($intervention),
                'enrollment_id' => $enrollment->getKey(),
                'support_measure_level' => $level->value,
                'support_measure_code' => $spec['code']->value,
            ]);
        }
    }

    /**
     * Descritores da biblioteca pessoal, nas três dimensões.
     *
     * @return list<array{dimension: DescriptorDimension, text: string}>
     */
    protected function descriptorSpecs(): array
    {
        return [
            ['dimension' => DescriptorDimension::Consolidated, 'text' => 'Resolve problemas com números racionais, explicando o raciocínio.'],
            ['dimension' => DescriptorDimension::Consolidated, 'text' => 'Identifica as ideias principais de um texto e justifica com elementos do texto.'],
            ['dimension' => DescriptorDimension::Difficulty, 'text' => 'Revela dificuldade em organizar os dados de um problema antes de o resolver.'],
            ['dimension' => DescriptorDimension::Difficulty, 'text' => 'Recorre a pouco vocabulário científico nas respostas extensas.'],
            ['dimension' => DescriptorDimension::Guidance, 'text' => 'Deve rever as respostas, confirmando se respondem ao que é pedido.'],
            ['dimension' => DescriptorDimension::Guidance, 'text' => 'Deve registar as etapas da atividade laboratorial e as observações feitas.'],
        ];
    }

    protected function descriptorExists(User $teacher, DescriptorDimension $dimension, string $text): bool
    {
        return ReportLibraryEntry::query()
            ->where('user_id', $teacher->getKey())
            ->where('kind', $dimension->value)
            ->where('descriptor_key', ReportLibraryEntry::descriptorKey($text))
            ->exists();
    }

    protected function descriptorsComplete(User $teacher): bool
    {
        foreach ($this->descriptorSpecs() as $spec) {
            if (! $this->descriptorExists($teacher, $spec['dimension'], $spec['text'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Como no ecrã da biblioteca: privado, da conta, com a chave calculada pelo modelo. Um igual,
     * mesmo arquivado, não nasce outra vez.
     */
    protected function descriptors(User $teacher): void
    {
        foreach ($this->descriptorSpecs() as $spec) {
            if ($this->descriptorExists($teacher, $spec['dimension'], $spec['text'])) {
                continue;
            }

            $entry = new ReportLibraryEntry;
            $entry->forceFill([
                'user_id' => $teacher->getKey(),
                'created_by' => $teacher->getKey(),
                'kind' => $spec['dimension']->value,
                'label' => $spec['text'],
                'active' => true,
            ])->save();

            $this->audit->record('descriptor.created', $entry, $teacher, 'Descritor acrescentado à biblioteca.', ['dimension' => $entry->kind]);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Relatórios, períodos e datas
    // ---------------------------------------------------------------------------------------------

    protected function draftClassReport(SchoolClass $class): ?Report
    {
        return Report::query()
            ->where('class_id', $class->id)
            ->where('type', ReportType::SchoolClass->value)
            ->where('title', ProvisionInternalDemoAccount::REPORT_TITLE)
            ->get()
            ->first(fn (Report $report): bool => $report->isDraft());
    }

    protected function draftStudentReport(Enrollment $enrollment): ?Report
    {
        return Report::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('type', ReportType::Student->value)
            ->where('title', self::STUDENT_REPORT_TITLE)
            ->get()
            ->first(fn (Report $report): bool => $report->isDraft());
    }

    protected function periodFor(AcademicYear $year, string $which): AcademicPeriod
    {
        return match ($which) {
            'current' => $this->currentPeriod($year),
            'second' => $year->periods()->orderBy('sequence')->skip(1)->firstOrFail(),
            default => $this->firstPeriod($year),
        };
    }

    protected function firstPeriod(AcademicYear $year): AcademicPeriod
    {
        /** @var AcademicPeriod */
        return $year->periods()->orderBy('sequence')->firstOrFail();
    }

    /** O período que Resultados mostra sem escolha, e nunca um ainda por começar (como na «7.º A»). */
    protected function currentPeriod(AcademicYear $year): AcademicPeriod
    {
        $periods = $year->periods()->orderBy('sequence')->get();

        return CurrentPeriod::among($periods, CarbonImmutable::now('Europe/Lisbon')) ?? $this->firstPeriod($year);
    }

    /** A mesma regra da «7.º A»: dias depois do início do período, nunca depois de hoje nem do fim do período. */
    protected function scenarioDate(AcademicPeriod $period, int $daysAfterStart): string
    {
        $start = CarbonImmutable::parse($period->starts_on->toDateString());
        $today = CarbonImmutable::now('Europe/Lisbon')->startOfDay();
        $end = CarbonImmutable::parse($period->ends_on->toDateString());

        return collect([$start->addDays($daysAfterStart), $today, $end])->min()->max($start)->toDateString();
    }
}
