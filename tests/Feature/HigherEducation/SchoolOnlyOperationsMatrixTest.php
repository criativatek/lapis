<?php

namespace Tests\Feature\HigherEducation;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\CollaborationInvitationStatus;
use App\Models\CrossAccountShare;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\Lesson;
use App\Models\LessonStatus;
use App\Models\Organization;
use App\Models\RecurringLessonSlot;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Database\Eloquent\Model;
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
        // A partilha de materiais entre contas ligada e com os textos legais em vigor. Na unidade do
        // superior a recusa já vem da guarda `school-class`; a chave só é precisa para a passagem na turma
        // da escola, onde sem ela as rotas `partilhas-externas` responderiam 404 e teriam de ficar de fora.
        config([
            'lapis.personal_collaboration_enabled' => true,
            'lapis.material_sharing_enabled' => true,
            'lapis.legal.material_sharing_effective_from' => '2026-01-01',
        ]);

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

        // Só as tabelas da base de dados do teste: em MySQL, a listagem traz também as de
        // outras bases do mesmo servidor (que aqui não existem).
        $schema = DB::connection()->getDriverName() === 'mysql' ? DB::connection()->getDatabaseName() : null;
        foreach (Schema::getTables($schema) as $tableInfo) {
            $name = $tableInfo['name'];
            $counts[$name] = DB::table($name)->count();
        }

        return $counts;
    }

    /**
     * Dados «forjados ou importados» ligados a uma turma, criados diretamente na base de dados.
     *
     * @return array<string, Model> parâmetro da rota → modelo
     */
    private function forgedFor(SchoolClass $class): array
    {
        return $this->inTenant($this->organization, function () use ($class): array {
            $enrollment = Enrollment::query()->where('class_id', $class->id)->firstOrFail();

            return [
                'enrollment' => $enrollment,
                'instrument' => Instrument::factory()->recycle($this->organization)->create([
                    'class_id' => $class->id,
                    'academic_period_id' => AcademicPeriod::factory()->recycle($this->organization)->create(['academic_year_id' => $class->academic_year_id])->id,
                ]),
                'lesson' => Lesson::create(['class_id' => $class->id, 'starts_at' => '2026-10-20 10:00:00', 'ends_at' => '2026-10-20 10:50:00', 'status' => LessonStatus::Preparation, 'created_by' => $this->teacher->id]),
                'classGroup' => ClassGroup::factory()->recycle($this->organization)->create(['class_id' => $class->id]),
                'recurringLessonSlot' => RecurringLessonSlot::create(['class_id' => $class->id, 'day_of_week' => 2, 'starts_at' => '10:00', 'ends_at' => '10:50']),
                'intervention' => $this->measureFor($this->organization, $class, $enrollment->student, $this->teacher),
            ];
        });
    }

    /**
     * @return list<string> falhas
     */
    private function sweepForged(SchoolClass $class, bool $expectRefusal): array
    {
        $forged = $this->forgedFor($class);
        $routesByParameter = $this->ownedModelRoutes();
        $failures = [];
        $covered = 0;

        foreach ($forged as $parameter => $model) {
            // Na escola, as consultas de medidas respondem 404 por regras próprias (medida ancorada, sem revisões…): só a recusa por regime interessa aqui.
            if (! $expectRefusal && $parameter === 'intervention') {
                continue;
            }

            foreach ($routesByParameter[$parameter] ?? [] as $route) {
                $others = array_diff($route->parameterNames(), [$parameter, 'class']);

                if ($others !== [] || ltrim($route->getActionName(), '\\') === RedirectController::class) {
                    continue;
                }

                foreach (array_intersect($route->methods(), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']) as $method) {
                    Inertia::flushShared();
                    $uri = '/'.str_replace(['{class}', '{'.$parameter.'}'], [$class->ulid, (string) $model->getRouteKey()], $route->uri());
                    $before = $this->snapshot();
                    // Na escola, cada pedido corre num savepoint desfeito a seguir: uma escrita (ou um DELETE) não
                    // muda o modelo que as rotas seguintes usam.
                    if (! $expectRefusal) {
                        DB::beginTransaction();
                    }
                    $status = $this->actAs($this->teacher, $this->organization)->call($method, $uri)->getStatusCode();
                    if (! $expectRefusal) {
                        DB::rollBack();
                    }
                    $covered++;

                    // A recusa por regime é a da guarda `school-class`: 404, nunca um 403 por política ou por falta
                    // de módulo, que passaria sem provar nada.
                    if ($expectRefusal && ($status !== 404 || $before !== $this->snapshot())) {
                        $failures[] = "{$method} {$uri} → {$status}".($before !== $this->snapshot() ? ' (gravou)' : '');
                    }

                    if (! $expectRefusal && $status === 404) {
                        $failures[] = "{$method} {$uri} → 404 numa turma da escola";
                    }
                }
            }
        }

        $this->assertGreaterThan(30, $covered, 'A matriz de modelos ligados a turmas devia cobrir dezenas de operações.');

        return $failures;
    }

    #[Test]
    public function forged_data_of_a_higher_education_unit_is_refused_on_every_school_route_and_nothing_is_saved(): void
    {
        $this->assertSame([], $this->sweepForged($this->unit, true));
    }

    #[Test]
    public function the_same_models_on_a_school_class_are_not_refused_by_the_regime(): void
    {
        $this->assertSame([], $this->sweepForged($this->schoolClass, false));
    }

    /**
     * Retirar uma partilha com outra conta a partir do diálogo do elemento
     * (`instruments.account-shares.revoke`): a varredura acima salta as rotas com um segundo parâmetro
     * (`{share}`), por isso exercita-se aqui. Numa unidade do superior, a guarda `school-class` recusa
     * (404) e a partilha fica; na turma da escola, retira.
     */
    #[Test]
    public function retracting_a_cross_account_share_from_the_element_is_guarded_by_the_regime(): void
    {
        $share = function (Instrument $instrument): CrossAccountShare {
            $share = new CrossAccountShare;
            $share->forceFill([
                'material_type' => 'instrument',
                'channel' => 'email',
                'sender_id' => $this->teacher->id,
                'source_organization_id' => $this->organization->id,
                'source_material_id' => $instrument->id,
                'snapshot_hash' => str_repeat('0', 64),
                'snapshot' => ['title' => 'Fictício', 'items' => []],
                'status' => 'pending',
                'expires_at' => now()->addDays(14),
            ])->save();

            return $share;
        };

        $unitInstrument = $this->forgedFor($this->unit)['instrument'];
        $onUnit = $share($unitInstrument);
        $this->actAs($this->teacher, $this->organization)->post("/instruments/{$unitInstrument->ulid}/partilhas-externas/{$onUnit->ulid}/retirar")->assertNotFound();
        $this->assertSame(CollaborationInvitationStatus::Pending, $onUnit->refresh()->status);

        $schoolInstrument = $this->forgedFor($this->schoolClass)['instrument'];
        $onSchool = $share($schoolInstrument);
        $this->actAs($this->teacher, $this->organization)->post("/instruments/{$schoolInstrument->ulid}/partilhas-externas/{$onSchool->ulid}/retirar")->assertRedirect();
        $this->assertSame(CollaborationInvitationStatus::Revoked, $onSchool->refresh()->status);
    }

    #[Test]
    public function a_forged_pair_of_a_school_class_and_a_unit_enrolment_is_refused_too(): void
    {
        $record = fn (string $enrollmentClass): EvidenceRecord => $this->inTenant($this->organization, function () use ($enrollmentClass): EvidenceRecord {
            $enrollmentId = Enrollment::query()->where('class_id', $enrollmentClass === 'unit' ? $this->unit->id : $this->schoolClass->id)->value('id');
            $record = new EvidenceRecord;
            $record->forceFill([
                'class_id' => $this->schoolClass->id, 'enrollment_id' => $enrollmentId, 'occurred_at' => '2026-10-21 09:00:00',
                'kind' => EvidenceKind::Note, 'description' => 'Registo fictício.', 'created_by' => $this->teacher->id,
            ])->save();

            return $record;
        });

        // Turma da escola, inscrição de uma UC: 404, e o registo fica.
        $forged = $record('unit');
        $before = $this->snapshot();
        $this->actAs($this->teacher, $this->organization)->delete("/records/{$forged->ulid}")->assertNotFound();
        $this->assertSame($before, $this->snapshot());

        // O par coerente da escola continua a apagar-se.
        $coherent = $record('school');
        $this->actAs($this->teacher, $this->organization)->delete("/records/{$coherent->ulid}")->assertRedirect();
        $this->inTenant($this->organization, fn () => $this->assertFalse(EvidenceRecord::query()->whereKey($coherent->id)->exists()));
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

    /**
     * As rotas escolares cujos parâmetros são modelos que PERTENCEM a uma turma (têm `class_id` ou `enrollment_id`),
     * agrupadas por parâmetro: `[nome do parâmetro => [rotas…]]`.
     *
     * @return array<string, list<Route>>
     */
    private function ownedModelRoutes(): array
    {
        $byParameter = [];

        foreach (RouteFacade::getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), 'higher-education.') || str_starts_with($route->uri(), 'superior')) {
                continue;
            }

            foreach ($route->signatureParameters([UrlRoutable::class]) as $parameter) {
                $type = $parameter->getType();
                $modelClass = $type instanceof \ReflectionNamedType ? $type->getName() : null;

                if ($modelClass === null || ! is_subclass_of($modelClass, Model::class) || $modelClass === SchoolClass::class || $modelClass === Report::class) {
                    continue;
                }

                $table = (new $modelClass)->getTable();

                if (Schema::hasColumn($table, 'class_id') || Schema::hasColumn($table, 'enrollment_id')) {
                    $byParameter[$parameter->getName()][] = $route;
                }
            }
        }

        return $byParameter;
    }

    #[Test]
    public function every_school_route_with_a_model_that_belongs_to_a_class_sits_behind_the_school_class_guard(): void
    {
        $unguarded = [];

        foreach ($this->ownedModelRoutes() as $parameter => $routes) {
            foreach ($routes as $route) {
                if (! in_array('school-class', $route->gatherMiddleware(), true) && ltrim($route->getActionName(), '\\') !== RedirectController::class) {
                    $unguarded[] = "{$parameter}: ".implode('|', array_diff($route->methods(), ['HEAD', 'OPTIONS'])).' '.$route->uri();
                }
            }
        }

        $this->assertSame([], $unguarded);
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
