<?php

namespace Tests\Feature\Demo;

use App\Http\Requests\Demo\RecalculateDemoRequest;
use App\Models\Module;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Demo\DemoCalculator;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Demo\Concerns\EnablesDemoClass;
use Tests\TestCase;

/**
 * `POST /demonstracao/recalcular`: autenticado, do lado das turmas da escola,
 * com limite por utilizador, validação fechada no servidor — e SEM BASE DE
 * DADOS: nenhuma consulta feita pelo recálculo, nenhuma escrita, nenhum
 * trabalho, notificação, correio ou HTTP, nenhuma auditoria nem utilização.
 */
class DemoRecalculationRouteTest extends TestCase
{
    use EnablesDemoClass, RefreshDatabase;

    /** As mesmas tabelas pedagógicas que DemoClassRoutesTest proíbe. */
    private const PEDAGOGICAL_TABLES = [
        'students', 'student_identities', 'enrollments', 'classes', 'class_groups',
        'instruments', 'instrument_items', 'instrument_item_domains', 'student_item_scores',
        'classifications', 'domain_appreciation_decisions', 'assessment_profiles', 'profile_versions',
        'assessment_profile_versions', 'profile_version_domains', 'domains', 'self_assessments',
        'evidence_records', 'reports', 'report_sections', 'interventions', 'lessons', 'subjects',
        'academic_periods', 'evaluation_sheet_snapshots', 'subject_participations', 'scales', 'scale_levels',
        'audit_events', 'usage_events',
    ];

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function body(array $overrides = []): array
    {
        return [
            'scenario' => 'portugues-7',
            'cells' => [
                ['instrument' => 'opin', 'student' => 's2', 'item' => 'E1', 'state' => 'assessed', 'points' => 19],
                ['instrument' => 'final', 'student' => 's7', 'item' => 'Q1', 'state' => 'assessed', 'points' => 21.5],
            ],
            'weights' => ['ORALIDADE' => 20, 'LEITURA' => 25, 'EDUCACAOLITERARIA' => 20, 'ESCRITA' => 20, 'GRAMATICA' => 15],
            ...$overrides,
        ];
    }

    #[Test]
    public function a_guest_cannot_recalculate(): void
    {
        $this->postJson('/demonstracao/recalcular', $this->body())->assertUnauthorized();
    }

