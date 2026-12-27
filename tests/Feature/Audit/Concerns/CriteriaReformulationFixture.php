<?php

namespace Tests\Feature\Audit\Concerns;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\ClassTeachingStartReason;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\ScaleLevel;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\Analysis\InstrumentResultsContext;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentPointsSummary;
use App\Services\Assessment\MigrateClassProfile;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\ReassociateClassDomains;
use App\Services\Assessment\RecordScores;
use App\Services\Classes\ClassTeachingHistory;
use App\Services\StudentEnrollmentService;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * AUDITORIA «Liberdade e reversibilidade da configuração pedagógica» (27/12/2026).
 *
 * Só dados fictícios. Um perfil de Português com cinco domínios a 20 %, uma turma
 * com quatro alunos (um com ingresso tardio) e cinco testes corrigidos no 1.º
 * período. Os testes de auditoria OBSERVAM o comportamento atual: não alteram
 * código de produção.
 */
trait CriteriaReformulationFixture
{
    protected User $teacher;

    protected SchoolClass $class;

    protected AcademicPeriod $period1;

    protected AcademicPeriod $period2;

    protected AssessmentProfile $profile;

    /** @var array<string, Instrument> T1..T5 */
    protected array $tests = [];

    /** Os cinco domínios do exemplo A, pela ordem do perfil. */
    protected const FIVE_DOMAINS = [
        ['name' => 'Oralidade', 'weight' => 20],
        ['name' => 'Leitura', 'weight' => 20],
        ['name' => 'Educação Literária', 'weight' => 20],
        ['name' => 'Gramática', 'weight' => 20],
        ['name' => 'Escrita', 'weight' => 20],
    ];

    /** Desempenho fictício de cada aluno, por domínio (fração da cotação). */
    protected const PERFORMANCE = [
        1 => ['OR' => 0.9, 'LE' => 0.9, 'EL' => 0.8, 'GR' => 0.7, 'ES' => 0.85],
        2 => ['OR' => 0.7, 'LE' => 0.6, 'EL' => 0.7, 'GR' => 0.5, 'ES' => 0.65],
        3 => ['OR' => 0.55, 'LE' => 0.3, 'EL' => 0.9, 'GR' => 0.45, 'ES' => 0.5],
        4 => ['OR' => 0.8, 'LE' => 0.7, 'EL' => 0.4, 'GR' => 0.6, 'ES' => 0.7],
    ];

