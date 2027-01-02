<?php

namespace Tests\Feature\Demo;

use App\Models\AcademicYear;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Support\Demo\DemoScenario;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Demo\Concerns\EnablesDemoClass;
use Tests\TestCase;

/**
 * As duas garantias da turma de demonstração, sobre uma conta que JÁ TRABALHA
 * (a turma «7.º A» do DemoDataSeeder, com classificações e um momento
 * consolidado):
 *
 *  1. SEPARAÇÃO TOTAL. Os dados fictícios nunca entram na base de dados — vivem
 *     só no cenário e no snapshot versionados —, por isso nenhuma superfície
 *     real (listas, estatísticas, exportações, cópias, agregados institucionais,
 *     relatórios, entradas da IA), que lê sempre da base de dados, os pode ver.
 *     E nenhum dado real entra na demonstração: as páginas e o recálculo não
 *     trazem nomes, turmas nem identificadores reais, de nenhuma organização.
 *  2. SAIR SEM CONSEQUÊNCIAS. Percorrer a demonstração inteira, recalcular
 *     livremente e sair deixa TODAS as tabelas byte a byte como estavam —
 *     as turmas reais, os momentos consolidados, a auditoria e a utilização
 *     incluídas. Não há nada da demonstração para apagar, por isso «sair» e
 *     «ocultar» não apagam nada. A única escrita possível é a ponte D13 («Usar
 *     este perfil como ponto de partida»): um perfil REAL em rascunho, só com
 *     confirmação expressa, coberta pelo DemoProfileFromDemoTest.
 */
class DemoRealDataSeparationTest extends TestCase
{
    use EnablesDemoClass, RefreshDatabase;

    /** @var list<string> */
    private const DEMO_PAGES = [
        '/demonstracao/pauta',
        '/demonstracao/dominios',
        '/demonstracao/avaliacao',
        '/demonstracao/evolucao',
        '/demonstracao/reuniao',
    ];

    /**
     * Os únicos ficheiros fora das pastas da demonstração que lhe podem tocar:
     * a porta (chave, alias, rotas, props partilhadas, entrada do menu), o limite do recálculo e
     * o gerador. Nenhum serviço de relatórios, exportações, cópias, estatísticas,
     * agregados ou IA.
     *
     * @var list<string>
     */
    private const ALLOWED_OUTSIDE_DEMO = [
        'app/Console/Commands/BuildDemoSnapshot.php',
        'app/Http/Middleware/HandleInertiaRequests.php',
        'app/Http/Middleware/RequireDemoClass.php',
        'app/Providers/AppServiceProvider.php',
        // A ligação permanente do menu (0.335.10): só pergunta a chave, pela porta
        // (RequireDemoClass::enabled()), para não mostrar a entrada com a demonstração desligada.
        'app/Support/Navigation/NavigationBuilder.php',
        // Backoffice > Funcionalidades: só pergunta se a chave está ligada (pela porta) e diz o nome
        // da variável a quem administra; não lê nada da demonstração.
        'app/Support/FeatureCatalog/FeatureStatusResolver.php',
    ];

    /**
     * As únicas tabelas que a ponte D13 pode escrever: o perfil em rascunho, a
     * versão, os domínios do perfil (e os da disciplina, quando são novos), o ano
     * de escolaridade e o registo de auditoria da criação de perfis.
     *
     * @var list<string>
     */
    private const D13_TABLES = [
        'assessment_profile_grade_levels',
        'assessment_profile_versions',
        'assessment_profiles',
        'audit_events',
        'domains',
        'profile_version_domains',
    ];

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    #[Test]
    public function the_fixture_is_an_account_that_already_works_with_a_consolidated_moment(): void
    {
        $this->consolidateAMoment();

        $this->asTenant($this->teacher, function (): void {
            $this->assertSame(1, SchoolClass::query()->where('label', '7.º A')->count());
            $this->assertSame(1, AssessmentMoment::query()->where('status', AssessmentMomentStatus::Valid)->count());
        });
    }

    #[Test]
    public function the_whole_demo_with_free_recalculation_and_exit_leaves_every_table_exactly_as_it_was(): void
    {
        $this->consolidateAMoment();
        $moment = $this->asTenant($this->teacher, fn (): AssessmentMoment => AssessmentMoment::query()->firstOrFail());
        $before = $this->everyTable();

        $this->walkTheWholeDemoAndLeave($this->teacher);

        $this->assertSame($before, $this->everyTable(), 'A demonstração mudou alguma tabela.');
        // O momento consolidado continua o mesmo, com o mesmo conteúdo congelado.
        $this->asTenant($this->teacher, function () use ($moment): void {
            $again = AssessmentMoment::query()->firstOrFail();
            $this->assertSame($moment->getAttributes(), $again->getAttributes());
        });
    }

