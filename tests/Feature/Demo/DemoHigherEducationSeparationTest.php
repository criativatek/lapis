<?php

namespace Tests\Feature\Demo;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Demo\Concerns\EnablesDemoClass;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * A turma de demonstração é da ESCOLA (#365): o grupo `/demonstracao` tem o
 * `school-class`, como o grupo das turmas. Um professor com uma unidade
 * curricular do superior não encontra a demonstração na área do superior —
 * nem na navegação, nem num endereço do superior — e, se abrir o endereço da
 * demonstração, vê-a no contexto da escola, sem nenhum dado do superior.
 */
class DemoHigherEducationSeparationTest extends TestCase
{
    use BuildsHigherEducationUnits, EnablesDemoClass;
    use RefreshDatabase;

    #[Test]
    public function a_teacher_with_a_higher_education_unit_does_not_see_the_demo_in_the_higher_education_area(): void
    {
        $this->higherUnit(students: 1);

        // A área do superior não tem a demonstração: nenhum item de navegação lá aponta.
        $this->heAct()->get('/superior')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherEducation.active', true)
            ->where('nav', fn ($nav): bool => ! str_contains((string) json_encode($nav), '/demonstracao')));

        // Nem um endereço do superior a serve.
        $this->heAct()->get('/superior/demonstracao')->assertNotFound();
        $this->heAct()->get('/superior/demonstracao/pauta')->assertNotFound();

        // O endereço da demonstração abre no contexto da ESCOLA e não traz nada do superior.
        $response = $this->heAct()->get('/demonstracao/pauta')->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('demo/EvaluationSheet')
            ->where('higherEducation.active', false));

        // As props DA DEMONSTRAÇÃO (as partilhadas pela moldura comum ficam de fora: não são desta rota).
        $demoKeys = ['notice', 'demoClass', 'rules', 'scale', 'domains', 'students', 'studentKeys', 'instruments', 'sheet', 'teacherDecisionExample', 'variations', 'variation'];
        $props = json_encode(array_intersect_key($response->viewData('page')['props'], array_flip($demoKeys)));
        $this->assertIsString($props);
        $this->assertStringNotContainsString($this->heClass->ulid, $props);
        $this->assertStringNotContainsString('Unidade Fictícia', $props);
        $this->assertStringNotContainsString('Estudante Fictício 1', $props);
    }

    #[Test]
    public function each_demo_route_has_exactly_the_school_class_group_middleware_and_no_usage(): void
    {
        // IGUALDADE, não inclusão: um `usage:classes` (ou qualquer outro) acrescentado parte este teste.
        // `demo-class` é a chave `lapis.demo_class_enabled` (DemoClassFlagTest).
        $expected = ['web', 'auth', 'verified', 'organization', 'demo-class', 'module:classes', 'school-class'];

        foreach (['demo.index', 'demo.sheet', 'demo.domains', 'demo.assessment', 'demo.progress', 'demo.meeting'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);
            $this->assertNotNull($route, "A rota {$name} não existe.");

            $this->assertSame($expected, $route->gatherMiddleware(), "Middleware de {$name}.");
        }
    }
}
