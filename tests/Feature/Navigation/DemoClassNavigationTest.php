<?php

namespace Tests\Feature\Navigation;

use App\Models\Module;
use App\Models\OrganizationModuleOverride;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * A ligação permanente «Turma de demonstração» (DEC-RESP-20261228-AF): na secção «Ajuda»,
 * entre o Centro de Ajuda e o Suporte, nas MESMAS condições das rotas `/demonstracao/*`
 * (chave `lapis.demo_class_enabled` + módulo `classes`), nunca no menu do superior, e sem
 * nenhuma rota nova — abre a pauta da demonstração que já existe.
 */
class DemoClassNavigationTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function helpItems(User $user): array
    {
        $items = [];

        $this->actingAs($user)->get('/dashboard')->assertOk()->assertInertia(function (AssertableInertia $page) use (&$items): void {
            $sections = $page->toArray()['props']['nav']['sections'];
            $help = collect($sections)->firstWhere('label', 'Ajuda');
            $this->assertNotNull($help);
            $items = $help['items'];
        });

        return $items;
    }

    #[Test]
    public function with_the_demo_switched_on_the_entry_sits_between_the_help_center_and_support(): void
    {
        config(['lapis.demo_class_enabled' => true]);

        $items = $this->helpItems(User::factory()->create());

        $this->assertSame(['help', 'demo-class', 'support'], array_column($items, 'key'));
        $this->assertSame(['Centro de Ajuda', 'Turma de demonstração', 'Suporte'], array_column($items, 'label'));

        $demo = $items[1];
        $this->assertSame(route('demo.sheet'), $demo['href']);
        $this->assertStringEndsWith('/demonstracao/pauta', (string) $demo['href']);
        $this->assertSame(['/demonstracao'], $demo['match']);
        $this->assertSame('MonitorPlay', $demo['icon']);
        $this->assertTrue($demo['built']);
        $this->assertFalse($demo['priority']);
        $this->assertNotEmpty($demo['description']);
    }

    #[Test]
    public function the_entry_leads_to_a_page_that_answers(): void
    {
        config(['lapis.demo_class_enabled' => true]);
        $user = User::factory()->create();

        $href = $this->helpItems($user)[1]['href'];

        $this->actingAs($user)->get($href)->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->component('demo/EvaluationSheet'),
        );
    }

    #[Test]
    public function with_the_demo_switched_off_the_entry_is_absent(): void
    {
        config(['lapis.demo_class_enabled' => false]);

        $this->assertSame(['help', 'support'], array_column($this->helpItems(User::factory()->create()), 'key'));
    }

    #[Test]
    public function without_the_classes_module_the_entry_is_absent_like_the_demo_routes(): void
    {
        config(['lapis.demo_class_enabled' => true]);
        $user = User::factory()->create();
        $organization = $user->personalOrganization();

        // Um bloqueio explícito do módulo `classes` (ADR-0015): o grupo `/demonstracao` também recusa.
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->getKey(),
            'module_id' => Module::where('key', 'classes')->firstOrFail()->getKey(),
            'enabled' => false,
        ]);
        app(Entitlements::class)->flush();

        $this->assertSame(['help', 'support'], array_column($this->helpItems($user), 'key'));
        $this->actingAs($user)->get('/demonstracao/pauta')->assertForbidden();
    }

    #[Test]
    public function the_entry_never_appears_in_the_higher_education_menu(): void
    {
        config(['lapis.demo_class_enabled' => true]);
        $this->higherUnit(students: 1);

        $this->heAct()->get('/superior')->assertOk()->assertInertia(function (AssertableInertia $page): void {
            $page->where('higherEducation.active', true);
            $nav = $page->toArray()['props']['nav'];
            $keys = collect($nav['sections'])->flatMap(fn (array $section): array => array_column($section['items'], 'key'))->all();

            $this->assertNotContains('demo-class', $keys);
            $this->assertStringNotContainsString('/demonstracao', (string) json_encode($nav));
        });

        // E a configuração do superior nem a tem.
        $higherKeys = collect(config('navigation.higher_education'))->flatMap(fn (array $section): array => array_column($section['items'], 'key'))->all();
        $this->assertNotContains('demo-class', $higherKeys);
    }

    #[Test]
    public function no_route_is_registered_for_the_entry_key(): void
    {
        $this->assertFalse(Route::has('demo-class'));

        // Só as rotas `demo.*` de sempre respondem em /demonstracao: nenhuma nova, nenhuma duplicada.
        $demoUris = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'demonstracao') || str_starts_with($route->uri(), 'demo-class'))
            ->map(fn (RoutingRoute $route): string => (string) $route->getName())
            ->sort()->values()->all();

        $this->assertSame([
            'demo.assessment', 'demo.domains', 'demo.index', 'demo.meeting', 'demo.profile.store',
            'demo.progress', 'demo.recalculate', 'demo.sheet',
        ], $demoUris);
    }
}
