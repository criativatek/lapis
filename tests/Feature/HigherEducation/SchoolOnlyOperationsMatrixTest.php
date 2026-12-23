<?php

namespace Tests\Feature\HigherEducation;

use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RedirectController;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A MATRIZ das operações escolares que recebem uma turma: consulta, criação, alteração,
 * eliminação, associação, importação e exportação (todas as rotas com `{class}` na escola).
 *
 * (a) A escola continua a funcionar (nenhuma resposta 404 de regime numa turma da escola);
 * (b) uma unidade curricular do superior é recusada (403/404) e NADA é gravado (contagem de todas as
 *     tabelas antes e depois). As rotas com o id no CORPO estão em RegimeSeparationBodyIdsTest e
 *     RegimeSeparationReportsTest; a guarda estrutural em SchoolOnlyGuardArchitectureTest.
 */
class SchoolOnlyOperationsMatrixTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private Organization $organization;

    private User $teacher;

    private SchoolClass $schoolClass;

    private SchoolClass $unit;

    private Subject $unitOnly;

    private Subject $shared;

    private Subject $unused;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeToday();

        $head = $this->plainUser('Responsável Matriz');
        $this->teacher = $this->plainUser('Docente Matriz');
        $this->organization = $this->institution($head, [$this->teacher]);
        $this->schoolClass = $this->makeClass($this->organization, '8.º Matriz', [$this->teacher->id => 'owner']);
        $this->unit = $this->inTenant($this->organization, function (): SchoolClass {
            $year = AcademicYear::factory()->recycle($this->organization)->create([
                'label' => '2026/2027 · Instituto Matriz', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'education_level' => EducationLevel::Higher,
            ]);
            $unit = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => Subject::factory()->recycle($this->organization)->create()->id, 'label' => 'UC Matriz', 'grade_level' => null,
            ]);
            $unit->teachers()->attach($this->teacher->id, ['role' => 'owner']);

            return $unit;
        });
        $this->enrolled($this->organization, $this->schoolClass, 'Estudante Fictício Matriz', number: 1);
        $this->inTenant($this->organization, fn () => Enrollment::factory()->recycle($this->organization)->create(['class_id' => $this->unit->id, 'student_id' => Enrollment::query()->firstOrFail()->student_id, 'status' => 'active']));
    }

    /**
     * As rotas da escola cujo único parâmetro é `{class}`.
     *
     * @return list<Route>
     */
    private function classRoutes(): array
    {
        return array_values(array_filter(
            iterator_to_array(RouteFacade::getRoutes()),
            fn (Route $route): bool => $route->parameterNames() === ['class']
                && ! str_starts_with((string) $route->getName(), 'higher-education.')
                && ! str_starts_with($route->uri(), 'superior'),
        ));
    }

    /** @return array<string, int> */
    private function snapshot(): array
    {
        $counts = [];

        foreach (Schema::getTableListing() as $table) {
            $name = str_contains($table, '.') ? substr($table, strpos($table, '.') + 1) : $table;
            $counts[$name] = DB::table($name)->count();
        }

        return $counts;
    }

    #[Test]
    public function every_school_route_with_a_class_parameter_sits_behind_the_school_class_guard(): void
    {
        $unguarded = [];

        foreach (RouteFacade::getRoutes() as $route) {
            if (in_array('class', $route->parameterNames(), true)
                && ltrim($route->getActionName(), '\\') !== RedirectController::class
                && ! str_starts_with((string) $route->getName(), 'higher-education.')
                && ! in_array('school-class', $route->gatherMiddleware(), true)) {
                $unguarded[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertSame([], $unguarded, 'Uma rota com {class} sem o middleware school-class aceitaria uma UC do superior.');
    }

    #[Test]
    public function a_higher_education_unit_is_refused_on_every_school_operation_and_nothing_is_saved(): void
    {
        $routes = $this->classRoutes();
        $this->assertGreaterThan(50, count($routes), 'A matriz devia cobrir dezenas de operações.');

        $failures = [];

        foreach ($routes as $route) {
            foreach (array_intersect($route->methods(), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']) as $method) {
                Inertia::flushShared();
                $uri = '/'.str_replace('{class}', $this->unit->ulid, $route->uri());
                $before = $this->snapshot();

                $response = $this->actAs($this->teacher, $this->organization)->call($method, $uri);
                $status = $response->getStatusCode();

                // Os redirecionamentos antigos (`classes/{class}/report`) não gravam nada: a guarda é a do destino.
                if ($status === 302 && ltrim($route->getActionName(), '\\') === RedirectController::class) {
                    $status = $this->actAs($this->teacher, $this->organization)->get((string) $response->headers->get('Location'))->getStatusCode();
                }

                if (! in_array($status, [403, 404], true)) {
                    $failures[] = "{$method} {$uri} → {$status}";
                }

                if ($before !== $this->snapshot()) {
                    $failures[] = "{$method} {$uri} gravou dados";
                }
            }
        }

        $this->assertSame([], $failures);
    }

    #[Test]
    public function the_same_operations_are_not_refused_by_the_regime_on_a_school_class(): void
    {
        $refused = [];

        foreach ($this->classRoutes() as $route) {
            foreach (array_intersect($route->methods(), ['GET']) as $method) {
                Inertia::flushShared();
                $uri = '/'.str_replace('{class}', $this->schoolClass->ulid, $route->uri());
                $status = $this->actAs($this->teacher, $this->organization)->call($method, $uri)->getStatusCode();

                if ($status === 404) {
                    $refused[] = "{$method} {$uri}";
                }
            }
        }

        $this->assertSame([], $refused, 'Rotas de consulta/exportação que respondem 404 a uma turma da escola.');
    }

    #[Test]
    public function school_subject_lists_leave_out_the_subjects_used_only_by_higher_education_units(): void
    {
        $this->inTenant($this->organization, function (): void {
            $this->unitOnly = $this->unit->subject;
            $this->unitOnly->forceFill(['name' => 'Disciplina só da UC'])->save();
            $this->shared = Subject::factory()->recycle($this->organization)->create(['name' => 'Disciplina partilhada']);
            SchoolClass::factory()->recycle($this->organization)->create(['academic_year_id' => $this->schoolClass->academic_year_id, 'subject_id' => $this->shared->id, 'label' => '9.º Partilha']);
            SchoolClass::factory()->recycle($this->organization)->create(['academic_year_id' => $this->unit->academic_year_id, 'subject_id' => $this->shared->id, 'label' => 'UC Partilha', 'grade_level' => null]);
            $this->unused = Subject::factory()->recycle($this->organization)->create(['name' => 'Disciplina sem turmas']);
        });

        $head = $this->organization->owner;
        Inertia::flushShared();
        $index = AssertableInertia::fromTestResponse($this->actAs($head, $this->organization)->get('/subjects')->assertOk())->toArray()['props']['subjects'];
        Inertia::flushShared();
        $form = AssertableInertia::fromTestResponse($this->actAs($head, $this->organization)->get('/classes/create')->assertOk())->toArray()['props']['subjects'];

        foreach ([array_column($index, 'name'), array_column($form, 'label')] as $names) {
            $this->assertNotContains('Disciplina só da UC', $names);
            $this->assertContains('Disciplina partilhada', $names);
            $this->assertContains('Disciplina sem turmas', $names);
            $this->assertContains($this->schoolClass->subject->name, $names);
        }
    }
}
