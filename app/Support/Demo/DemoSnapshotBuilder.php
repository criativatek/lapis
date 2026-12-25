<?php

namespace App\Support\Demo;

use App\Actions\Organizations\CreatePersonalOrganization;
use App\Domain\Assessment\CalculationEngine;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\ClassTeachingStartReason;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\ScaleLevel;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\CompleteCorrection;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Assessment\InstrumentEligibility;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\RecordScores;
use App\Services\Classes\ClassTeachingHistory;
use App\Services\StudentEnrollmentService;
use App\Support\Assessment\DomainColorPalette;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * O gerador do snapshot da turma de demonstração (arquitetura C: UM só motor).
 *
 * Semeia o cenário fictício pelos SERVIÇOS REAIS de escrita (ProfileBuilder,
 * ActivateProfileVersion, StudentEnrollmentService, InstrumentBuilder,
 * RecordScores, CompleteCorrection) e lê-o pelos SERVIÇOS REAIS de leitura
 * (BuildEvaluationSheet, que usa o ClassResultsCalculator, o motor e o
 * ScaleProposalResolver). Não há aqui uma única fórmula: nenhuma percentagem,
 * nenhum nível e nenhuma proposta é calculada por esta classe. Se o motor
 * mudar, o snapshot muda — e a CI obriga a regenerá-lo conscientemente.
 *
 * TUDO ACONTECE NUMA SQLITE EM MEMÓRIA criada para cada execução
 * (DemoGeneratorConnection), com a guarda verificada antes de escrever. O
 * relógio, os ULID e os UUID ficam fixos enquanto corre, para o resultado ser
 * byte a byte o mesmo em qualquer máquina; a fila, o correio, a cache e o HTTP
 * ficam desligados, para nada sair daqui. No fim tudo é reposto e a base deixa
 * de existir.
 */
class DemoSnapshotBuilder
{
    /** O «hoje» da demonstração: o fim do 1.º período fictício. */
    public const FROZEN_NOW = '2026-12-18 17:00:00';

    public const SCHEMA = 2;

    /** Uma execução sem experiências (só a pauta). */
    public const EXPERIENCES_NONE = 'none';

    /** Só a análise dos elementos (experiência A), para as variações. */
    public const EXPERIENCES_ANALYSIS = 'analysis';

    /** As três experiências, para o exemplo original. */
    public const EXPERIENCES_ALL = 'all';

    private int $ulidSequence = 0;

    private int $uuidSequence = 0;

    /**
     * @return array<string, mixed>
     */
    public function build(DemoScenario $scenario): array
    {
        return $this->withinGeneratorDatabase(fn (): array => $this->assemble($scenario));
    }

    /**
     * Uma variação NÃO PUBLICADA, para testes de regressão: o mesmo gerador, a
     * mesma SQLite em memória isolada, mas o resultado não entra no snapshot
     * nem nas páginas. Devolve a pauta do cenário original e a da variação.
     *
     * @param  array<string, mixed>  $variation
     * @return array{original: array<string, mixed>, variation: array<string, mixed>, student_keys: array<string, string>}
     */
    public function unpublishedVariation(DemoScenario $scenario, array $variation): array
    {
        return $this->withinGeneratorDatabase(function () use ($scenario, $variation): array {
            $original = $this->run($scenario->data, withElements: true);
            $changed = $this->run($scenario->withVariation($variation), withElements: true);

            return ['original' => $original['sheet'], 'variation' => $changed['sheet'], 'student_keys' => $original['student_keys']];
        });
    }

