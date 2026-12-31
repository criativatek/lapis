<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use App\Support\SupportSessions\ReservedAreas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A MATRIZ DA ÁREA RESERVADA: numa sessão de suporte técnico (`impersonator_id`), TODAS as rotas
 * registadas da Educação Especial e Inclusão — `accompaniment.*` e as escritas das atividades do
 * Horário (`timetable-activities.*`) — e os pedidos de colaboração (`collaboration.*`) respondem
 * 403 com a mensagem da área reservada, LEITURAS (GET), exportações, impressões e descarregamentos
 * incluídos. Fora do suporte, as mesmas leituras abrem (200 ou 302). As sessões das atividades
 * (`activity-sessions.*`) e o horário das turmas (`lesson-slots.*`) leem-se em suporte, sem os
 * apoios — isso prova-o SupportSessionReservedFragmentsTest.
 *
 * Percorre as rotas REGISTADAS: uma rota nova da área fica coberta sem mudar nada, e uma rota da
 * área que escape à guarda faz este teste falhar. O pedido é HTTP real, com o middleware todo; a
 * recusa vem antes da associação de modelos, por isso os parâmetros podem ser fictícios.
 *
 * SÓ DADOS FICTÍCIOS.
 */
class SupportSessionReservedAreaMatrixTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    /** Leituras que uma conta pessoal não abre por outra razão (a política), e porquê. */
    private const NOT_FOR_A_PERSONAL_ACCOUNT = [
        'accompaniment.organization' => 'a organização dos acompanhamentos é da direção de uma instituição',
        'accompaniment.reassign.edit' => 'reatribuir um acompanhamento só existe numa instituição',
    ];

    private User $teacher;

    private Organization $organization;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        $this->withoutVite();
        [$this->teacher, $this->organization] = $this->personalAccount('Professora Fictícia da Matriz');
        // Os apoios e as sessões do Horário vivem sob `module:lessons`.
        $this->overrideModule($this->organization, 'lessons', true);
        $this->student = $this->unenrolled($this->organization, 'Aluno Fictício da Matriz');
        $this->accompany($this->organization, $this->student, $this->teacher, $this->teacher);
    }

    /** @return list<RouteDefinition> */
    private function areaRoutes(): array
    {
        $routes = array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (RouteDefinition $route): bool => ReservedAreas::of($route) === ReservedAreas::ACCOMPANIMENT,
        ));

        $this->assertGreaterThan(85, count($routes), 'A matriz devia encontrar todas as rotas da área.');

        return $routes;
    }

    private function urlFor(RouteDefinition $route): string
    {
        $parameters = [];

        foreach ($route->parameterNames() as $name) {
            $parameters[$name] = match ($name) {
                'student' => $this->student->ulid,
                'accompaniment' => $this->inTenant($this->organization, fn () => $this->student->accompaniments()->firstOrFail()->ulid),
                default => '01JRESERVADA0000000000000Z',
            };
        }

        return route((string) $route->getName(), $parameters, absolute: false);
    }

    /** @return TestResponse<Response> */
    private function callRoute(RouteDefinition $route, bool $support): TestResponse
    {
        $method = collect($route->methods())->reject(fn (string $verb): bool => $verb === 'HEAD')->first();
        $request = $this->actAs($this->teacher, $this->organization);

        if ($support) {
            $request = $request->withSession(['organization_id' => $this->organization->id, 'impersonator_id' => User::factory()->create()->id]);
        }

        return $request->call((string) $method, $this->urlFor($route));
    }

    #[Test]
    public function every_route_of_the_area_is_reserved_in_a_support_session_reads_included(): void
    {
        $gets = 0;

        foreach ($this->areaRoutes() as $route) {
            $response = $this->callRoute($route, support: true);
            $name = (string) $route->getName();

            $this->assertSame(403, $response->getStatusCode(), "{$name} devia recusar numa sessão de suporte.");
            $this->assertSame(__(ReservedAreas::MESSAGE), $response->exception?->getMessage(), "{$name}: a recusa devia ser a da área reservada.");
            $this->assertStringNotContainsString('Aluno Fictício da Matriz', (string) $response->getContent(), "{$name}: a recusa não leva dados.");

            if (in_array('GET', $route->methods(), true)) {
                $gets++;
            }
        }

        // Leituras incluídas: as páginas, os JSON, as exportações, o PDF e o Word.
        $this->assertGreaterThanOrEqual(33, $gets);
    }

    #[Test]
    public function outside_a_support_session_the_reads_of_the_area_open(): void
    {
        $opened = [];

        foreach ($this->areaRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $name = (string) $route->getName();
            $response = $this->callRoute($route, support: false);
            $resolved = array_diff($route->parameterNames(), ['student', 'accompaniment']) === [];

            // Com dados reais nos parâmetros (ou sem parâmetros), abre; com um identificador fictício
            // responde a associação (404) — nunca a recusa da área reservada.
            if ($name === 'accompaniment.diary.export') {
                // O ficheiro diz o que é: o diário dos apoios (não «outras atividades»).
                $this->assertMatchesRegularExpression('/^attachment; filename="diario-dos-apoios-\d{8}\.xlsx"$/', (string) $response->headers->get('Content-Disposition'));
            }

            if ($resolved && ! isset(self::NOT_FOR_A_PERSONAL_ACCOUNT[$name])) {
                $this->assertContains($response->getStatusCode(), [200, 302], "{$name} devia abrir fora do suporte (deu {$response->getStatusCode()}).");
                $opened[] = $name;
            }

            $this->assertNotSame(__(ReservedAreas::MESSAGE), $response->exception?->getMessage(), "{$name}: fora do suporte não há área reservada.");
        }

        foreach (['accompaniment.index', 'accompaniment.students.show', 'accompaniment.diary.export'] as $expected) {
            $this->assertContains($expected, $opened);
        }
    }

    #[Test]
    public function the_collaboration_requests_are_reserved_too_and_the_timetable_reads_are_not(): void
    {
        $collaboration = array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (RouteDefinition $route): bool => ReservedAreas::of($route) === ReservedAreas::COLLABORATION,
        ));
        $this->assertNotEmpty($collaboration);

        foreach ($collaboration as $route) {
            $response = $this->callRoute($route, support: true);
            $this->assertSame(403, $response->getStatusCode(), (string) $route->getName());
            $this->assertSame(__(ReservedAreas::MESSAGE), $response->exception?->getMessage());
        }

        foreach (['activity-sessions.index', 'activity-sessions.export', 'lesson-slots.store', 'personal-collaboration.colleagues', 'material-sharing.index'] as $name) {
            $this->assertNull(ReservedAreas::of(Route::getRoutes()->getByName($name)), "{$name} não é uma rota reservada.");
        }

        $this->callRoute(Route::getRoutes()->getByName('activity-sessions.index'), support: true)->assertOk();
        $this->callRoute(Route::getRoutes()->getByName('activity-sessions.export'), support: true)->assertOk();
    }

    #[Test]
    public function the_menu_hides_the_reserved_entries_in_a_support_session(): void
    {
        $this->overrideModule($this->organization, 'collaboration', true);
        $keys = fn (array $navigation): array => collect($navigation['sections'] ?? [])->flatMap(fn (array $section): array => array_column($section['items'], 'key'))->all();

        $outside = $this->actAs($this->teacher, $this->organization)->get('/dashboard')->assertOk();
        $this->assertContains('accompaniment', $keys(AssertableInertia::fromTestResponse($outside)->toArray()['props']['nav']));
        $this->assertContains('collaboration', $keys(AssertableInertia::fromTestResponse($outside)->toArray()['props']['nav']));

        $inside = $this->actAs($this->teacher, $this->organization)
            ->withSession(['organization_id' => $this->organization->id, 'impersonator_id' => User::factory()->create()->id])
            ->get('/dashboard')->assertOk();
        $navigation = AssertableInertia::fromTestResponse($inside)->toArray()['props']['nav'];
        $this->assertNotContains('accompaniment', $keys($navigation));
        $this->assertNotContains('collaboration', $keys($navigation));
    }

    #[Test]
    public function the_area_is_not_shown_in_the_composed_pages_of_a_support_session(): void
    {
        // O Painel: sem o resumo da área (nem, por isso, as medidas a rever da «Atenção pedagógica»).
        $this->actAs($this->teacher, $this->organization)->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page->has('dashboard.accompaniment'));

        $this->actAs($this->teacher, $this->organization)
            ->withSession(['organization_id' => $this->organization->id, 'impersonator_id' => User::factory()->create()->id])
            ->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page->missing('dashboard.accompaniment'));
    }

    #[Test]
    public function the_other_pages_stay_readable_in_a_support_session(): void
    {
        $support = fn () => $this->actAs($this->teacher, $this->organization)
            ->withSession(['organization_id' => $this->organization->id, 'impersonator_id' => User::factory()->create()->id]);

        $support()->get('/dashboard')->assertOk();
        $support()->get('/settings/plan')->assertOk();
    }
}
