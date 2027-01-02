<?php

namespace App\Actions\InternalDemo;

use App\Actions\Admin\SetTestAccount;
use App\Actions\Organizations\CreatePersonalOrganization;
use App\Actions\Usage\SetUsageClassification;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\ClassTeachingStartReason;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Report;
use App\Models\ReportType;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\CurrentPeriod;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\RecordScores;
use App\Services\Audit\AuditLog;
use App\Services\Classes\ClassTeachingHistory;
use App\Services\Reporting\CreateReport;
use App\Services\StudentEnrollmentService;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\UsageClassification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cria — ou completa — a conta de demonstração interna (docs/conta-demonstracao-interna.md).
 *
 * O ÚNICO ESCRITOR DE `organizations.is_internal_demo`. Chamado só pelo comando
 * `lapis:demo-account:create`, com um administrador da plataforma nomeado.
 *
 * IDEMPOTENTE. Cada passo procura o que já existe e só cria o que falta: correr
 * duas vezes não cria uma segunda conta, uma segunda turma nem um segundo
 * relatório. `describe()` diz o que `apply()` faria, sem escrever nada.
 *
 * SÓ DADOS FICTÍCIOS. Nenhum nome de pessoa nem de escola: a docente é «Docente
 * de demonstração», os alunos são «Fictícia N»/«Fictício N», a organização é
 * «Demonstração interna (dados fictícios)». O endereço é de um domínio reservado
 * que nunca entrega (RFC 2606, `.invalid`), e nenhum email lhe é enviado
 * (`SuppressInternalDemoMail`).
 *
 * SEM CREDENCIAIS. A palavra-passe é aleatória, nunca impressa nem guardada em
 * claro: ninguém a conhece. Entra-se pelo acesso técnico do Backoffice, que fica
 * auditado; o Backoffice recusa repor ou gerar palavra-passe para esta conta.
 *
 * UMA CONTA DE PROFESSOR, NÃO UMA EXCEÇÃO. Plano Pro (para as capacidades da IA
 * pedagógica), sem condição comercial — não foi vendido —, e nunca na lista das
 * contas excecionadas da IA: os pedidos seguem o caminho de um professor. A
 * «7.º A» é uma turma escolar comum (não de apoio, não do Superior), e é a ela
 * que os identificadores impressos se referem. As outras turmas e situações
 * (outros níveis, turma pequena, PLNM, turma de apoio…) são do cenário alargado,
 * `InternalDemoScenario`, criado depois dela e sem lhe tocar.
 *
 * As marcas comercial (`is_test_account`) e de utilização («Teste e
 * demonstração») são escritas pelos seus escritores próprios, com rasto, e
 * ficam presas enquanto a de demonstração existir.
 */
class ProvisionInternalDemoAccount
{
    /** Domínio reservado que nunca entrega (RFC 2606). */
    public const EMAIL = 'conta-demonstracao-interna@lapispro.invalid';

    public const USER_NAME = 'Docente de demonstração';

    public const ORGANIZATION_NAME = 'Demonstração interna (dados fictícios)';

    public const CLASS_LABEL = '7.º A';

    public const PROFILE_NAME = 'Português – 7.º Ano (demonstração)';

    public const SUBJECT_CODE = 'PT7';

    public const REPORT_TITLE = 'Relatório de turma (demonstração)';

    /** @var list<array{name: string, class_number: int}> */
    public const ROSTER = [
        ['name' => 'Fictícia 1', 'class_number' => 1],
        ['name' => 'Fictício 2', 'class_number' => 2],
        ['name' => 'Fictícia 3', 'class_number' => 3],
        ['name' => 'Fictício 4', 'class_number' => 4],
        ['name' => 'Fictícia 5', 'class_number' => 5],
        ['name' => 'Fictício 6', 'class_number' => 6],
    ];

    public const FIRST_INSTRUMENT = 'Teste de compreensão leitora (demonstração)';

    public const SECOND_INSTRUMENT = 'Apresentação oral e texto de opinião (demonstração)';

