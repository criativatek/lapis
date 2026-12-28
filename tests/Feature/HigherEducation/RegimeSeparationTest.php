<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\EducationLevel;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Dashboard\Concerns\BuildsDashboardFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * Separação total entre regimes: o básico/secundário nunca mostra nem aceita anos, turmas ou
 * unidades curriculares do ensino superior, e o superior nunca mostra os da escola. Dados fictícios.
 * O relógio fica PARADO (BuildsDashboardFixtures) antes de se criar dados.
 */
class RegimeSeparationTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsDashboardFixtures, RefreshDatabase;

    private AcademicYear $schoolYear;

    private AcademicYear $higherYear;

    private SchoolClass $higherClass;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDashboardFixtures();

        $this->schoolYear = $this->inTenant($this->organization, function (): AcademicYear {
            $year = $this->schoolClass->academicYear;
            $year->forceFill(['status' => AcademicYearStatus::Active, 'label' => '2026/2027'])->save();

            return $year;
        });

        // Mais recente, ativo e a conter «hoje»: se a escola o visse, seria ele o «ano corrente».
        $this->higherYear = $this->makeHigherYear('2026/2027 · Politécnico', '2026-10-01', '2027-07-31', AcademicYearStatus::Active);
        $this->higherClass = $this->makeHigherClass($this->higherYear);
        $this->grantHigherEducation();
    }

    #[Test]
    public function the_shared_year_selector_only_lists_the_school_year_even_when_the_session_asks_for_the_higher_one(): void
    {
        foreach ([[], ['academic_year_id' => $this->higherYear->id]] as $session) {
            $this->asTeacher()->withSession($session)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
                ->has('selectableAcademicYears', 1)
                ->where('selectableAcademicYears.0.ulid', $this->schoolYear->ulid)
                ->where('selectableAcademicYears.0.is_current', true)
                ->where('workContext.academicYear', $this->schoolYear->label));
        }
    }

    #[Test]
    public function the_painel_ignores_the_higher_education_year_and_unit(): void
    {
        // Um segundo professor só tem o superior: o Painel não o trata como quem já tem ano nem turma.
        $onlyHigher = User::factory()->create();
        $organization = $onlyHigher->personalOrganization();
        $this->subscribeToPro($organization);
        $year = $this->makeHigherYear('2026/2027 · Instituto', '2026-09-01', '2027-07-31', AcademicYearStatus::Draft, $organization);
        $class = $this->makeHigherClass($year, $organization, $onlyHigher);

        $this->actingAs($onlyHigher)->withSession(['organization_id' => $organization->id])->get(route('dashboard'))
            ->assertInertia(function (Assert $page): void {
                $props = $page->toArray()['props'];
                $this->assertFalse($props['readiness']['can_work']);
                $steps = collect($props['firstSteps']['items'] ?? $props['firstSteps']);
                $this->assertFalse($steps->firstWhere('id', 'class')['completed']);
                $this->assertFalse($steps->firstWhere('id', 'student')['completed']);
                $this->assertStringNotContainsString('Ativar ano letivo', json_encode($props['readiness']));
                $this->assertSame(0, $props['dashboard']['context']['class_count'] ?? 0);
            });
        $this->assertNotNull($class);
    }

    #[Test]
    public function a_draft_higher_year_does_not_offer_to_activate_a_school_year(): void
    {
        $this->makeHigherYear('2027/2028 · Politécnico', '2027-10-01', '2028-07-31', AcademicYearStatus::Draft);

        $this->asTeacher()->get(route('dashboard'))->assertInertia(function (Assert $page): void {
            $props = $page->toArray()['props'];
            $this->assertStringNotContainsString('Ativar ano letivo', json_encode($props['readiness']));
            $this->assertStringNotContainsString('2027/2028', json_encode($props['readiness']));
        });
    }

    #[Test]
    public function the_class_list_and_the_pautas_list_never_show_the_unit(): void
    {
        $this->asTeacher()->get(route('classes.index', ['ano' => 'todos']))->assertInertia(fn (Assert $page) => $page
            ->has('classes', 1)
            ->where('classes.0.ulid', $this->schoolClass->ulid));

        $this->asTeacher()->get(route('evaluation-sheets.index'))->assertInertia(fn (Assert $page) => $page
            ->has('classes', 1)
            ->where('classes.0.ulid', $this->schoolClass->ulid));

        $this->asTeacher()->get(route('classes.create'))->assertInertia(fn (Assert $page) => $page
            ->has('academicYears', 1)
            ->where('academicYears.0.id', $this->schoolYear->id));
    }

    #[Test]
    public function a_school_class_cannot_be_created_in_a_higher_education_year(): void
    {
        $this->asTeacher()->post(route('classes.store'), [
            'academic_year_id' => $this->higherYear->id,
            'subject_id' => $this->schoolClass->subject_id,
            'label' => 'Turma indevida',
        ])->assertSessionHasErrors('academic_year_id');
    }

    #[Test]
    public function pauta_results_and_inovar_answer_404_for_a_unit_and_work_for_a_school_class(): void
    {
        $period = $this->firstPeriod->ulid;
        $routes = [
            ['get', '/classes/%s/pauta-avaliacao'],
            ['get', "/classes/%s/pauta-avaliacao/{$period}"],
            ['get', "/classes/%s/pauta-avaliacao/csv/{$period}"],
            ['get', "/classes/%s/pauta-avaliacao/xlsx/{$period}"],
            ['get', "/classes/%s/pauta-avaliacao/impressao/{$period}"],
            ['get', "/classes/%s/pauta-avaliacao/impressao/{$period}/pdf"],
            ['get', "/classes/%s/pauta-avaliacao/pacote-reuniao/{$period}"],
            ['post', "/classes/%s/pauta-avaliacao/{$period}/guardar"],
            ['get', '/classes/%s/pauta-avaliacao/historico'],
            ['get', '/classes/%s/pauta-avaliacao/historico/comparar'],
            ['get', '/classes/%s/results/quadro-sintese'],
            ['get', '/classes/%s/results/quadro-sintese/xlsx'],
            ['get', "/classes/%s/results/{$period}"],
            ['get', "/classes/%s/results/estatistica/{$period}"],
            ['get', "/classes/%s/pauta-avaliacao/inovar/{$period}"],
            ['post', "/classes/%s/pauta-avaliacao/inovar/{$period}"],
            ['get', "/classes/%s/exports/inovar/{$period}"],
            ['post', "/classes/%s/exports/inovar/{$period}"],
            ['get', "/classes/%s/classifications/{$period}"],
            ['get', '/classes/%s/instruments/create'],
            ['get', '/classes/%s/records'],
            ['get', '/classes/%s/interventions'],
            ['get', "/classes/%s/self-assessments/{$period}"],
            ['get', '/classes/%s/evolucao'],
            ['get', '/classes/%s'],
            ['get', '/classes/%s/edit'],
            ['get', '/classes/%s/notebook'],
            ['get', '/classes/%s/characterisation'],
            ['get', '/reports/contexto/%s'],
            ['get', '/reports/turma/%s/mapa-de-medidas'],
        ];

        foreach ($routes as [$method, $template]) {
            $this->asTeacher()->{$method}(sprintf($template, $this->higherClass->ulid))
                ->assertNotFound("{$method} {$template} devia dar 404 para uma unidade do superior");

            $status = $this->asTeacher()->{$method}(sprintf($template, $this->schoolClass->ulid))->getStatusCode();
            $this->assertNotSame(404, $status, "{$method} {$template} deixou de funcionar para uma turma da escola ({$status})");
        }
    }

    #[Test]
    public function every_school_class_route_carries_the_guard_except_the_higher_education_area(): void
    {
        $unguarded = [];

        foreach (Route::getRoutes() as $route) {
            if (! str_contains($route->uri(), '{class}') || str_starts_with((string) $route->getName(), 'higher-education.')) {
                continue;
            }

            // `Route::redirect()` só reescreve o URL: o destino já está guardado.
            if (str_contains($route->getActionName(), 'RedirectController')) {
                continue;
            }

            if (! in_array('school-class', $route->gatherMiddleware(), true)) {
                $unguarded[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertSame([], $unguarded, 'Rotas por turma sem a guarda `school-class`.');
    }

    #[Test]
    public function the_higher_education_area_shows_no_school_year_or_class_and_refuses_a_school_class(): void
    {
        $this->asTeacher()->get('/superior')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('higher-education/Index')
            ->has('years', 1)
            ->where('years.0.ulid', $this->higherYear->ulid)
            ->has('years.0.units', 1)
            ->where('years.0.units.0.ulid', $this->higherClass->ulid));

        $this->asTeacher()->get("/superior/unidades/{$this->higherClass->ulid}")->assertOk();
        $this->asTeacher()->get("/superior/unidades/{$this->schoolClass->ulid}")->assertNotFound();
        $this->asTeacher()->post('/superior/unidades', [
            'academic_year' => $this->schoolYear->ulid, 'name' => 'Unidade Fictícia', 'label' => 'Turma Teste',
        ])->assertNotFound();
    }

    #[Test]
    public function a_higher_education_year_may_share_the_name_of_a_school_year_but_not_repeat_its_own_institution(): void
    {
        // E5: a unicidade é por (nível, instituição, designação) — a escola e o superior coexistem.
        $this->asTeacher()->post('/superior/anos', [
            'label' => $this->schoolYear->label, 'starts_on' => '2027-10-01', 'ends_on' => '2028-07-31', 'institution_name' => 'Instituição Fictícia',
        ])->assertSessionHasNoErrors();

        // Na mesma instituição, repetir a designação é recusado com uma mensagem (nunca um erro 500).
        $this->asTeacher()->post('/superior/anos', [
            'label' => $this->schoolYear->label, 'starts_on' => '2027-10-01', 'ends_on' => '2028-07-31', 'institution_name' => 'Instituição Fictícia',
        ])->assertSessionHasErrors(['label' => 'Já existe um ano letivo do Ensino Superior com esta designação para esta instituição. Escolha outra designação ou indique outra instituição.']);
    }

    #[Test]
    public function a_school_year_may_share_the_name_of_a_higher_education_year_but_not_of_another_school_year(): void
    {
        $this->asTeacher()->post(route('academic-years.store'), [
            'label' => $this->higherYear->label, 'starts_on' => '2028-09-01', 'ends_on' => '2029-08-31', 'status' => 'draft',
            'country_code' => 'PT',
            'periods' => [['label' => '1.º Semestre', 'kind' => 'semester', 'sequence' => 1, 'starts_on' => '2028-09-01', 'ends_on' => '2029-01-31']],
        ])->assertSessionHasNoErrors();

        $this->asTeacher()->post(route('academic-years.store'), [
            'label' => $this->schoolYear->label, 'starts_on' => '2029-09-01', 'ends_on' => '2030-08-31', 'status' => 'draft',
            'country_code' => 'PT',
            'periods' => [['label' => '1.º Semestre', 'kind' => 'semester', 'sequence' => 1, 'starts_on' => '2029-09-01', 'ends_on' => '2030-01-31']],
        ])->assertSessionHasErrors('label');
    }

    #[Test]
    public function an_account_without_higher_education_years_sees_no_difference(): void
    {
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();
        $this->subscribeToPro($organization);
        $year = $this->inTenant($organization, fn (): AcademicYear => AcademicYear::factory()->recycle($organization)->active()->create(['starts_on' => '2026-09-01', 'ends_on' => '2027-06-30']));
        $class = $this->inTenant($organization, function () use ($organization, $year, $teacher): SchoolClass {
            $class = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $year->id]);
            $class->teachers()->attach($teacher, ['role' => 'owner']);

            return $class;
        });
        $acting = fn () => $this->actingAs($teacher)->withSession(['organization_id' => $organization->id]);

        $acting()->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->has('selectableAcademicYears', 1)
            ->where('selectableAcademicYears.0.ulid', $year->ulid)
            ->where('workContext.academicYear', $year->label)
            ->where('readiness.can_work', true));
        $acting()->get(route('classes.index'))->assertInertia(fn (Assert $page) => $page->has('classes', 1)->where('classes.0.ulid', $class->ulid));
        $acting()->get(route('evaluation-sheets.index'))->assertInertia(fn (Assert $page) => $page->has('classes', 1));
        $acting()->get(route('classes.show', $class))->assertOk();
    }

    private function makeHigherYear(string $label, string $startsOn, string $endsOn, AcademicYearStatus $status, ?Organization $organization = null): AcademicYear
    {
        $organization ??= $this->organization;

        return $this->inTenant($organization, fn (): AcademicYear => AcademicYear::factory()->recycle($organization)->create([
            'label' => $label, 'starts_on' => $startsOn, 'ends_on' => $endsOn, 'status' => $status,
            'education_level' => EducationLevel::Higher, 'institution_name' => 'Instituição Fictícia',
        ]));
    }

    private function makeHigherClass(AcademicYear $year, ?Organization $organization = null, ?User $teacher = null): SchoolClass
    {
        $organization ??= $this->organization;
        $teacher ??= $this->teacher;

        return $this->inTenant($organization, function () use ($organization, $year, $teacher): SchoolClass {
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => Subject::factory()->recycle($organization)->create()->id,
                'label' => 'Turma Superior Fictícia',
                'grade_level' => null,
            ]);
            $class->teachers()->attach($teacher, ['role' => 'owner']);

            return $class;
        });
    }

    private function grantHigherEducation(): void
    {
        $this->teacher->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $this->teacher, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($this->organization);
        $this->teacher->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
    }
}