    protected function setUpFixture(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00'));

        $this->teacher = User::factory()->create(['email' => (string) config('lapis.demo_teacher_email')]);
        $this->seed(DemoDataSeeder::class);

        $this->inTenant(function (): void {
            $year = AcademicYear::where('label', '2026/2027')->firstOrFail();
            $this->period1 = $year->periods()->where('sequence', 1)->firstOrFail();
            $this->period2 = $year->periods()->where('sequence', 2)->firstOrFail();
            $subject = Subject::where('code', 'PT7')->firstOrFail();

            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Português 8 — auditoria', 'description' => 'Fictício.'],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                self::FIVE_DOMAINS,
                ['8.º'],
            );
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $this->teacher);
            $this->profile = $profile->refresh();

            $this->class = $this->makeClass('8.º Z', $version);
            $this->tests = $this->makeFiveTests($this->class);
        });
    }

    protected function makeClass(string $label, AssessmentProfileVersion $version, bool $withStudents = true): SchoolClass
    {
        $class = SchoolClass::create([
            'academic_year_id' => $version->profile->academic_year_id,
            'subject_id' => $version->profile->subject_id,
            'label' => $label,
            'grade_level' => '8.º',
            'status' => 'active',
            'assessment_profile_version_id' => $version->id,
        ]);

        app(ClassTeachingHistory::class)->starting(
            ClassTeachingStartReason::ClassCreated,
            $this->teacher,
            fn () => $class->teachers()->attach($this->teacher, ['role' => 'owner']),
        );

        if ($withStudents) {
            $service = app(StudentEnrollmentService::class);
            foreach ([
                ['name' => 'Aluno Fictício Um', 'class_number' => 1, 'enrolled_on' => '2026-09-14'],
                ['name' => 'Aluno Fictício Dois', 'class_number' => 2, 'enrolled_on' => '2026-09-14'],
                ['name' => 'Aluno Fictício Três', 'class_number' => 3, 'enrolled_on' => '2026-09-14'],
                // Ingresso tardio: os testes 1 e 2 não lhe dizem respeito.
                ['name' => 'Aluno Fictício Quatro', 'class_number' => 4, 'enrolled_on' => '2026-11-01'],
            ] as $row) {
                $service->enrollNew($class, $row);
            }
        }

        return $class->refresh();
    }

    /** @return array<string, int> código curto => id do domínio */
    protected function domainIds(): array
    {
        return $this->inTenant(fn (): array => [
            'OR' => Domain::where('code', 'ORALIDADE')->firstOrFail()->id,
            'LE' => Domain::where('code', 'LEITURA')->firstOrFail()->id,
            'EL' => Domain::where('code', 'EDUCACAOLITERARIA')->firstOrFail()->id,
            'GR' => Domain::where('code', 'GRAMATICA')->firstOrFail()->id,
            'ES' => Domain::where('code', 'ESCRITA')->firstOrFail()->id,
        ]);
    }

    /**
     * Cinco testes de 100 pontos. T2-Q2 está repartida 50/50 entre Leitura e Educação
     * Literária. O aluno 2 faltou ao T3.
     *
     * @return array<string, Instrument>
     */
    protected function makeFiveTests(SchoolClass $class): array
    {
        $d = $this->domainIds();
        $layout = [
            'T1' => ['2026-10-01', [['Q1', 30, ['LE' => 100]], ['Q2', 30, ['EL' => 100]], ['Q3', 20, ['GR' => 100]], ['Q4', 20, ['ES' => 100]]]],
            'T2' => ['2026-10-15', [['Q1', 40, ['LE' => 100]], ['Q2', 40, ['LE' => 50, 'EL' => 50]], ['Q3', 20, ['GR' => 100]]]],
            'T3' => ['2026-11-05', [['Q1', 50, ['EL' => 100]], ['Q2', 50, ['ES' => 100]]]],
            'T4' => ['2026-11-26', [['Q1', 60, ['OR' => 100]], ['Q2', 40, ['GR' => 100]]]],
            'T5' => ['2026-12-10', [['Q1', 25, ['LE' => 100]], ['Q2', 25, ['EL' => 100]], ['Q3', 30, ['ES' => 100]], ['Q4', 20, ['OR' => 100]]]],
        ];

        $tests = [];
        $enrollments = $class->enrollments()->orderBy('class_number')->get();

        foreach ($layout as $title => [$date, $questions]) {
            $items = [];
            foreach ($questions as [$code, $points, $alloc]) {
                $items[] = ['code' => $code, 'label' => "{$title} {$code}", 'points_possible' => $points, 'domains' => array_map(
                    fn (string $short, int $percent): array => ['domain_id' => $d[$short], 'allocation_percent' => $percent],
                    array_keys($alloc), array_values($alloc),
                )];
            }

            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $this->period1->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => "Teste {$title}",
                'applied_on' => $date,
                'status' => 'in_correction',
                'counts_toward_classification' => true,
                'purpose' => 'summative',
                'total_points' => 100,
            ], $items);

            $byCode = $instrument->items->keyBy('code');
            $cells = [];

            foreach ($enrollments as $enrollment) {
                if ($enrollment->enrolled_on->toDateString() > $date) {
                    continue; // ingresso tardio: sem células
                }

                foreach ($questions as [$code, $points, $alloc]) {
                    if ($title === 'T3' && $enrollment->class_number === 2) {
                        $cells[] = ['enrollment_id' => $enrollment->id, 'instrument_item_id' => $byCode[$code]->id, 'result_state' => ResultState::Absent->value, 'state_reason' => 'Faltou.'];

                        continue;
                    }

                    $fraction = 0.0;
                    foreach ($alloc as $short => $percent) {
                        $fraction += self::PERFORMANCE[$enrollment->class_number][$short] * $percent / 100;
                    }

                    $cells[] = [
                        'enrollment_id' => $enrollment->id,
                        'instrument_item_id' => $byCode[$code]->id,
                        'result_state' => ResultState::Assessed->value,
                        'points_earned' => round($fraction * $points * 2) / 2,
                    ];
                }
            }

            app(RecordScores::class)->save($instrument, $cells, $this->teacher);
            $tests[$title] = $instrument->refresh();
        }

        return $tests;
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    protected function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    protected function freshClass(?SchoolClass $class = null): SchoolClass
    {
        $id = ($class ?? $this->class)->id;

        return $this->inTenant(fn (): SchoolClass => SchoolClass::whereKey($id)->with('profileVersion')->firstOrFail());
    }

    /**
     * Resultado do período por aluno: global, proposta, menção e cada domínio da versão.
     *
     * @return array<int, array{global: string|null, proposed: string|null, level: string|null, domains: array<string, string|null>}>
     */
    protected function periodResults(?SchoolClass $class = null, ?AcademicPeriod $period = null): array
    {
        return $this->inTenant(function () use ($class, $period): array {
            $class = $this->freshClass($class);
            $names = Domain::query()->pluck('name', 'id')->all();
            $levels = ScaleLevel::query()->pluck('label', 'id')->all();
            $rows = [];

            foreach (app(ClassResultsCalculator::class)->forPeriod($class, $period ?? $this->period1) as $row) {
                $domains = [];
                foreach ($row['outcome']->domains as $domain) {
                    $domains[$names[$domain->domainId] ?? (string) $domain->domainId] = $domain->normalizedValue;
                }

                $rows[(int) $row['enrollment']->class_number] = [
                    'global' => $row['outcome']->normalizedValue,
                    'proposed' => $row['outcome']->proposedValue,
                    'level' => $row['outcome']->scaleLevelId === null ? null : ($levels[$row['outcome']->scaleLevelId] ?? null),
                    'domains' => $domains,
                ];
            }

            ksort($rows);

            return $rows;
        });
    }

    /**
     * A classificação do elemento (ADR-0022) por aluno.
     *
     * @return array<int, string|null>
     */
    protected function elementClassifications(Instrument $instrument): array
    {
        return $this->inTenant(function () use ($instrument): array {
            $instrument = Instrument::whereKey($instrument->id)->with('items.domainAllocations')->firstOrFail();
            $enrollments = Enrollment::where('class_id', $instrument->class_id)->orderBy('class_number')->get();
            $scores = StudentItemScore::where('instrument_id', $instrument->id)->get();
            // O mesmo caminho de «Avaliações» (InstrumentController): com o contexto, para o ajuste do bónus.
            $summary = app(InstrumentPointsSummary::class)->forInstrument($instrument, $enrollments, $scores, new InstrumentResultsContext($instrument), InstrumentPointsSummary::profileDomainIdsOf($instrument));
            $out = [];

            foreach ($enrollments as $enrollment) {
                $out[(int) $enrollment->class_number] = $summary[$enrollment->id]['percent_exact'] ?? null;
            }

            return $out;
        });
    }

    /** @return list<array<string, mixed>> todas as pontuações, linha a linha */
    protected function scoresDump(): array
    {
        return DB::table('student_item_scores')->orderBy('id')
            ->get(['id', 'enrollment_id', 'instrument_item_id', 'result_state', 'points_earned', 'lock_version'])
            ->map(fn ($row): array => (array) $row)->all();
    }

    /** @return list<array<string, mixed>> */
    protected function allocationsDump(?int $instrumentId = null): array
    {
        $query = DB::table('item_domain_allocations')
            ->join('instrument_items', 'instrument_items.id', '=', 'item_domain_allocations.instrument_item_id')
            ->orderBy('instrument_items.instrument_id')->orderBy('instrument_items.code')->orderBy('item_domain_allocations.domain_id');

        if ($instrumentId !== null) {
            $query->where('instrument_items.instrument_id', $instrumentId);
        }

        return $query->get(['instrument_items.instrument_id', 'instrument_items.code', 'item_domain_allocations.domain_id', 'item_domain_allocations.allocation_percent'])
            ->map(fn ($row): array => (array) $row)->all();
    }

    /**
     * Edita o perfil (abre/atualiza o rascunho) e ativa a nova versão.
     *
     * @param  list<array{name: string, weight: int|float|string}>  $domains
     */
    protected function newVersion(array $domains, ?AssessmentProfile $profile = null): AssessmentProfileVersion
    {
        return $this->inTenant(function () use ($domains, $profile): AssessmentProfileVersion {
            $profile = AssessmentProfile::whereKey(($profile ?? $this->profile)->id)->firstOrFail();

            app(ProfileBuilder::class)->update(
                $profile,
                ['subject_id' => $profile->subject_id, 'name' => $profile->name, 'description' => $profile->description, 'academic_year_id' => $profile->academic_year_id],
                $profile->currentVersion?->scale_id ?? Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                $domains,
                ['8.º'],
            );

            return app(ActivateProfileVersion::class)->activate($profile->refresh()->draftVersion(), $this->teacher);
        });
    }

    protected function migrate(AssessmentProfileVersion $version, ?SchoolClass $class = null): void
    {
        $this->inTenant(fn () => app(MigrateClassProfile::class)->migrate($this->freshClass($class), $version, 'Auditoria: reformulação dos critérios.', $this->teacher));
    }

    /** @param array<int, int|null> $mapping */
    protected function reassociate(array $mapping, ?SchoolClass $class = null): mixed
    {
        return $this->inTenant(fn () => app(ReassociateClassDomains::class)->apply($this->freshClass($class), $mapping, 'Auditoria: reassociação.', $this->teacher));
    }

    protected function domainIdByName(string $name): int
    {
        return $this->inTenant(fn (): int => Domain::where('name', $name)->firstOrFail()->id);
    }

    /**
     * Exemplo A, pelo caminho que existe hoje: nova versão (Leitura + Educação Literária
     * fundidas num domínio novo a 30 %, Escrita a 30 %), migração da turma e
     * reassociação dos dois domínios retirados ao novo.
     *
     * @return array{version: AssessmentProfileVersion, intermediate: array<int, array<string, mixed>>, record: mixed}
     */
    protected function fuseExampleA(?SchoolClass $class = null): array
    {
        $version = $this->newVersion([
            ['name' => 'Oralidade', 'weight' => 20],
            ['name' => 'Leitura e Educação Literária', 'weight' => 30],
            ['name' => 'Gramática', 'weight' => 20],
            ['name' => 'Escrita', 'weight' => 30],
        ]);
        $this->migrate($version, $class);
        $intermediate = $this->periodResults($class);
        $d = $this->domainIds();
        $lel = $this->domainIdByName('Leitura e Educação Literária');
        $record = $this->reassociate([$d['LE'] => $lel, $d['EL'] => $lel], $class);

        return ['version' => $version, 'intermediate' => $intermediate, 'record' => $record];
    }

    /** Regista as observações de um cenário (para o relatório), se AUDIT_OUT estiver definido. */
    protected function record(string $scenario, array $data): void
    {
        $dir = getenv('AUDIT_OUT');

        if ($dir === false || $dir === '') {
            return;
        }

        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($dir.DIRECTORY_SEPARATOR.$scenario.'.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
