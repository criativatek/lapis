<?php

namespace Tests\Feature\Demo;

use App\Models\Module;
use App\Models\OrganizationModuleOverride;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Demo\Concerns\EnablesDemoClass;
use Tests\TestCase;

/**
 * As páginas `/demonstracao/*`: autenticadas, do lado das turmas da escola, e
 * SÓ LEITURA DE UM FICHEIRO. Abrir a demonstração não consulta dados
 * pedagógicos, não escreve nada, não lança trabalhos nem notificações, não
 * regista utilização e não mexe em contagens nem limites.
 */
class DemoClassRoutesTest extends TestCase
{
    use EnablesDemoClass, RefreshDatabase;

    /**
     * Tabelas com dados pedagógicos que um pedido à demonstração NUNCA pode ler.
     *
     * `academic_years` e `class_teachers` não estão aqui de propósito: são lidas
     * pela moldura comum a TODAS as páginas autenticadas (o seletor de anos e o
     * contador de pedidos de colaboração, em HandleInertiaRequests), e o teste
     * seguinte prova que a demonstração não lê nenhuma tabela além dessa moldura.
     *
     * @var list<string>
     */
    private const PEDAGOGICAL_TABLES = [
        'students', 'student_identities', 'enrollments', 'classes', 'class_groups',
        'instruments', 'instrument_items', 'instrument_item_domains', 'student_item_scores',
        'classifications', 'domain_appreciation_decisions', 'assessment_profiles', 'profile_versions',
        'assessment_profile_versions', 'profile_version_domains', 'domains', 'self_assessments',
        'evidence_records', 'reports', 'report_sections', 'interventions', 'lessons', 'subjects',
        'academic_periods', 'evaluation_sheet_snapshots', 'subject_participations',
    ];

    private function teacher(): User
    {
        return User::factory()->create();
    }

    #[Test]
    public function a_guest_is_sent_to_the_login(): void
    {
        $this->get('/demonstracao/pauta')->assertRedirect('/login');
        $this->get('/demonstracao/dominios')->assertRedirect('/login');
        $this->get('/demonstracao/avaliacao')->assertRedirect('/login');
        $this->get('/demonstracao/evolucao')->assertRedirect('/login');
        $this->get('/demonstracao/reuniao')->assertRedirect('/login');
    }

    #[Test]
    public function the_index_opens_the_sheet(): void
    {
        $this->actingAs($this->teacher())->get('/demonstracao')->assertRedirect('/demonstracao/pauta');
    }