    public function __construct(
        protected CreatePersonalOrganization $createPersonalOrganization,
        protected SetTestAccount $setTestAccount,
        protected SetUsageClassification $setUsageClassification,
        protected CurrentOrganization $currentOrganization,
        protected Entitlements $entitlements,
        protected AuditLog $audit,
        protected InternalDemoScenario $scenario,
    ) {}

    /**
     * A organização marcada, se existir. Mais do que uma é um estado que este código nunca cria.
     */
    public function existing(): ?Organization
    {
        $marked = Organization::query()->where('is_internal_demo', true)->orderBy('id')->get();

        if ($marked->count() > 1) {
            throw new InternalDemoRefused('Há mais do que uma organização marcada como demonstração interna: nada é feito.');
        }

        return $marked->first();
    }

    /**
     * O que existe e o que falta, sem escrever. Cada passo: `existe` ou `criar`.
     *
     * @return array{steps: array<string, string>, ids: array<string, int|string|null>, refusal: string|null}
     */
    public function describe(): array
    {
        $organization = $this->existing();
        $refusal = $this->refusal($organization);

        $steps = [
            'conta' => $organization?->owner !== null ? 'existe' : 'criar',
            'organizacao' => $organization !== null ? 'existe' : 'criar',
            'marca_teste' => $organization?->is_test_account === true ? 'existe' : 'criar',
            'classificacao_utilizacao' => $organization?->usage_classification === UsageClassification::Test->value ? 'existe' : 'criar',
        ];
        $ids = $this->ids($organization);

        $scenario = $organization === null ? [] : $this->currentOrganization->runFor($organization, fn (): array => $this->scenarioState());

        foreach (['ano_letivo', 'perfil', 'turma', 'alunos', 'primeiro_elemento', 'elemento_periodo_em_curso', 'relatorio', ...InternalDemoScenario::STEPS] as $step) {
            $steps[$step] = ($scenario[$step] ?? false) ? 'existe' : 'criar';
        }

        return ['steps' => $steps, 'ids' => $ids, 'refusal' => $refusal];
    }

    /**
     * Cria o que falta, numa só transação, e audita.
     *
     * @return array{steps: array<string, string>, ids: array<string, int|string|null>}
     */
    public function apply(User $operator): array
    {
        if (! $operator->isPlatformAdmin()) {
            throw new InternalDemoRefused('Só um administrador da plataforma cria a conta de demonstração interna.');
        }

        return DB::transaction(function () use ($operator): array {
            $organization = $this->existing();
            $refusal = $this->refusal($organization);

            if ($refusal !== null) {
                throw new InternalDemoRefused($refusal);
            }

            $before = $this->describe()['steps'];
            $organization ??= $this->createAccount();

            if (! $organization->is_test_account) {
                $this->setTestAccount->set($organization, $operator, true, 'Conta de demonstração interna (dados fictícios).');
            }

            $organization = $this->reload($organization);

            if ($organization->usage_classification !== UsageClassification::Test->value) {
                $this->setUsageClassification->set($organization, $operator, UsageClassification::Test, 'Conta de demonstração interna (dados fictícios).');
            }

            $organization = $this->reload($organization);
            /** @var User $teacher */
            $teacher = $organization->owner;

            $this->currentOrganization->runFor($organization, fn () => $this->buildScenario($teacher));
            $this->entitlements->flush();

            $steps = [];

            foreach ($before as $step => $state) {
                $steps[$step] = $state === 'criar' ? 'criado' : 'existe';
            }

            $ids = $this->ids($this->reload($organization));
            $created = array_keys(array_filter($steps, fn (string $state): bool => $state === 'criado'));

            if ($created !== []) {
                $this->audit->recordPlatform(
                    'admin.internal_demo_account_provisioned',
                    $operator,
                    'Conta de demonstração interna criada ou completada (dados fictícios).',
                    [
                        'organization_id' => $organization->getKey(),
                        'user_id' => $teacher->getKey(),
                        'created' => $created,
                    ],
                );
            }

            return ['steps' => $steps, 'ids' => $ids];
        });
    }

    /** Uma leitura nova, sem as relações carregadas (algumas são da organização corrente). */
    protected function reload(Organization $organization): Organization
    {
        return Organization::query()->whereKey($organization->getKey())->firstOrFail();
    }