    #[Test]
    public function the_d13_bridge_writes_only_the_profile_tables_and_nothing_of_the_real_classes(): void
    {
        $this->consolidateAMoment();
        [$year, $subject] = $this->asTenant($this->teacher, function (): array {
            $class = SchoolClass::query()->where('label', '7.º A')->firstOrFail();

            return [(int) $class->academic_year_id, (int) $class->subject_id];
        });
        $this->walkTheWholeDemoAndLeave($this->teacher);
        $before = $this->everyTable();

        $this->actingAs($this->teacher)->post('/demonstracao/perfil', [
            'name' => 'Português – 7.º ano (ponto de partida)',
            'academic_year_id' => $year,
            'subject_id' => $subject,
            'grade_level' => '7.º',
            'confirmed' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $after = $this->everyTable();
        $changed = array_keys(array_filter($after, fn (string $hash, string $table): bool => ($before[$table] ?? null) !== $hash, ARRAY_FILTER_USE_BOTH));
        sort($changed);

        $this->assertContains('assessment_profiles', $changed, 'A ponte devia ter criado o perfil em rascunho.');
        $this->assertSame([], array_values(array_diff($changed, self::D13_TABLES)), 'A ponte D13 escreveu fora das tabelas do perfil.');
    }

    #[Test]
    public function no_fictitious_record_reaches_the_database_so_no_real_surface_can_show_it(): void
    {
        $this->walkTheWholeDemoAndLeave($this->teacher);

        $dump = json_encode($this->everyTableRows(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('fictício', $dump);
        $this->assertStringNotContainsString('7.º X', $dump);

        foreach (DemoScenario::load()->data['students'] as $student) {
            $name = trim(str_replace('(fictício)', '', (string) $student['name']));
            $this->assertStringNotContainsString($name, $dump, "O aluno fictício «{$name}» chegou à base de dados.");
        }
    }

    #[Test]
    public function the_fictitious_students_are_marked_as_such_in_the_scenario(): void
    {
        $students = DemoScenario::load()->data['students'];

        $this->assertCount(24, $students);

        foreach ($students as $student) {
            $this->assertStringEndsWith('(fictício)', (string) $student['name']);
        }
    }

    #[Test]
    public function no_real_data_enters_the_demo_pages_or_the_recalculation(): void
    {
        $this->consolidateAMoment();
        [$other, $otherClass] = $this->anotherOrganizationWithAClass();
        $real = $this->realMarkers($otherClass);

        foreach ([$this->teacher, $other] as $teacher) {
            foreach (self::DEMO_PAGES as $url) {
                $props = $this->pageOwnProps($this->actingAs($teacher)->get($url)->assertOk());
                $this->assertNoMarker($real, $props, $url);
            }

            $recalculation = (string) $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->recalculation())->assertOk()->getContent();
            $this->assertNoMarker($real, $recalculation, 'recalcular');
        }
    }

    #[Test]
    public function the_demo_is_the_same_for_every_organization_and_reads_none_of_them(): void
    {
        [$other] = $this->anotherOrganizationWithAClass();

        foreach (self::DEMO_PAGES as $url) {
            $mine = $this->pageOwnProps($this->actingAs($this->teacher)->get($url)->assertOk());
            $theirs = $this->pageOwnProps($this->actingAs($other)->get($url)->assertOk());

            // Por JSON: as células vazias são objetos, e `assertSame` compararia a instância.
            $this->assertSame($this->canonicalJson($mine), $this->canonicalJson($theirs), "{$url} depende da organização.");
        }

        $mine = $this->actingAs($this->teacher)->postJson('/demonstracao/recalcular', $this->recalculation())->assertOk()->json('sheet');
        $theirs = $this->actingAs($other)->postJson('/demonstracao/recalcular', $this->recalculation())->assertOk()->json('sheet');
        $this->assertSame($this->canonicalJson($mine), $this->canonicalJson($theirs), 'O recálculo depende da organização.');
    }

    #[Test]
    public function the_profile_offer_lists_only_the_destinations_of_the_current_organization(): void
    {
        [$other, $otherClass] = $this->anotherOrganizationWithAClass();
        $otherYear = $this->asTenant($other, fn (): AcademicYear => AcademicYear::query()->findOrFail($otherClass->academic_year_id));

        // O diálogo pede a prop opcional por recarga parcial (como no DemoProfileFromDemoTest).
        $reloaded = null;
        $this->actingAs($this->teacher)->get('/demonstracao/pauta')->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$reloaded): void {
                $page->reloadOnly('profileStarter', function (AssertableInertia $reload) use (&$reloaded): void {
                    $reloaded = $reload;
                });
            });
        $this->assertInstanceOf(AssertableInertia::class, $reloaded, 'A recarga parcial devia trazer a oferta.');

        $offer = '';
        $reloaded->where('profileStarter', function (Collection $starter) use (&$offer): bool {
            $offer = json_encode($starter->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            return true;
        });
        $this->assertNotSame('', $offer);
        $this->assertStringNotContainsString((string) $otherYear->label, $offer);
        $this->assertStringNotContainsString('Disciplina Real B', $offer);
    }

    #[Test]
    public function no_real_surface_service_depends_on_the_demo(): void
    {
        $offenders = [];

        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            $path = str_replace('\\', '/', substr($file->getRealPath(), strlen(base_path()) + 1));

            if (str_contains($path, '/Demo/') || in_array($path, self::ALLOWED_OUTSIDE_DEMO, true)) {
                continue;
            }

            $source = $file->getContents();

            if (preg_match('/\\\\Demo\\\\|resources\/demo|demo_class_enabled|RequireDemoClass/', $source) === 1) {
                $offenders[] = $path;
            }
        }

        $this->assertSame([], $offenders, 'Código fora da demonstração passou a depender dela.');
    }

    // ------------------------------------------------------------- apoio

    private function consolidateAMoment(): void
    {
        [$class, $period] = $this->asTenant($this->teacher, function (): array {
            $class = SchoolClass::query()->where('label', '7.º A')->firstOrFail();

            return [$class, $class->academicYear->periods()->where('sequence', 1)->firstOrFail()];
        });

        $label = $this->asTenant($this->teacher, fn (): string => app(CaptureEvaluationSheet::class)->suggestedLabel($period));

        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar", [
            'moment_label' => $label,
            'effective_at' => $period->starts_on->copy()->addDays(30)->toDateString(),
            'scope' => 'period',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    /**
     * Tudo o que o professor pode fazer na demonstração, e sair pela faixa
     * («Sair da demonstração» leva ao Painel).
     */
    private function walkTheWholeDemoAndLeave(User $teacher): void
    {
        $snapshot = json_decode((string) file_get_contents(base_path('resources/demo/portugues-7.v1.snapshot.json')), true);

        $this->actingAs($teacher)->get('/demonstracao')->assertRedirect('/demonstracao/pauta');

        foreach (self::DEMO_PAGES as $url) {
            $this->actingAs($teacher)->get($url)->assertOk();
        }

        foreach ($snapshot['variations'] as $variation) {
            $this->actingAs($teacher)->get('/demonstracao/pauta?variacao='.$variation['key'])->assertOk();
            $this->actingAs($teacher)->get('/demonstracao/dominios?variacao='.$variation['key'])->assertOk();
        }

        foreach ($snapshot['experiences']['progress'] as $student) {
            $this->actingAs($teacher)->get('/demonstracao/evolucao?aluno='.$student['key'])->assertOk();
        }

        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->recalculation())->assertOk();
        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->recalculation([
            'cells' => [
                ['instrument' => 'opin', 'student' => 's3', 'item' => 'E1', 'state' => 'absent'],
                ['instrument' => 'final', 'student' => 's9', 'item' => 'Q1', 'state' => 'not_applicable'],
                ['instrument' => 'final', 'student' => 's10', 'item' => 'Q1', 'state' => 'pending'],
            ],
        ]))->assertOk();
        // Um pedido recusado também não deixa rasto.
        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', ['scenario' => 'outro'])->assertUnprocessable();

        // «Sair da demonstração».
        $this->actingAs($teacher)->get('/dashboard')->assertOk();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function recalculation(array $overrides = []): array
    {
        return [
            'scenario' => 'portugues-7',
            'cells' => [
                ['instrument' => 'opin', 'student' => 's2', 'item' => 'E1', 'state' => 'assessed', 'points' => 19],
                ['instrument' => 'final', 'student' => 's7', 'item' => 'Q1', 'state' => 'assessed', 'points' => 21.5],
            ],
            'weights' => ['ORALIDADE' => 10, 'LEITURA' => 30, 'EDUCACAOLITERARIA' => 20, 'ESCRITA' => 25, 'GRAMATICA' => 15],
            ...$overrides,
        ];
    }

    /**
     * Uma segunda organização, com uma turma, uma disciplina e um aluno reais.
     *
     * @return array{User, SchoolClass}
     */
    private function anotherOrganizationWithAClass(): array
    {
        $other = User::factory()->create(['name' => 'Professor Real B']);
        $organization = $other->personalOrganization();
        $this->assertInstanceOf(Organization::class, $organization);

        $class = $this->asTenant($other, function () use ($organization, $other): SchoolClass {
            $year = AcademicYear::factory()->recycle($organization)->create(['status' => 'active', 'label' => '2031/2032']);
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Disciplina Real B']);
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
                'label' => '9.º Z Real B',
            ]);
            $class->teachers()->attach($other, ['role' => 'owner']);

            return $class;
        });