    #[Test]
    public function the_sheet_page_serves_the_snapshot_as_it_is(): void
    {
        $snapshot = json_decode((string) file_get_contents(base_path('resources/demo/portugues-7.v1.snapshot.json')), true);

        $this->actingAs($this->teacher())
            ->get('/demonstracao/pauta')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('demo/EvaluationSheet')
                ->where('demoClass', $snapshot['class'])
                ->has('sheet.students', 24)
                ->has('domains', 5)
                ->where('variation', null)
                ->has('variations', count($snapshot['variations'])));
    }

    #[Test]
    public function a_precalculated_variation_is_chosen_by_its_key(): void
    {
        $snapshot = json_decode((string) file_get_contents(base_path('resources/demo/portugues-7.v1.snapshot.json')), true);
        $first = $snapshot['variations'][0];

        $this->actingAs($this->teacher())
            ->get('/demonstracao/pauta?variacao='.$first['key'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('demo/EvaluationSheet')
                ->where('variation.key', $first['key'])
                ->has('variation.sheet.students', 24));

        $this->actingAs($this->teacher())
            ->get('/demonstracao/dominios?variacao='.$first['key'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('demo/DomainResults')
                ->where('variation.key', $first['key']));
    }

    #[Test]
    public function the_three_experiences_serve_the_snapshot_as_it_is(): void
    {
        $snapshot = json_decode((string) file_get_contents(base_path('resources/demo/portugues-7.v1.snapshot.json')), true);
        $teacher = $this->teacher();

        $this->actingAs($teacher)->get('/demonstracao/avaliacao')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('demo/Assessment')
                ->where('analyses', $snapshot['experiences']['analyses'])
                ->where('variationAnalyses', null)
                ->where('plans', $snapshot['experiences']['plans']));

        $variation = $snapshot['variations'][0];
        $this->actingAs($teacher)->get('/demonstracao/avaliacao?variacao='.$variation['key'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('demo/Assessment')
                ->where('variationAnalyses', $variation['analyses']));

        $first = $snapshot['experiences']['progress'][0];
        $last = $snapshot['experiences']['progress'][count($snapshot['experiences']['progress']) - 1];
        $this->actingAs($teacher)->get('/demonstracao/evolucao')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('demo/StudentProgress')
                ->where('progress.key', $first['key'])
                ->has('progressStudents', count($snapshot['experiences']['progress'])));
        $this->actingAs($teacher)->get('/demonstracao/evolucao?aluno='.$last['key'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('demo/StudentProgress')
                ->where('progress', $last));

        $this->actingAs($teacher)->get('/demonstracao/reuniao')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('demo/Meeting')
                ->where('meeting', $snapshot['experiences']['meeting']));
    }

    #[Test]
    public function a_student_outside_the_experience_is_refused(): void
    {
        $this->actingAs($this->teacher())
            ->from('/demonstracao/evolucao')
            ->get('/demonstracao/evolucao?aluno=s1')
            ->assertRedirect('/demonstracao/evolucao')
            ->assertSessionHasErrors('aluno');
    }

    #[Test]
    public function the_pages_offer_no_action_that_writes(): void
    {
        $teacher = $this->teacher();

        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            foreach (['/demonstracao/pauta', '/demonstracao/avaliacao', '/demonstracao/evolucao', '/demonstracao/reuniao'] as $page) {
                $this->actingAs($teacher)->{$method}($page)->assertStatus(405);
            }
        }
    }

    #[Test]
    public function an_unknown_variation_is_refused(): void
    {
        $this->actingAs($this->teacher())
            ->from('/demonstracao/pauta')
            ->get('/demonstracao/pauta?variacao=inventada')
            ->assertRedirect('/demonstracao/pauta')
            ->assertSessionHasErrors('variacao');
    }

    #[Test]
    public function it_is_closed_to_an_organization_without_the_classes_module(): void
    {
        // O mecanismo ATUAL das turmas da escola: o módulo `classes`. Depois da
        // integração do Ensino Superior (#365) o grupo ganha o `school-class`, e
        // este ficheiro ganha o caso «professor só com unidades curriculares».
        $teacher = $this->teacher();
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $teacher->personalOrganization()?->getKey(),
            'module_id' => Module::query()->where('key', 'classes')->firstOrFail()->getKey(),
            'enabled' => false,
        ]);
        app(Entitlements::class)->flush();

        $this->actingAs($teacher)->get('/demonstracao/pauta')->assertForbidden();
        $this->actingAs($teacher)->get('/demonstracao/dominios')->assertForbidden();
        $this->actingAs($teacher)->get('/demonstracao/avaliacao')->assertForbidden();
        $this->actingAs($teacher)->get('/demonstracao/evolucao')->assertForbidden();
        $this->actingAs($teacher)->get('/demonstracao/reuniao')->assertForbidden();
    }

    #[Test]
    public function opening_it_reads_no_pedagogical_table_and_writes_nothing(): void
    {
        $teacher = $this->teacher();
        $this->actingAs($teacher)->get('/demonstracao/pauta')->assertOk(); // aquece a sessão e o autoload

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $this->openEveryPage($teacher);

        $this->assertNotEmpty($queries, 'O ouvinte tem de ter visto as consultas do pedido (autenticação, organização).');

        foreach ($queries as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b/', $sql, "A demonstração escreveu: {$sql}");

            foreach (self::PEDAGOGICAL_TABLES as $table) {
                $this->assertDoesNotMatchRegularExpression(
                    '/["`\s]'.preg_quote($table, '/').'["`\s]/',
                    $sql.' ',
                    "A demonstração consultou a tabela pedagógica «{$table}»: {$sql}",
                );
            }
        }
    }

    #[Test]
    public function it_reads_no_table_beyond_the_frame_every_authenticated_page_reads(): void
    {
        $teacher = $this->teacher();
        $this->actingAs($teacher)->get('/settings/profile')->assertOk();
        $this->actingAs($teacher)->get('/demonstracao/pauta')->assertOk();

        $baseline = $this->tablesQueriedBy(fn () => $this->actingAs($teacher)->get('/settings/profile')->assertOk());
        $demo = $this->tablesQueriedBy(function () use ($teacher): void {
            $this->openEveryPage($teacher);
        });

        $this->assertNotEmpty($baseline);
        $this->assertSame([], array_values(array_diff($demo, $baseline)), 'A demonstração leu tabelas que a moldura comum não lê.');
    }

    /**
     * @return list<string>
     */
    private function tablesQueriedBy(callable $requests): array
    {
        $tables = [];
        DB::listen(function (QueryExecuted $query) use (&$tables): void {
            preg_match_all('/(?:from|join|into|update)\s+"?`?([a-z_]+)/i', $query->sql, $matches);
            foreach ($matches[1] as $table) {
                $tables[strtolower($table)] = true;
            }
        });

        $requests();
        // DB::listen não se desliga: os ouvintes anteriores deixam de contar ao esvaziar o despachante.
        DB::getEventDispatcher()?->forget(QueryExecuted::class);

        $names = array_keys($tables);
        sort($names);

        return $names;
    }

    #[Test]
    public function the_controller_itself_runs_no_query(): void
    {
        $teacher = $this->teacher();
        $this->actingAs($teacher)->get('/demonstracao/pauta')->assertOk();

        $controllerQueries = 0;
        DB::listen(function () use (&$controllerQueries): void {
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                if (str_starts_with((string) ($frame['class'] ?? ''), 'App\\Http\\Controllers\\Demo\\')
                    || str_starts_with((string) ($frame['class'] ?? ''), 'App\\Support\\Demo\\')) {
                    $controllerQueries++;

                    return;
                }
            }
        });

        $this->openEveryPage($teacher);

        $this->assertSame(0, $controllerQueries);
    }

    #[Test]
    public function it_dispatches_no_job_notification_mail_event_or_http_call(): void
    {
        $teacher = $this->teacher();
        Queue::fake();
        Bus::fake();
        Notification::fake();
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake();

        $this->openEveryPage($teacher);

        Queue::assertNothingPushed();
        Bus::assertNothingDispatched();
        Notification::assertNothingSent();
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    #[Test]
    public function counts_limits_audit_and_usage_stay_exactly_as_they_were(): void
    {
        $teacher = $this->teacher();
        $organization = $teacher->personalOrganization();
        $this->assertNotNull($organization);
        $tables = ['students', 'enrollments', 'classes', 'student_item_scores', 'reports', 'audit_events', 'usage_events', 'organization_subscriptions'];
        $limits = app(Limits::class);

        $before = array_map(fn (string $table): int => DB::table($table)->count(), array_combine($tables, $tables));
        $usageBefore = [
            $limits->usageFor($organization, LimitKey::ActiveStudents),
            $limits->usageFor($organization, LimitKey::ActiveClasses),
        ];

        $this->openEveryPage($teacher);

        $after = array_map(fn (string $table): int => DB::table($table)->count(), array_combine($tables, $tables));
        $usageAfter = [
            $limits->usageFor($organization, LimitKey::ActiveStudents),
            $limits->usageFor($organization, LimitKey::ActiveClasses),
        ];

        $this->assertSame($before, $after);
        $this->assertSame(0, $after['audit_events']);
        $this->assertSame(0, $after['usage_events']);
        $this->assertSame($usageBefore, $usageAfter);
    }

    /**
     * Todas as páginas da demonstração: a turma, as três experiências, as
     * variações e cada aluno da evolução.
     *
     * @return list<string>
     */
    private function everyPage(): array
    {
        $snapshot = json_decode((string) file_get_contents(base_path('resources/demo/portugues-7.v1.snapshot.json')), true);
        $pages = ['/demonstracao/pauta', '/demonstracao/dominios', '/demonstracao/avaliacao', '/demonstracao/evolucao', '/demonstracao/reuniao'];

        foreach ($snapshot['variations'] as $variation) {
            $pages[] = '/demonstracao/pauta?variacao='.$variation['key'];
            $pages[] = '/demonstracao/avaliacao?variacao='.$variation['key'];
        }

        foreach ($snapshot['experiences']['progress'] as $progress) {
            $pages[] = '/demonstracao/evolucao?aluno='.$progress['key'];
        }

        return $pages;
    }

    private function openEveryPage(User $teacher): void
    {
        foreach ($this->everyPage() as $page) {
            $this->actingAs($teacher)->get($page)->assertOk();
        }
    }
}