    /**
     * Várias variações NÃO PUBLICADAS de uma vez (para o teste de paridade do
     * recálculo livre): o mesmo gerador e a mesma SQLite em memória isolada, uma
     * transação revertida por variação, sem pagar uma migração por cada uma.
     * Devolve a pauta de cada variação e os elementos (com as classificações por
     * registar que o `InstrumentCompleteness` real conta), pela mesma ordem.
     *
     * @param  list<array<string, mixed>>  $variations
     * @return list<array{sheet: array<string, mixed>, instruments: list<array<string, mixed>>}>
     */
    public function unpublishedVariations(DemoScenario $scenario, array $variations): array
    {
        return $this->withinGeneratorDatabase(function () use ($scenario, $variations): array {
            $results = [];

            foreach ($variations as $variation) {
                $result = $this->run($scenario->withVariation($variation), withElements: true);
                $results[] = ['sheet' => $result['sheet'], 'instruments' => $result['instruments']];
            }

            return $results;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function assemble(DemoScenario $scenario): array
    {
        $canonical = $this->run($scenario->data, withElements: true, experiences: self::EXPERIENCES_ALL);
        $variations = [];

        foreach ((array) ($scenario->data['variations'] ?? []) as $variation) {
            // As variações sem a lista de elementos por domínio: a pauta original já a
            // mostra, e o snapshot não precisa de a repetir três vezes.
            $result = $this->run($scenario->withVariation($variation), withElements: false, experiences: self::EXPERIENCES_ANALYSIS);
            $variations[] = [
                'key' => $variation['key'],
                'title' => $variation['title'],
                'summary' => $variation['summary'] ?? null,
                'changes' => $variation['changes'] ?? [],
                'domains' => $result['domains'],
                'instruments' => $result['instruments'],
                'sheet' => $result['sheet'],
                // A análise dos mesmos elementos com o exemplo aplicado: é aqui que
                // se vê a estatística oficial aparecer quando a correção é concluída.
                'analyses' => $result['experiences']['analyses'],
            ];
        }

        $example = $scenario->data['teacher_decision_example'] ?? null;

        return [
            'schema' => self::SCHEMA,
            'generator' => 'lapis:demo:build',
            'engine_version' => CalculationEngine::VERSION,
            'scenario' => [
                'key' => $scenario->data['key'],
                'fingerprint' => $scenario->fingerprint(),
            ],
            'notice' => $scenario->data['notice'] ?? null,
            'class' => [
                'label' => $scenario->data['label'],
                'subject' => $scenario->data['subject']['name'],
                'grade_level' => $scenario->data['grade_level'],
                'academic_year' => $scenario->data['academic_year']['label'],
                'period' => $scenario->data['period']['label'],
            ],
            'rules' => $canonical['rules'],
            'scale' => $canonical['scale'],
            'domains' => $canonical['domains'],
            'students' => array_map(fn (array $student): array => [
                'key' => $student['key'],
                'number' => $student['number'],
                'name' => $student['name'],
                'enrolled_on' => $student['enrolled_on'],
            ], $scenario->data['students']),
            'student_keys' => $canonical['student_keys'],
            'instruments' => $canonical['instruments'],
            'sheet' => $canonical['sheet'],
            'teacher_decision_example' => $example,
            'experiences' => $canonical['experiences'],
            'variations' => $variations,
            // O que o recálculo livre precisa de saber da base de dados e não
            // pode adivinhar: ver DemoCalculationFrame.
            'calculation' => $canonical['calculation'],
        ];
    }

    /**
     * Uma execução completa — semear e ler — sobre a base acabada de migrar.
     *
     * Cada cenário (o original e cada variação) corre numa TRANSAÇÃO REVERTIDA
     * no fim: a seguinte começa exatamente do mesmo estado (os mesmos
     * identificadores, a mesma sequência de ULID), sem pagar outra migração.
     * O mesmo mecanismo que os testes da aplicação usam.
     *
     * @param  array<string, mixed>  $scenario
     * @return array<string, mixed>
     */
    private function run(array $scenario, bool $withElements, string $experiences = self::EXPERIENCES_NONE): array
    {
        DemoGeneratorConnection::assertIsolated(DB::getDefaultConnection());
        $this->ulidSequence = 0;
        $this->uuidSequence = 0;
        DB::beginTransaction();

        try {
            $teacher = User::query()->create([
                'name' => 'Docente fictício',
                'email' => 'demonstracao@lapis.invalid',
                'password' => Str::random(40),
            ]);
            $organization = app(CreatePersonalOrganization::class)->create($teacher);

            return app(CurrentOrganization::class)->runFor($organization, fn (): array => $this->seedAndRead($scenario, $teacher, $withElements, $experiences));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withinGeneratorDatabase(callable $callback): mixed
    {
        $previous = [
            'database.default' => config('database.default'),
            'cache.default' => config('cache.default'),
            'queue.default' => config('queue.default'),
            'mail.default' => config('mail.default'),
            'broadcasting.default' => config('broadcasting.default'),
        ];
        $previousDefaultConnection = DB::getDefaultConnection();

        try {
            $connection = DemoGeneratorConnection::open();

            config([
                'database.default' => $connection,
                'cache.default' => 'array',
                'queue.connections.lapis_demo_generator_null' => ['driver' => 'null'],
                'queue.default' => 'lapis_demo_generator_null',
                'mail.default' => 'array',
                'broadcasting.default' => 'null',
            ]);
            DB::setDefaultConnection($connection);

            // A guarda, outra vez, já com a ligação por omissão trocada: daqui
            // para a frente todos os modelos escrevem nela, e só nela.
            DemoGeneratorConnection::assertIsolated(DB::getDefaultConnection());

            Http::preventStrayRequests();
            Carbon::setTestNow(CarbonImmutable::parse(self::FROZEN_NOW, 'Europe/Lisbon'));
            CarbonImmutable::setTestNow(CarbonImmutable::parse(self::FROZEN_NOW, 'Europe/Lisbon'));
            Str::createUlidsUsing(function (): Ulid {
                $this->ulidSequence++;

                return Ulid::fromBinary(str_pad(pack('J', $this->ulidSequence), 16, "\0", STR_PAD_LEFT));
            });
            Str::createUuidsUsing(function () {
                $this->uuidSequence++;

                return Uuid::fromString(sprintf('00000000-0000-4000-8000-%012d', $this->uuidSequence));
            });

            Artisan::call('migrate', ['--database' => $connection, '--force' => true]);
            Artisan::call('db:seed', ['--class' => ReferenceDataSeeder::class, '--database' => $connection, '--force' => true]);

            DemoGeneratorConnection::assertIsolated(DB::getDefaultConnection());

            return $callback();
        } finally {
            Str::createUlidsNormally();
            Str::createUuidsNormally();
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
            Http::allowStrayRequests();
            config($previous);
            DB::setDefaultConnection($previousDefaultConnection);
            DemoGeneratorConnection::close();
            // O que os serviços memorizaram sobre a organização fictícia não pode
            // sobreviver ao fim do gerador e ser lido por quem venha a seguir.
            app(Entitlements::class)->flush();
        }
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return array<string, mixed>
     */
    private function seedAndRead(array $scenario, User $teacher, bool $withElements, string $experiences): array
    {
        $year = AcademicYear::query()->create([
            'label' => $scenario['academic_year']['label'],
            'starts_on' => $scenario['academic_year']['starts_on'],
            'ends_on' => $scenario['academic_year']['ends_on'],
            'status' => 'active',
            'country_code' => 'PT',
        ]);
        $period = AcademicPeriod::query()->create([
            'academic_year_id' => $year->id,
            'label' => $scenario['period']['label'],
            'kind' => 'term',
            'sequence' => 1,
            'starts_on' => $scenario['period']['starts_on'],
            'ends_on' => $scenario['period']['ends_on'],
            'status' => 'open',
        ]);
        $subject = Subject::query()->create(['code' => $scenario['subject']['code'], 'name' => $scenario['subject']['name']]);
        $scale = Scale::query()->whereNull('organization_id')->where('name', $scenario['scale'])->firstOrFail();

        $profile = app(ProfileBuilder::class)->create(
            [
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
                'name' => $scenario['subject']['name'].' – '.$scenario['grade_level'].' ano (exemplo fictício)',
                'description' => $scenario['notice'] ?? null,
            ],
            (int) $scale->id,
            $this->profileDomains($scenario['domains']),
            [$scenario['grade_level']],
        );
        $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $teacher);

        $class = SchoolClass::query()->create([
            'academic_year_id' => $year->id,
            'subject_id' => $subject->id,
            'label' => $scenario['label'],
            'grade_level' => $scenario['grade_level'],
            'status' => 'active',
            'assessment_profile_version_id' => $version->id,
        ]);
        app(ClassTeachingHistory::class)->starting(
            ClassTeachingStartReason::ClassCreated,
            $teacher,
            fn () => $class->teachers()->attach($teacher, ['role' => 'owner']),
        );

        /** @var array<string, Enrollment> $enrollments */
        $enrollments = [];
        foreach ($scenario['students'] as $student) {
            $enrollments[$student['key']] = app(StudentEnrollmentService::class)->enrollNew($class, [
                'name' => $student['name'],
                'class_number' => $student['number'],
                'enrolled_on' => $student['enrolled_on'],
            ]);
        }

        $domainIds = [];
        foreach ($version->domains()->with('domain')->get() as $versionDomain) {
            $domainIds[$versionDomain->domain->code] = (int) $versionDomain->domain_id;
        }

        /** @var array<string, Instrument> $instruments */
        $instruments = [];
        foreach ($scenario['instruments'] as $specification) {
            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $period->id,
                'instrument_type_id' => InstrumentType::query()->whereNull('organization_id')->where('code', $specification['type'])->firstOrFail()->id,
                'title' => $specification['title'],
                'applied_on' => $specification['applied_on'],
                'status' => 'in_correction',
                'counts_toward_classification' => true,
                'purpose' => $specification['purpose'],
                'total_points' => array_sum(array_map(
                    fn (array $item): float => ($item['bonus'] ?? false) ? 0.0 : (float) $item['points'],
                    $specification['items'],
                )),
            ], $this->instrumentItems($specification['items'], $domainIds));

            $this->record($instrument, $scenario['cells'][$specification['key']] ?? [], $enrollments, $teacher);
            $instruments[$specification['key']] = $instrument;
        }

        // Concluir a correção de cada elemento pelo serviço real. Um elemento com
        // classificações por registar fica em correção — é o próprio serviço que
        // o recusa, e a mensagem dele é o que a demonstração mostra.
        $completion = [];
        foreach ($instruments as $key => $instrument) {
            try {
                app(CompleteCorrection::class)->complete($instrument->fresh() ?? $instrument, $teacher);
                $completion[$key] = null;
            } catch (Throwable $exception) {
                $completion[$key] = $exception->getMessage();
            }
        }

        $class = $class->fresh() ?? $class;
        $sheet = app(BuildEvaluationSheet::class)->for($class, $period, withElements: $withElements);

        $keyByEnrollment = [];
        foreach ($enrollments as $studentKey => $enrollment) {
            $keyByEnrollment[(string) $enrollment->id] = $studentKey;
        }

        $read = $this->experiences($experiences, (array) ($scenario['experiences'] ?? []), $class, $period, $sheet, $teacher, $instruments, $enrollments);

        return [
            'rules' => [
                'absence_mode' => $version->absence_mode,
                'rounding_mode' => $version->rounding_mode,
                'rounding_scale' => (int) $version->rounding_scale,
            ],
            'scale' => [
                'name' => $scale->name,
                'levels' => $scale->levels()->orderBy('sequence')->get()->map(fn (ScaleLevel $level): array => [
                    'code' => $level->code,
                    'label' => $level->label,
                    'sequence' => (int) $level->sequence,
                    'is_negative' => (bool) $level->is_negative,
                    'band_min_normalized' => $level->band_min_normalized === null ? null : (string) $level->band_min_normalized,
                    'band_max_normalized' => $level->band_max_normalized === null ? null : (string) $level->band_max_normalized,
                ])->values()->all(),
            ],
            'domains' => array_map(fn (array $domain): array => [
                'key' => (string) array_search($domain['domain_id'], $domainIds, true),
                'domain_id' => $domain['domain_id'],
                'name' => $domain['name'],
                'weight_percent' => $domain['weight_percent'],
            ], $sheet['domains']),
            'student_keys' => $keyByEnrollment,
            'instruments' => $this->instrumentSummaries($scenario, $instruments, $completion),
            'sheet' => [
                // As cores dos domínios pelo MESMO ponto que a pauta viva e a guardada usam.
                'domains' => DomainColorPalette::decorate($sheet['domains']),
                'students' => $sheet['students'],
                'scale' => $sheet['scale'],
            ],
            'experiences' => $read,
            'calculation' => DemoCalculationFrame::capture($class, $period, $version, $keyByEnrollment, $instruments, $domainIds),
        ];
    }

    /**
     * As experiências pedidas para esta execução, pelos serviços reais
     * (DemoExperiencesReader). A pauta usada pela preparação do fecho é a MESMA
     * que acabou de ser lida, antes de qualquer decoração — como no ecrã real.
     *
     * @param  array<string, mixed>  $configuration
     * @param  array{class_id: int, academic_period_id: int, scope: string, domains: list<array<string, mixed>>, students: list<array<string, mixed>>}  $sheet
     * @param  array<string, Instrument>  $instruments
     * @param  array<string, Enrollment>  $enrollments
     * @return array<string, mixed>|null
     */
    private function experiences(string $mode, array $configuration, SchoolClass $class, AcademicPeriod $period, array $sheet, User $teacher, array $instruments, array $enrollments): ?array
    {
        if ($mode === self::EXPERIENCES_NONE) {
            return null;
        }

        $reader = app(DemoExperiencesReader::class);
        $analyses = $reader->analyses(array_values(array_map('strval', (array) ($configuration['analysis'] ?? []))), $instruments);

        if ($mode === self::EXPERIENCES_ANALYSIS) {
            return ['analyses' => $analyses];
        }

        $studentKeys = array_values(array_map('strval', (array) ($configuration['progress'] ?? [])));
        $notes = (array) ($configuration['progress_notes'] ?? []);

        return [
            'analyses' => $analyses,
            'progress' => array_map(
                fn (array $row): array => ['note' => $notes[$row['key']] ?? null] + $row,
                $reader->progress($class, $studentKeys, $enrollments),
            ),
            'meeting' => $reader->meeting($class, $period, $sheet, $teacher),
            'plans' => $reader->plans(),
        ];
    }

    /**
     * Os domínios do cenário na forma que o ProfileBuilder recebe.
     *
     * @param  list<array<string, mixed>>  $domains
     * @return list<array{name: string, weight: float}>
     */
    private function profileDomains(array $domains): array
    {
        $profileDomains = [];

        foreach ($domains as $domain) {
            $profileDomains[] = ['name' => strval($domain['name']), 'weight' => floatval($domain['weight'])];
        }

        return $profileDomains;
    }

    /**
     * Os itens do cenário na forma que o InstrumentBuilder recebe.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, int>  $domainIds
     * @return list<array{code: string, label: string, points_possible: float, is_bonus: bool, domains: list<array{domain_id: int, allocation_percent: float}>}>
     */
    private function instrumentItems(array $items, array $domainIds): array
    {
        $instrumentItems = [];

        foreach ($items as $item) {
            $allocations = [];

            foreach ((array) $item['allocation'] as $domainKey => $percent) {
                $allocations[] = ['domain_id' => $domainIds[(string) $domainKey], 'allocation_percent' => floatval($percent)];
            }

            $instrumentItems[] = [
                'code' => strval($item['code']),
                'label' => strval($item['label']),
                'points_possible' => floatval($item['points']),
                'is_bonus' => (bool) ($item['bonus'] ?? false),
                'domains' => $allocations,
            ];
        }

        return $instrumentItems;
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @param  array<string, Instrument>  $instruments
     * @param  array<string, string|null>  $completion
     * @return list<array<string, mixed>>
     */
    private function instrumentSummaries(array $scenario, array $instruments, array $completion): array
    {
        $eligibility = app(InstrumentEligibility::class);
        $completeness = app(InstrumentCompleteness::class);
        $summaries = [];

        foreach ($scenario['instruments'] as $specification) {
            $instrument = $instruments[$specification['key']]->fresh() ?? $instruments[$specification['key']];
            $instrument->loadMissing('type');

            $summaries[] = [
                'key' => $specification['key'],
                'title' => $instrument->title,
                'type' => $instrument->type?->name,
                'applied_on' => $instrument->applied_on->toDateString(),
                'purpose' => $instrument->purpose,
                'is_diagnostic' => $eligibility->isDiagnostic($instrument),
                'counts' => $eligibility->contributesToAverages($instrument),
                'status' => $instrument->status->value,
                'status_label' => $instrument->status->label(),
                'pending' => $completeness->pendingCount($instrument),
                'completion_refused' => $completion[$specification['key']] ?? null,
                'items' => array_map(fn (array $item): array => [
                    'code' => $item['code'],
                    'label' => $item['label'],
                    'points' => $item['points'],
                    'bonus' => (bool) ($item['bonus'] ?? false),
                ], $specification['items']),
            ];
        }

        return $summaries;
    }

    /**
     * @param  array<string, array<string, mixed>>  $cellsByStudent
     * @param  array<string, Enrollment>  $enrollments
     */
    private function record(Instrument $instrument, array $cellsByStudent, array $enrollments, User $teacher): void
    {
        $items = $instrument->items->keyBy('code');
        $cells = [];

        foreach ($cellsByStudent as $studentKey => $row) {
            foreach ($row as $code => $value) {
                $base = ['enrollment_id' => $enrollments[$studentKey]->id, 'instrument_item_id' => $items[$code]->id];
                $cells[] = match ($value) {
                    'absent' => $base + ['result_state' => ResultState::Absent->value, 'state_reason' => 'Faltou (exemplo fictício).'],
                    'not_applicable' => $base + ['result_state' => ResultState::NotApplicable->value, 'state_reason' => 'Não aplicável (exemplo fictício).'],
                    default => $base + ['result_state' => ResultState::Assessed->value, 'points_earned' => (float) $value],
                };
            }
        }

        if ($cells !== []) {
            app(RecordScores::class)->save($instrument, $cells, $teacher);
        }
    }
}