        return [$other, $class];
    }

    /**
     * O que identifica os dados reais: os nomes dos alunos e das turmas do
     * DemoDataSeeder, os ULID das turmas e dos alunos e a turma da outra
     * organização.
     *
     * @return list<string>
     */
    private function realMarkers(SchoolClass $otherClass): array
    {
        $mine = $this->asTenant($this->teacher, function (): array {
            $markers = [];

            foreach (SchoolClass::query()->get() as $class) {
                $markers[] = (string) $class->label;
                $markers[] = (string) $class->ulid;

                foreach ($class->enrollments()->with('student.identity')->get() as $enrollment) {
                    $markers[] = (string) $enrollment->student->identity?->display_name;
                    $markers[] = (string) $enrollment->student->pseudonym_code;
                }
            }

            foreach (AssessmentMoment::query()->get() as $moment) {
                $markers[] = (string) $moment->ulid;
            }

            return $markers;
        });

        $markers = [...$mine, (string) $otherClass->label, (string) $otherClass->ulid, 'Disciplina Real B'];

        return array_values(array_unique(array_filter($markers, fn (string $marker): bool => mb_strlen($marker) >= 4)));
    }

    /**
     * @param  list<string>  $markers
     * @param  array<string, mixed>|string  $payload
     */
    private function assertNoMarker(array $markers, array|string $payload, string $where): void
    {
        $text = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($markers);

        foreach ($markers as $marker) {
            $this->assertStringNotContainsString($marker, $text, "Um dado real («{$marker}») entrou na demonstração em {$where}.");
        }
    }

    /**
     * As props da página SEM a moldura comum a todas as páginas autenticadas
     * (utilizador, navegação, seletor de anos): só o que a demonstração entrega.
     *
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function pageOwnProps(TestResponse $response): array
    {
        /** @var array{props: array<string, mixed>} $page */
        $page = $response->viewData('page');
        $frame = $this->pageFrameKeys();

        return array_diff_key($page['props'], array_flip($frame));
    }

    /** @var list<string>|null */
    private ?array $frameKeys = null;

    /**
     * @return list<string>
     */
    private function pageFrameKeys(): array
    {
        if ($this->frameKeys === null) {
            /** @var array{props: array<string, mixed>} $page */
            $page = $this->actingAs($this->teacher)->get('/settings/profile')->assertOk()->viewData('page');
            $this->frameKeys = array_keys($page['props']);
        }

        return $this->frameKeys;
    }

    private function canonicalJson(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Uma impressão de cada tabela, linha a linha, independente da ordem.
     *
     * @return array<string, string>
     */
    private function everyTable(): array
    {
        return array_map(fn (array $rows): string => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)), $this->everyTableRows());
    }

    /**
     * @return array<string, list<string>>
     */
    private function everyTableRows(): array
    {
        // Só as tabelas DESTA base: em MySQL, sem esquema, o getTables() lista todos
        // os visíveis (as bases dos outros processos do paratest incluídas).
        $connection = DB::connection();
        $schema = $connection->getDriverName() === 'mysql' ? $connection->getDatabaseName() : null;
        $tables = array_values(array_unique(array_column(Schema::getTables($schema), 'name')));
        sort($tables);
        $rows = [];

        foreach ($tables as $table) {
            if (str_starts_with((string) $table, 'sqlite_')) {
                continue;
            }

            $encoded = DB::table((string) $table)->get()
                ->map(fn (object $row): string => json_encode((array) $row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
                ->all();
            sort($encoded);
            $rows[(string) $table] = $encoded;
        }

        $this->assertGreaterThan(50, count($rows), 'A impressão devia cobrir o esquema inteiro.');

        return $rows;
    }

    /**
     * @template TValue
     *
     * @param  callable(): TValue  $callback
     * @return TValue
     */
    private function asTenant(User $user, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($user->personalOrganization(), $callback);
    }
}