    /** Porque não se pode avançar, ou null. Nunca se apropria de uma conta que já exista. */
    protected function refusal(?Organization $organization): ?string
    {
        $user = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(self::EMAIL)])->first();

        if ($organization === null) {
            return $user === null ? null : 'Já existe uma conta com o endereço da demonstração, sem organização marcada: nada é feito.';
        }

        $owner = $organization->owner;

        if ($owner === null || ($user !== null && ! $owner->is($user))) {
            return 'A organização marcada não pertence à conta de demonstração: nada é feito.';
        }

        if ($owner->isPlatformAdmin() || $owner->is_support_technician) {
            return 'A conta de demonstração não pode ser da equipa: nada é feito.';
        }

        if ($organization->members()->count() !== 1) {
            return 'A organização marcada tem mais do que um membro: nada é feito.';
        }

        if ($owner->organizations()->where('organizations.id', '!=', $organization->getKey())->exists()) {
            return 'A conta de demonstração pertence a outra organização: nada é feito.';
        }

        return null;
    }

    protected function createAccount(): Organization
    {
        // Palavra-passe aleatória e esquecida: ninguém a conhece, e não sai daqui.
        $teacher = User::create([
            'name' => self::USER_NAME,
            'email' => self::EMAIL,
            'password' => Str::password(64),
        ]);

        // Como no provisionamento do Backoffice: não há caixa de correio para confirmar. As
        // rotas autenticadas pedem um endereço verificado, e o acesso técnico entra por elas.
        $teacher->forceFill(['email_verified_at' => now()])->save();

        $organization = $this->createPersonalOrganization->create($teacher, Plan::query()->where('key', 'pro')->firstOrFail());

        // `forceFill`: nem o nome escolhido nem a marca são do `#[Fillable]` de um registo público.
        $organization->forceFill([
            'name' => self::ORGANIZATION_NAME,
            'is_internal_demo' => true,
        ])->save();

        return $organization;
    }

    /**
     * O mesmo cenário fictício noutra organização (a de ensaio, `ProvisionPilotSandbox`). Chamam-se
     * dentro do `runFor` dela.
     *
     * @return array<string, bool>
     */
    public function fictitiousScenarioState(): array
    {
        return $this->scenarioState();
    }

    public function buildFictitiousScenario(User $teacher): void
    {
        $this->buildScenario($teacher);
    }

    /**
     * @return array<string, int|string|null>
     */
    public function fictitiousScenarioIds(Organization $organization): array
    {
        return $this->ids($organization);
    }

    /**
     * @return array<string, bool>
     */
    protected function scenarioState(): array
    {
        $year = AcademicYear::query()->where('label', $this->yearLabel())->first();
        $class = $year === null ? null : SchoolClass::query()->where('academic_year_id', $year->id)->where('label', self::CLASS_LABEL)->first();

        return [
            'ano_letivo' => $year !== null,
            'perfil' => $year !== null && AssessmentProfile::query()->where('name', self::PROFILE_NAME)->where('academic_year_id', $year->id)->exists(),
            'turma' => $class !== null,
            'alunos' => $class !== null && $class->enrollments()->exists(),
            'primeiro_elemento' => $class !== null && $class->instruments()->where('title', self::FIRST_INSTRUMENT)->exists(),
            'elemento_periodo_em_curso' => $year !== null && $class !== null && $this->hasSecondInstrument($class, $this->currentPeriod($year)),
            'relatorio' => $class !== null && $this->draftReport($class) !== null,
            // O cenário alargado (outras turmas, níveis e situações), depois do que a «7.º A» já tem.
            ...$this->scenario->state($year, $this->currentOrganization->get()->owner),
        ];
    }

    protected function buildScenario(User $teacher): void
    {
        $year = $this->academicYear();
        $subject = Subject::query()->firstOrCreate(['code' => self::SUBJECT_CODE], ['name' => 'Português']);
        $version = $this->activatedProfile($year, $subject, $teacher);
        $class = $this->classWithStudents($year, $subject, $version, $teacher);
        $period = $this->firstPeriod($year);

        $this->firstInstrument($class, $period, $teacher);
        // O segundo no período EM CURSO (o que Resultados abre sem escolha): a análise da IA tem
        // sempre resultados onde o professor os vê, mesmo que a conta seja completada mais tarde.
        $this->secondInstrument($class, $this->currentPeriod($year), $teacher);

        if ($this->draftReport($class) === null) {
            app(CreateReport::class)->forClass(class: $class, author: $teacher, period: $period, title: self::REPORT_TITLE);
        }

        // Depois de tudo o que a «7.º A» já tinha, e sem lhe tocar (o guião da IA depende dela).
        $this->scenario->build($year, $teacher);
    }

    /**
     * O ano letivo em curso, calculado a partir de hoje (setembro a agosto), para as
     * datas do cenário nunca ficarem no futuro nem num ano fechado.
     */
    protected function startYear(): int
    {
        // O ano novo começa a 14/09, o dia em que o ano letivo do cenário abre: antes disso as
        // datas cairiam no futuro.
        $today = CarbonImmutable::now('Europe/Lisbon');
        $opens = $today->setDate($today->year, 9, 14)->startOfDay();

        return $today->greaterThanOrEqualTo($opens) ? $today->year : $today->year - 1;
    }

    protected function yearLabel(): string
    {
        return $this->startYear().'/'.($this->startYear() + 1);
    }

    protected function academicYear(): AcademicYear
    {
        $start = $this->startYear();

        $year = AcademicYear::query()->firstOrCreate(
            ['label' => $this->yearLabel()],
            ['starts_on' => "{$start}-09-14", 'ends_on' => ($start + 1).'-06-30', 'status' => 'active', 'country_code' => 'PT'],
        );

        if ($year->periods()->count() === 0) {
            $year->periods()->createMany([
                ['label' => '1.º Semestre', 'kind' => 'semester', 'sequence' => 1, 'starts_on' => "{$start}-09-14", 'ends_on' => ($start + 1).'-01-29', 'status' => 'open'],
                ['label' => '2.º Semestre', 'kind' => 'semester', 'sequence' => 2, 'starts_on' => ($start + 1).'-02-01', 'ends_on' => ($start + 1).'-06-16', 'status' => 'draft'],
            ]);
        }

        return $year;
    }

    /** O período que Resultados mostra sem escolha (`CurrentPeriod`), e nunca um ainda por começar. */
    protected function currentPeriod(AcademicYear $year): AcademicPeriod
    {
        $periods = $year->periods()->orderBy('sequence')->get();
        $current = CurrentPeriod::among($periods, CarbonImmutable::now('Europe/Lisbon'));

        return $current ?? $this->firstPeriod($year);
    }

    protected function hasSecondInstrument(SchoolClass $class, AcademicPeriod $period): bool
    {
        return $class->instruments()->where('title', self::SECOND_INSTRUMENT)->where('academic_period_id', $period->id)->exists();
    }

    protected function firstPeriod(AcademicYear $year): AcademicPeriod
    {
        /** @var AcademicPeriod */
        return $year->periods()->orderBy('sequence')->firstOrFail();
    }

    protected function activatedProfile(AcademicYear $year, Subject $subject, User $teacher): AssessmentProfileVersion
    {
        $existing = AssessmentProfile::query()->where('name', self::PROFILE_NAME)->where('academic_year_id', $year->id)->first();

        if ($existing?->currentVersion !== null) {
            return $existing->currentVersion;
        }

        $profile = $existing ?? app(ProfileBuilder::class)->create(
            [
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
                'name' => self::PROFILE_NAME,
                'description' => 'Perfil de demonstração, com dados fictícios.',
            ],
            Scale::query()->where('name', 'Escala 1 a 5')->firstOrFail()->id,
            [
                ['name' => 'Oralidade', 'weight' => 20],
                ['name' => 'Leitura', 'weight' => 25],
                ['name' => 'Escrita', 'weight' => 20],
                ['name' => 'Gramática', 'weight' => 15],
                ['name' => 'Educação Literária', 'weight' => 20],
            ],
            ['7.º'],
        );

        return app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $teacher);
    }

    protected function classWithStudents(AcademicYear $year, Subject $subject, AssessmentProfileVersion $version, User $teacher): SchoolClass
    {
        $class = SchoolClass::query()->firstOrCreate(
            ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => self::CLASS_LABEL],
            ['grade_level' => '7.º', 'status' => 'active', 'is_support_class' => false, 'assessment_profile_version_id' => $version->id],
        );

        if ($class->teachers()->count() === 0) {
            app(ClassTeachingHistory::class)->starting(
                ClassTeachingStartReason::ClassCreated,
                $teacher,
                fn () => $class->teachers()->attach($teacher, ['role' => 'owner']),
            );
        }

        if ($class->enrollments()->exists()) {
            return $class;
        }

        $enrollment = app(StudentEnrollmentService::class);

        foreach (self::ROSTER as $student) {
            $enrollment->enrollNew($class, [
                'name' => $student['name'],
                'class_number' => $student['class_number'],
                'enrolled_on' => $year->starts_on->toDateString(),
            ]);
        }

        return $class;
    }

    /** Uma data do cenário: dias depois do início do ano, nunca depois de hoje. */
    protected function scenarioDate(AcademicPeriod $period, int $daysAfterStart): string
    {
        $date = CarbonImmutable::parse($period->starts_on->toDateString())->addDays($daysAfterStart);
        $today = CarbonImmutable::now('Europe/Lisbon')->startOfDay();
        $end = CarbonImmutable::parse($period->ends_on->toDateString());

        return collect([$date, $today, $end])->min()->max(CarbonImmutable::parse($period->starts_on->toDateString()))->toDateString();
    }

    /**
     * Um teste com uma ausência e uma pergunta por corrigir: «vazio não é zero» também na demonstração.
     */
    protected function firstInstrument(SchoolClass $class, AcademicPeriod $period, User $teacher): void
    {
        if ($class->instruments()->where('title', self::FIRST_INSTRUMENT)->exists()) {
            return;
        }

        $domains = $this->domains(['LEITURA', 'ESCRITA', 'GRAMATICA']);

        $instrument = app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => $period->id,
            'instrument_type_id' => InstrumentType::query()->where('code', 'TEST')->firstOrFail()->id,
            'title' => self::FIRST_INSTRUMENT,
            'applied_on' => $this->scenarioDate($period, 31),
            'status' => 'in_correction',
            'counts_toward_classification' => true,
            'purpose' => 'summative',
            'total_points' => 100,
        ], [
            ['code' => 'Q1', 'label' => 'Compreensão do texto', 'points_possible' => 40, 'domains' => [
                ['domain_id' => $domains['LEITURA'], 'allocation_percent' => 100],
            ]],
            ['code' => 'Q2', 'label' => 'Resposta desenvolvida', 'points_possible' => 40, 'domains' => [
                ['domain_id' => $domains['LEITURA'], 'allocation_percent' => 60],
                ['domain_id' => $domains['ESCRITA'], 'allocation_percent' => 40],
            ]],
            ['code' => 'Q3', 'label' => 'Análise gramatical', 'points_possible' => 20, 'domains' => [
                ['domain_id' => $domains['GRAMATICA'], 'allocation_percent' => 100],
            ]],
        ]);

        $this->score($instrument, $class, $teacher, [
            1 => ['Q1' => 34, 'Q2' => 31, 'Q3' => 16],
            2 => ['Q1' => 28, 'Q2' => 24, 'Q3' => 11],
            3 => ['Q1' => 38, 'Q2' => 36, 'Q3' => 18],
            4 => null,
            5 => ['Q1' => 22, 'Q2' => 19],
            6 => ['Q1' => 30, 'Q2' => 27, 'Q3' => 14],
        ]);
    }

    protected function secondInstrument(SchoolClass $class, AcademicPeriod $period, User $teacher): void
    {
        if ($this->hasSecondInstrument($class, $period)) {
            return;
        }

        $domains = $this->domains(['ORALIDADE', 'ESCRITA']);

        $instrument = app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => $period->id,
            'instrument_type_id' => InstrumentType::query()->where('code', 'TEST')->firstOrFail()->id,
            'title' => self::SECOND_INSTRUMENT,
            'applied_on' => $this->scenarioDate($period, 52),
            'status' => 'in_correction',
            'counts_toward_classification' => true,
            'purpose' => 'summative',
            'total_points' => 40,
        ], [
            ['code' => 'O1', 'label' => 'Apresentação oral', 'points_possible' => 20, 'domains' => [
                ['domain_id' => $domains['ORALIDADE'], 'allocation_percent' => 100],
            ]],
            ['code' => 'E1', 'label' => 'Texto de opinião', 'points_possible' => 20, 'domains' => [
                ['domain_id' => $domains['ESCRITA'], 'allocation_percent' => 100],
            ]],
        ]);

        $this->score($instrument, $class, $teacher, [
            1 => ['O1' => 15, 'E1' => 14],
            2 => ['O1' => 12, 'E1' => 13],
            3 => ['O1' => 17, 'E1' => 18],
            4 => ['O1' => 14, 'E1' => 15],
            5 => ['O1' => 16, 'E1' => 17],
            6 => ['O1' => 13, 'E1' => 12],
        ]);
    }

    /**
     * @param  list<string>  $codes
     * @return array<string, int>
     */
    protected function domains(array $codes): array
    {
        $domains = Domain::query()->whereIn('code', $codes)->pluck('id', 'code')->map(fn (mixed $id): int => (int) $id)->all();

        foreach ($codes as $code) {
            if (! isset($domains[$code])) {
                throw new InternalDemoRefused('O perfil de demonstração não tem o domínio '.$code.'.');
            }
        }

        return $domains;
    }

    /**
     * Uma linha por aluno: os pontos de cada pergunta, ou null para uma ausência (nunca zero).
     *
     * @param  array<int, array<string, int>|null>  $marks
     */
    protected function score(Instrument $instrument, SchoolClass $class, User $teacher, array $marks): void
    {
        $items = $instrument->items->keyBy('code');
        $cells = [];

        foreach ($class->enrollments()->orderBy('class_number')->get() as $enrollment) {
            /** @var Enrollment $enrollment */
            if (! array_key_exists((int) $enrollment->class_number, $marks)) {
                continue;
            }

            $studentMarks = $marks[(int) $enrollment->class_number];

            if ($studentMarks === null) {
                foreach ($items as $item) {
                    $cells[] = [
                        'enrollment_id' => $enrollment->id,
                        'instrument_item_id' => $item->id,
                        'result_state' => ResultState::Absent->value,
                        'state_reason' => 'Faltou.',
                    ];
                }

                continue;
            }

            foreach ($studentMarks as $code => $points) {
                $cells[] = [
                    'enrollment_id' => $enrollment->id,
                    'instrument_item_id' => $items[$code]->id,
                    'result_state' => ResultState::Assessed->value,
                    'points_earned' => (float) $points,
                ];
            }
        }

        app(RecordScores::class)->save($instrument, $cells, $teacher);
    }

    protected function draftReport(SchoolClass $class): ?Report
    {
        return Report::query()
            ->where('class_id', $class->id)
            ->where('type', ReportType::SchoolClass->value)
            ->where('title', self::REPORT_TITLE)
            ->get()
            ->first(fn (Report $report): bool => $report->isDraft());
    }

    /**
     * Só identificadores técnicos: nunca nomes, emails nem palavra-passe.
     *
     * @return array<string, int|string|null>
     */
    protected function ids(?Organization $organization): array
    {
        if ($organization === null) {
            return [];
        }

        return $this->currentOrganization->runFor($organization, function () use ($organization): array {
            $year = AcademicYear::query()->where('label', $this->yearLabel())->first();
            $class = $year === null ? null : SchoolClass::query()->where('academic_year_id', $year->id)->where('label', self::CLASS_LABEL)->first();
            $enrollment = $class?->enrollments()->orderBy('class_number')->first();
            $report = $class === null ? null : $this->draftReport($class);

            return [
                'organizacao_id' => (int) $organization->getKey(),
                'organizacao_ulid' => (string) $organization->ulid,
                'conta_id' => (int) $organization->owner_id,
                'turma_ulid' => $class?->ulid,
                'aluno_ulid' => $enrollment?->ulid,
                'relatorio_ulid' => $report?->ulid,
            ];
        });
    }
}
