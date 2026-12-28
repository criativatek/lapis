<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicCalendarException;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\InterimAssessment;
use App\Models\Organization;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Rules\BelongsToCurrentOrganization;
use App\Rules\BelongsToCurrentOrganizationSchoolClass;
use App\Rules\BelongsToCurrentOrganizationSchoolEnrollment;
use App\Support\Entitlements\Entitlements;
use App\Support\Navigation\HigherEducationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * R8/R9/F1(a): os anos letivos e as listagens da organização na escola só contam o regime da escola, e uma
 * UC nunca reutiliza uma disciplina da escola. Dados fictícios.
 */
class SchoolOnlyAcademicYearAndSubjectsTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private Organization $organization;

    private User $head;

    private AcademicYear $schoolYear;

    private AcademicYear $targetYear;

    private AcademicYear $higherYear;

    private SchoolClass $schoolClass;

    private SchoolClass $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Anos');
        $this->organization = $this->institution($this->head);
        $this->schoolClass = $this->makeClass($this->organization, '8.º Anos', [$this->head->id => 'owner']);
        $this->inTenant($this->organization, function (): void {
            $this->schoolYear = $this->schoolClass->academicYear;
            $this->targetYear = AcademicYear::factory()->recycle($this->organization)->create([
                'label' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-07-31', 'status' => AcademicYearStatus::Draft,
            ]);
            $this->higherYear = AcademicYear::factory()->recycle($this->organization)->create([
                'label' => '2026/2027 · Instituto Anos', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'education_level' => EducationLevel::Higher,
            ]);
            $this->unit = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $this->higherYear->id, 'subject_id' => Subject::factory()->recycle($this->organization)->create()->id, 'label' => 'UC Anos', 'grade_level' => null,
            ]);
            $this->unit->teachers()->attach($this->head->id, ['role' => 'owner']);
        });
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

    /** @return array<string, mixed> */
    private function props(string $uri): array
    {
        Inertia::flushShared();

        return AssertableInertia::fromTestResponse($this->actAs($this->head, $this->organization)->get($uri)->assertOk())->toArray()['props'];
    }

    #[Test]
    public function every_school_route_with_an_academic_year_parameter_sits_behind_the_school_year_guard(): void
    {
        $unguarded = [];

        foreach (RouteFacade::getRoutes() as $route) {
            if (in_array('academic_year', $route->parameterNames(), true)
                && ! str_starts_with((string) $route->getName(), 'higher-education.')
                && $route->getName() !== 'academic-years.select'
                && ! in_array('school-year', $route->gatherMiddleware(), true)) {
                $unguarded[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        // `academic-years/{ano}/select` fica de fora: a seleção do ano tem a sua própria lógica de contexto
        // (o contexto do superior da navegação vive noutra PR) e já não aceita anos de outro regime no contexto da escola.
        $this->assertSame([], $unguarded);
    }

    #[Test]
    public function preparing_a_school_year_lists_only_school_sources_and_refuses_a_unit_without_saving(): void
    {
        $props = $this->props("/academic-years/{$this->targetYear->ulid}/prepare");
        $labels = collect($props['classGroups'])->flatMap(fn (array $group): array => array_column($group['classes'], 'label'))->all();

        $this->assertContains('8.º Anos', $labels);
        $this->assertNotContains('UC Anos', $labels);

        $before = $this->snapshot();
        $this->actAs($this->head, $this->organization)->post("/academic-years/{$this->targetYear->ulid}/prepare", ['classes' => [['source' => $this->unit->ulid, 'label' => 'Copiada']]])->assertNotFound();
        $this->assertSame($before, $this->snapshot());

        $this->actAs($this->head, $this->organization)->post("/academic-years/{$this->targetYear->ulid}/prepare", ['classes' => [['source' => $this->schoolClass->ulid, 'label' => 'Copiada']]])->assertRedirect();
        $this->assertSame($before['classes'] + 1, $this->snapshot()['classes']);
    }

    #[Test]
    public function a_higher_education_year_is_refused_by_every_school_year_route_and_nothing_is_saved(): void
    {
        $year = $this->higherYear->ulid;
        $exception = ['starts_on' => '2026-12-24', 'ends_on' => '2026-12-26', 'kind' => 'holiday', 'label' => 'Natal fictício'];
        // Uma interrupção já existente num ano do superior (forjada ou importada): nem se edita nem se apaga pela escola.
        $existing = $this->inTenant($this->organization, fn () => AcademicCalendarException::factory()->recycle($this->organization)->create(['academic_year_id' => $this->higherYear->id]));
        $routes = [
            ['put', "/academic-years/{$year}/exceptions/{$existing->ulid}", $exception],
            ['delete', "/academic-years/{$year}/exceptions/{$existing->ulid}", []],
            ['get', "/academic-years/{$year}/prepare", []],
            ['post', "/academic-years/{$year}/prepare", ['classes' => [['source' => $this->schoolClass->ulid, 'label' => 'Modelo']]]],
            ['get', "/academic-years/{$year}/edit", []],
            ['put', "/academic-years/{$year}", ['label' => 'Outro nome']],
            ['delete', "/academic-years/{$year}", []],
            ['post', "/academic-years/{$year}/exceptions/impact", $exception],
            ['post', "/academic-years/{$year}/exceptions", $exception],
            ['get', "/academic-years/{$year}/holiday-suggestions", []],
            ['post', "/academic-years/{$year}/holiday-suggestions", []],
        ];

        foreach ($routes as [$method, $uri, $body]) {
            Inertia::flushShared();
            $before = $this->snapshot();

            $this->actAs($this->head, $this->organization)->{$method}($uri, $body)->assertNotFound();

            $this->assertSame($before, $this->snapshot(), "{$method} {$uri} gravou dados.");
        }

        // E a escola continua a abrir as suas.
        $this->actAs($this->head, $this->organization)->get("/academic-years/{$this->targetYear->ulid}/edit")->assertOk();
        $this->inTenant($this->organization, fn () => $this->assertSame($existing->title, AcademicCalendarException::query()->findOrFail($existing->id)->title));
    }

    #[Test]
    public function selecting_a_higher_education_year_never_becomes_the_school_year_of_the_session(): void
    {
        $session = fn (): array => ['academic_year_id' => $this->schoolYear->id];

        // Sem a capacidade: volta ao Painel e nada muda na sessão.
        $this->actAs($this->head, $this->organization)->withSession($session())
            ->post("/academic-years/{$this->higherYear->ulid}/select")
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('academic_year_id', $this->schoolYear->id)
            ->assertSessionMissing(HigherEducationContext::SESSION_KEY);

        // Com a capacidade: entra no contexto do superior, e o ano da escola da sessão fica o mesmo.
        $this->grantHigher();
        $this->actAs($this->head, $this->organization)->withSession($session())
            ->post("/academic-years/{$this->higherYear->ulid}/select")
            ->assertRedirect(route('higher-education.index'))
            ->assertSessionHas('academic_year_id', $this->schoolYear->id)
            ->assertSessionHas(HigherEducationContext::SESSION_KEY, $this->higherYear->id);
    }

    #[Test]
    public function reassignment_and_rectifications_list_only_school_classes(): void
    {
        $this->inTenant($this->organization, function (): void {
            SchoolClass::factory()->recycle($this->organization)->create(['academic_year_id' => $this->higherYear->id, 'subject_id' => $this->unit->subject_id, 'label' => 'UC Órfã', 'grade_level' => null, 'status' => 'preparation']);
            SchoolClass::factory()->recycle($this->organization)->create(['academic_year_id' => $this->schoolYear->id, 'subject_id' => $this->schoolClass->subject_id, 'label' => 'Turma Órfã', 'status' => 'preparation']);
        });

        $orphans = array_column($this->props('/classes/reassignment')['classes'], 'label');
        $this->assertContains('Turma Órfã', $orphans);
        $this->assertNotContains('UC Órfã', $orphans);

        $lessonClasses = array_column($this->props('/retificacoes')['lessonClasses'], 'label');
        $this->assertContains('8.º Anos', $lessonClasses);
        $this->assertNotContains('UC Anos', $lessonClasses);

        // Substituições: só as turmas da escola, e o «por atribuir» conta só a turma escolar órfã.
        $substitutions = $this->props('/classes/substitutions');
        $substitutionLabels = array_column(array_column($substitutions['classes'], null), 'label');
        $this->assertContains('8.º Anos', $substitutionLabels);
        $this->assertNotContains('UC Anos', $substitutionLabels);
        $this->assertSame(1, $substitutions['unassigned']);
    }

    #[Test]
    public function a_unit_never_reuses_a_school_subject_and_the_school_one_is_untouched(): void
    {
        $this->grantHigher();
        $schoolSubject = $this->inTenant($this->organization, fn () => $this->schoolClass->subject);
        $schoolSubject->forceFill(['code' => 'MATX'])->save();

        $this->actAs($this->head, $this->organization)->post('/superior/unidades', ['academic_year' => $this->higherYear->ulid, 'name' => 'Álgebra Linear', 'code' => 'MATX', 'label' => 'UC Álgebra'])
            ->assertRedirect()
            ->assertSessionHas('inertia.flash_data.toast.message', fn (string $message): bool => str_contains($message, 'O código MATX já é usado por uma disciplina da escola; foi atribuído o código '));

        $this->inTenant($this->organization, function () use ($schoolSubject): void {
            $unit = SchoolClass::query()->where('label', 'UC Álgebra')->firstOrFail();

            $this->assertNotSame($schoolSubject->id, $unit->subject_id);
            $this->assertSame('Álgebra Linear', $unit->subject->name);
            $this->assertNotSame('MATX', $unit->subject->code);
            $this->assertSame('MATX', $schoolSubject->fresh()->code);

            // Renomear a disciplina da escola não mexe na UC.
            $schoolSubject->forceFill(['name' => 'Matemática renomeada'])->save();
            $this->assertSame('Álgebra Linear', $unit->subject->fresh()->name);
        });
    }

    #[Test]
    public function a_unit_still_reuses_a_subject_used_only_by_higher_education(): void
    {
        $this->grantHigher();
        $this->inTenant($this->organization, fn () => $this->unit->subject->forceFill(['code' => 'SOSUP'])->save());

        $this->actAs($this->head, $this->organization)->post('/superior/unidades', ['academic_year' => $this->higherYear->ulid, 'name' => 'Outro nome', 'code' => 'SOSUP', 'label' => 'UC Partilhada'])->assertRedirect();

        $this->inTenant($this->organization, fn () => $this->assertSame($this->unit->subject_id, SchoolClass::query()->where('label', 'UC Partilhada')->firstOrFail()->subject_id));
    }

    #[Test]
    public function school_classes_and_calendar_and_timetable_bodies_refuse_a_unit(): void
    {
        $unitStudent = $this->enrolled($this->organization, $this->unit, 'Estudante Fictício Anos', number: 1);
        $this->assertNotNull($unitStudent);

        $before = $this->snapshot();
        $this->actAs($this->head, $this->organization)->post('/calendar/acontecimentos', ['school_class_ulids' => [$this->unit->ulid]])->assertInvalid(['school_class_ulids.0']);
        $this->actAs($this->head, $this->organization)->post('/timetable-activities', ['class_ulid' => $this->unit->ulid])->assertInvalid(['class_ulid']);
        $this->assertSame($before, $this->snapshot());
    }

    #[Test]
    public function deleting_a_report_of_another_organization_is_a_404_and_derive_refuses_a_unit_interim_assessment(): void
    {
        $interim = fn (SchoolClass $class) => $this->inTenant($this->organization, function () use ($class): InterimAssessment {
            $model = new InterimAssessment;
            $model->forceFill(['class_id' => $class->id, 'academic_period_id' => AcademicPeriod::factory()->recycle($this->organization)->create(['academic_year_id' => $class->academic_year_id])->id, 'created_by' => $this->head->id, 'name' => 'Intercalar fictícia', 'reference_date' => '2026-10-15', 'snapshot_version' => 1, 'snapshot' => [], 'snapshot_hash' => str_repeat('a', 64), 'created_at' => now()])->save();

            return $model;
        });
        $report = $this->inTenant($this->organization, fn () => Report::factory()->recycle($this->organization)->records()->finalized()->create(['created_by' => $this->head->id, 'academic_year_id' => $this->schoolClass->academic_year_id]));

        $before = $this->snapshot();
        $this->actAs($this->head, $this->organization)->post("/reports/{$report->ulid}/derivar", ['interim_assessment_id' => $interim($this->unit)->id])->assertInvalid(['interim_assessment_id']);
        $after = $this->snapshot();
        $this->assertSame($before['reports'], $after['reports']);

        $this->actAs($this->head, $this->organization)->post("/reports/{$report->ulid}/derivar", ['interim_assessment_id' => $interim($this->schoolClass)->id])->assertValid(['interim_assessment_id']);

        $otherHead = $this->plainUser('Responsável Outra');
        $other = $this->institution($otherHead);
        $foreign = $this->inTenant($other, fn () => Report::factory()->recycle($other)->create(['created_by' => $otherHead->id]));

        $this->actAs($this->head, $this->organization)->delete("/reports/{$foreign->ulid}")->assertNotFound();
        $this->inTenant($other, fn () => $this->assertTrue(Report::query()->whereKey($foreign->id)->exists()));
    }

    #[Test]
    public function the_school_catalogue_never_renames_or_deletes_a_subject_used_only_by_higher_education(): void
    {
        $unitSubject = $this->inTenant($this->organization, fn () => $this->unit->subject);
        $schoolSubject = $this->inTenant($this->organization, fn () => $this->schoolClass->subject);
        $before = $this->snapshot();

        $this->actAs($this->head, $this->organization)->put("/subjects/{$unitSubject->ulid}", ['name' => 'Renomeada pela escola', 'code' => 'RENX'])->assertNotFound();
        $this->actAs($this->head, $this->organization)->delete("/subjects/{$unitSubject->ulid}")->assertNotFound();
        $this->assertSame($before, $this->snapshot());
        $this->inTenant($this->organization, fn () => $this->assertSame($unitSubject->name, $unitSubject->fresh()?->name));

        // A da escola continua a editar-se.
        $this->actAs($this->head, $this->organization)->put("/subjects/{$schoolSubject->ulid}", ['name' => 'Matemática Renomeada Fictícia', 'code' => 'MATR'])->assertRedirect(route('subjects.index'));
        $this->inTenant($this->organization, fn () => $this->assertSame('Matemática Renomeada Fictícia', $schoolSubject->fresh()?->name));
    }

    #[Test]
    public function an_array_where_an_id_is_expected_is_a_validation_error_never_a_500(): void
    {
        $unitEnrollment = $this->enrolled($this->organization, $this->unit, 'Estudante Fictício Array', number: 1);
        $this->assertNotNull($unitEnrollment);
        $unitEnrollmentId = $this->inTenant($this->organization, fn (): int => (int) Enrollment::query()->where('class_id', $this->unit->id)->value('id'));

        // Pela regra, diretamente: um array nunca passa, nem com um id válido lá dentro.
        $this->inTenant($this->organization, function () use ($unitEnrollmentId): void {
            foreach ([
                ['class_id', [$this->schoolClass->id], new BelongsToCurrentOrganizationSchoolClass],
                ['class_id', [$this->unit->id], new BelongsToCurrentOrganizationSchoolClass],
                ['enrollment_id', [$unitEnrollmentId], new BelongsToCurrentOrganizationSchoolEnrollment],
                ['class_id', ['id' => $this->schoolClass->id], new BelongsToCurrentOrganization(SchoolClass::class)],
            ] as [$field, $value, $rule]) {
                $this->assertTrue(Validator::make([$field => $value], [$field => [$rule]])->fails(), "{$field} com um array passou na regra.");
            }
        });

        // Por HTTP: 422 (erro de sessão), nada gravado.
        $before = $this->snapshot();
        $this->actAs($this->head, $this->organization)->post('/reports', ['type' => 'student', 'class_id' => [$this->unit->id], 'enrollment_id' => [$unitEnrollmentId]])
            ->assertInvalid(['class_id', 'enrollment_id']);
        $this->assertSame($before, $this->snapshot());
    }

    private function grantHigher(): void
    {
        $this->head->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $this->head, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($this->organization);
        $this->head->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
    }
}