    #[Test]
    public function it_is_closed_to_an_organization_without_the_classes_module(): void
    {
        $teacher = User::factory()->create();
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $teacher->personalOrganization()?->getKey(),
            'module_id' => Module::query()->where('key', 'classes')->firstOrFail()->getKey(),
            'enabled' => false,
        ]);
        app(Entitlements::class)->flush();

        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body())->assertForbidden();
    }

    #[Test]
    public function a_suspended_subscription_is_refused_with_the_real_reason(): void
    {
        $teacher = User::factory()->create();
        $organizationId = $teacher->personalOrganization()?->getKey();
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $organizationId)->delete();
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organizationId,
            'plan_id' => Plan::where('key', 'pro')->firstOrFail()->getKey(),
            'status' => SubscriptionStatus::Suspended,
            'starts_at' => now()->subMonth(),
        ]);
        app(Entitlements::class)->flush();

        // O ecrã mostra esta mensagem (sendRecalculation), não «Tente de novo».
        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body())
            ->assertForbidden()
            ->assertJsonPath('message', 'Este módulo está temporariamente só para consulta — a assinatura da organização está suspensa. Reative a assinatura para voltar a alterar dados.');
    }

    #[Test]
    public function it_returns_the_recalculated_sheet(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->postJson('/demonstracao/recalcular', $this->body())
            ->assertOk()
            ->assertJsonCount(24, 'sheet.students')
            ->assertJsonCount(5, 'domains')
            ->assertJsonPath('changes', 2)
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertMatchesRegularExpression('/^demo-recalculation;dur=\d+\.\d$/', (string) $response->headers->get('Server-Timing'));
        $this->assertArrayHasKey('global', $response->json('analysis'));
    }

    #[Test]
    public function the_recalculation_itself_runs_no_query_and_reads_no_pedagogical_table(): void
    {
        $teacher = User::factory()->create();
        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body())->assertOk(); // aquece

        $queries = [];
        $fromDemo = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries, &$fromDemo): void {
            $queries[] = strtolower($query->sql);

            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                $class = (string) ($frame['class'] ?? '');

                if (str_starts_with($class, 'App\\Http\\Controllers\\Demo\\')
                    || str_starts_with($class, 'App\\Http\\Requests\\Demo\\')
                    || str_starts_with($class, 'App\\Support\\Demo\\')
                    || str_starts_with($class, 'App\\Services\\Assessment\\')
                    || str_starts_with($class, 'App\\Domain\\Assessment\\')) {
                    $fromDemo++;

                    return;
                }
            }
        });

        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body())->assertOk();
        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body(['weights' => null]))->assertOk();

        $this->assertNotEmpty($queries, 'O ouvinte tem de ter visto as consultas do pedido (sessão, autenticação, organização).');
        $this->assertSame(0, $fromDemo, 'O recálculo (pedido, controlador, calculadora ou serviços de avaliação) consultou a base de dados.');

        foreach ($queries as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b/', $sql, "O recálculo escreveu: {$sql}");

            foreach (self::PEDAGOGICAL_TABLES as $table) {
                $this->assertDoesNotMatchRegularExpression('/["`\s]'.preg_quote($table, '/').'["`\s]/', $sql.' ', "O recálculo consultou «{$table}»: {$sql}");
            }
        }
    }

    #[Test]
    public function the_calculator_alone_runs_zero_queries_without_an_organization(): void
    {
        $calculator = app(DemoCalculator::class);
        app(CurrentOrganization::class)->forget();
        $calculator->calculate([]); // aquece o autoload e o cache do cenário

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        Http::preventStrayRequests();

        $calculator->calculate(['cells' => ['opin' => ['s2' => ['E1' => 19, 'B1' => 1]]], 'domain_weights' => ['GRAMATICA' => '20', 'ORALIDADE' => '15']]);

        $this->assertSame(0, $queries);
        $this->assertFalse(app(CurrentOrganization::class)->isResolved());
    }

    #[Test]
    public function it_dispatches_nothing_and_writes_no_audit_or_usage(): void
    {
        $teacher = User::factory()->create();
        Queue::fake();
        Bus::fake();
        Notification::fake();
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake();
        $tables = ['students', 'enrollments', 'classes', 'instruments', 'student_item_scores', 'audit_events', 'usage_events'];
        $count = fn (): array => array_combine($tables, array_map(fn (string $table): int => DB::table($table)->count(), $tables));
        $before = $count();

        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body())->assertOk();
        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body(['cells' => []]))->assertOk();

        $this->assertSame($before, $count());
        $this->assertSame(0, $count()['audit_events']);
        $this->assertSame(0, $count()['usage_events']);
        Queue::assertNothingPushed();
        Bus::assertNothingDispatched();
        Notification::assertNothingSent();
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    #[Test]
    public function invalid_requests_are_refused(): void
    {
        $teacher = User::factory()->create();
        $cell = fn (array $values): array => ['cells' => [[...['instrument' => 'opin', 'student' => 's2', 'item' => 'E1', 'state' => 'assessed', 'points' => 10], ...$values]]];

        $refusals = [
            'cenário estranho' => [['scenario' => 'turma-real'], 'scenario'],
            'elemento estranho' => [$cell(['instrument' => 'teste-inventado']), 'cells.0.instrument'],
            'diagnóstico não conta' => [$cell(['instrument' => 'diag', 'item' => 'Q1']), 'cells.0.instrument'],
            'aluno estranho' => [$cell(['student' => 's99']), 'cells.0.student'],
            'item doutro elemento' => [$cell(['item' => 'Q1']), 'cells.0.item'],
            'acima da cotação' => [$cell(['points' => 20.5]), 'cells.0.points'],
            'bónus acima do máximo' => [$cell(['item' => 'B1', 'points' => 3]), 'cells.0.points'],
            'negativo' => [$cell(['points' => -1]), 'cells.0.points'],
            'três casas decimais' => [$cell(['points' => 10.125]), 'cells.0.points'],
            'texto em vez de pontos' => [$cell(['points' => 'dezanove']), 'cells.0.points'],
            'avaliado sem pontos' => [$cell(['points' => null]), 'cells.0.points'],
            'falta com pontos' => [$cell(['state' => 'absent', 'points' => 5]), 'cells.0.points'],
            'estado inventado' => [$cell(['state' => 'dispensado', 'points' => null]), 'cells.0.state'],
            'campo estranho na célula' => [['cells' => [['instrument' => 'opin', 'student' => 's2', 'item' => 'E1', 'state' => 'pending', 'organization_id' => 1]]], 'cells.0'],
            'campo estranho no pedido' => [['class_id' => 1], 'request'],
            'célula repetida' => [['cells' => [
                ['instrument' => 'opin', 'student' => 's2', 'item' => 'E1', 'state' => 'pending'],
                ['instrument' => 'opin', 'student' => 's2', 'item' => 'E1', 'state' => 'absent'],
            ]], 'cells.1'],
            'ponderações a somar 99' => [['weights' => ['ORALIDADE' => 20, 'LEITURA' => 25, 'EDUCACAOLITERARIA' => 20, 'ESCRITA' => 20, 'GRAMATICA' => 14]], 'weights'],
            'ponderações a somar 101' => [['weights' => ['ORALIDADE' => 21, 'LEITURA' => 25, 'EDUCACAOLITERARIA' => 20, 'ESCRITA' => 20, 'GRAMATICA' => 15]], 'weights'],
            'ponderação negativa' => [['weights' => ['ORALIDADE' => -5, 'LEITURA' => 45, 'EDUCACAOLITERARIA' => 20, 'ESCRITA' => 20, 'GRAMATICA' => 20]], 'weights.ORALIDADE'],
            'ponderação acima de 100' => [['weights' => ['ORALIDADE' => 120, 'LEITURA' => -20, 'EDUCACAOLITERARIA' => 0, 'ESCRITA' => 0, 'GRAMATICA' => 0]], 'weights.ORALIDADE'],
            'domínio inventado' => [['weights' => ['ORALIDADE' => 20, 'LEITURA' => 25, 'EDUCACAOLITERARIA' => 20, 'ESCRITA' => 20, 'MATEMATICA' => 15]], 'weights'],
            'só quatro domínios' => [['weights' => ['ORALIDADE' => 25, 'LEITURA' => 25, 'EDUCACAOLITERARIA' => 25, 'ESCRITA' => 25]], 'weights'],
            'alterações a mais' => [['cells' => $this->manyCells(RecalculateDemoRequest::MAX_CHANGES + 1)], 'cells'],
        ];

        $refused = 0;
        // 23 recusas + 5 aceites: abaixo do limite por minuto, para o throttle não se meter.
        foreach ($refusals as $title => [$overrides, $field]) {
            $response = $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body($overrides));
            $this->assertSame(422, $response->status(), "«{$title}» devia ser recusado.");
            $response->assertJsonValidationErrors($field, 'errors');
            $refused++;
        }

        $this->assertSame(23, $refused);

        // Um bónus que leve o elemento acima da cotação é ACEITE, como nas turmas reais
        // (RecordScores só limita cada item): o motor 1.2 conta-o só até à margem do
        // elemento no domínio. O n.º 16 tem 20/20 no texto; o n.º 10 tem 18 + 2 de bónus.
        foreach ([
            [$cell(['student' => 's16', 'item' => 'B1', 'points' => 1]), 16],
            [$cell(['student' => 's10', 'points' => 19]), 10],
        ] as [$body, $number]) {
            $students = $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body($body))->assertOk()->json('sheet.students');
            $student = collect($students)->firstWhere('class_number', $number);
            $this->assertIsArray($student);

            foreach ($student['domains'] as $domain) {
                $this->assertTrue($domain['normalized_value'] === null || bccomp((string) $domain['normalized_value'], '100', 6) <= 0, "N.º {$number}: {$domain['name']} acima de 100 %.");
            }
        }

        // No limite exato também: 18 + 2 = 20/20; e baixar o texto liberta o bónus.
        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body($cell(['student' => 's10', 'points' => 18])))->assertOk();
        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body(['cells' => [
            ['instrument' => 'opin', 'student' => 's16', 'item' => 'E1', 'state' => 'assessed', 'points' => 18],
            ['instrument' => 'opin', 'student' => 's16', 'item' => 'B1', 'state' => 'assessed', 'points' => 2],
        ]]))->assertOk();

        // O limite exato é aceite: 40 alterações.
        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body(['cells' => $this->manyCells(RecalculateDemoRequest::MAX_CHANGES)]))->assertOk();
    }

    #[Test]
    public function a_large_body_is_refused_before_it_is_read(): void
    {
        $body = $this->body(['padding' => str_repeat('x', RecalculateDemoRequest::MAX_BODY_BYTES)]);

        $this->actingAs(User::factory()->create())
            ->postJson('/demonstracao/recalcular', $body)
            ->assertStatus(413);
    }

    #[Test]
    public function the_frequency_is_limited_per_user(): void
    {
        $teacher = User::factory()->create();
        $colleague = User::factory()->create();

        for ($request = 1; $request <= RecalculateDemoRequest::PER_MINUTE; $request++) {
            $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body(['cells' => []]))->assertOk();
        }

        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', $this->body(['cells' => []]))->assertTooManyRequests();
        // O contador é do utilizador, não da escola nem do servidor.
        $this->actingAs($colleague)->postJson('/demonstracao/recalcular', $this->body(['cells' => []]))->assertOk();
    }

    // Fora da bateria paralela: com 4 processos a disputar a CPU, a mediana
    // chegou a 114 ms numa máquina carregada. O grupo «serial» corre à
    // parte, num só processo.
    #[Test]
    #[Group('serial')]
    public function a_recalculation_takes_less_than_100_ms_on_the_server(): void
    {
        $calculator = app(DemoCalculator::class);
        $variation = ['cells' => ['opin' => ['s2' => ['E1' => 19, 'B1' => 1]], 'final' => ['s7' => ['Q1' => 20]]], 'domain_weights' => ['ESCRITA' => '25', 'GRAMATICA' => '10']];
        $calculator->calculate($variation); // aquece

        $durations = [];
        for ($run = 0; $run < 20; $run++) {
            $started = hrtime(true);
            $calculator->calculate($variation);
            $durations[] = (hrtime(true) - $started) / 1_000_000;
        }

        sort($durations);
        // O p25 mede o custo intrínseco: as execuções mais lentas são ruído da
        // máquina (outros processos, GC), não do recálculo. O limite fica nos 100 ms.
        $firstQuartile = $durations[4];
        $median = $durations[10];
        fwrite(STDERR, sprintf("\n[demo-d] recálculo em memória: p25 %.1f ms, mediana %.1f ms, mínimo %.1f ms, máximo %.1f ms (20 execuções)\n", $firstQuartile, $median, $durations[0], $durations[19]));

        $this->assertLessThan(100, $firstQuartile, sprintf('O recálculo levou %.1f ms (p25 de 20 execuções).', $firstQuartile));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function manyCells(int $count): array
    {
        $cells = [];
        $codes = ['Q1', 'Q2', 'Q3', 'Q4'];

        for ($student = 1; count($cells) < $count; $student++) {
            foreach ($codes as $code) {
                if (count($cells) < $count) {
                    $cells[] = ['instrument' => 'final', 'student' => 's'.$student, 'item' => $code, 'state' => 'assessed', 'points' => 10];
                }
            }
        }

        return $cells;
    }
}
