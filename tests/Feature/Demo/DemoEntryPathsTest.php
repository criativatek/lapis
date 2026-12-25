<?php

namespace Tests\Feature\Demo;

use App\Models\AcademicYear;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Demo\Concerns\EnablesDemoClass;
use Tests\TestCase;

/**
 * Os PERCURSOS DE ENTRADA (demo-E). A escolha do percurso é só apresentação
 * (`resources/js/lib/demoEntry.ts`, preferência no browser); aqui prova-se o
 * que o servidor tem de garantir:
 *
 * - o Painel de uma conta nova diz o que os percursos precisam de saber (sem
 *   turma, sem perfil) e o destino real de «Começar»; o de uma conta que já
 *   trabalha diz que tem turma (não vê nada imposto);
 * - «Experimentar» chega à pauta da demonstração;
 * - entrar na demonstração não cria nada, e a turma fictícia não aparece nas
 *   listas reais de turmas, alunos nem relatórios.
 */
class DemoEntryPathsTest extends TestCase
{
    use EnablesDemoClass, RefreshDatabase;

    /** @var list<string> */
    private const DEMO_PAGES = ['/demonstracao', '/demonstracao/pauta', '/demonstracao/dominios', '/demonstracao/avaliacao', '/demonstracao/evolucao', '/demonstracao/reuniao'];

    /** @var list<string> */
    private const REAL_LISTS = ['/classes', '/students', '/reports'];

    /** Tabelas onde a turma fictícia apareceria se a entrada criasse dados. @var list<string> */
    private const REAL_TABLES = ['classes', 'students', 'student_identities', 'enrollments', 'instruments', 'student_item_scores', 'classifications', 'reports', 'assessment_profiles', 'subjects', 'academic_years'];

    #[Test]
    public function a_new_account_dashboard_says_it_has_no_class_nor_profile_and_where_starting_leads(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher)->get(route('dashboard'))->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('readiness.has_class', false)
                ->where('readiness.items.3.id', 'assessment_profile')
                ->where('readiness.items.3.completed', false)
                ->missing('readiness.prepare_year')
                // «Começar com as minhas turmas»: sem ano letivo, o percurso real começa por ele.
                ->where('firstSteps.items.0.id', 'class')
                ->where('firstSteps.items.0.cta.href', route('academic-years.create')),
        );
    }

    #[Test]
    public function with_a_year_and_subjects_starting_leads_to_the_first_class(): void
    {
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();
        $this->forTenant($organization, function () use ($organization): void {
            AcademicYear::factory()->recycle($organization)->create(['status' => 'active']);
            Subject::factory()->recycle($organization)->create();
        });

        $this->actingAs($teacher)->get(route('dashboard'))->assertInertia(
            fn (Assert $page) => $page
                ->where('readiness.has_class', false)
                ->where('firstSteps.items.0.cta.href', route('classes.create')),
        );
    }

    #[Test]
    public function an_account_that_already_works_has_a_class_so_nothing_is_imposed(): void
    {
        [$teacher] = $this->teacherWithAClass();

        $this->actingAs($teacher)->get(route('dashboard'))->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('readiness.has_class', true),
        );
    }

    #[Test]
    public function trying_reaches_the_demo_sheet(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher)->get('/demonstracao')->assertRedirect('/demonstracao/pauta');
        $this->actingAs($teacher)->get('/demonstracao/pauta')->assertOk()->assertInertia(
            fn (Assert $page) => $page->component('demo/EvaluationSheet'),
        );
    }

    #[Test]
    public function entering_the_demo_creates_nothing_and_it_stays_out_of_the_real_lists_of_a_new_account(): void
    {
        $teacher = User::factory()->create();
        $before = $this->counts();

        $this->openEveryDemoPage($teacher);

        $this->assertSame($before, $this->counts());
        $this->actingAs($teacher)->get('/classes')->assertOk()->assertInertia(fn (Assert $page) => $page->where('classes', []));
        $this->actingAs($teacher)->get('/students')->assertOk()->assertInertia(fn (Assert $page) => $page->where('students.total', 0)->where('students.data', []));
        $this->actingAs($teacher)->get('/reports')->assertOk()->assertInertia(fn (Assert $page) => $page->where('reports', [])->where('total', 0));
        $this->assertListsShowNothingFictitious($teacher);
    }

    #[Test]
    public function in_an_account_that_already_works_the_real_lists_keep_only_the_real_class(): void
    {
        [$teacher, $class] = $this->teacherWithAClass();
        $before = $this->counts();

        $this->openEveryDemoPage($teacher);

        $this->assertSame($before, $this->counts());
        $this->actingAs($teacher)->get('/classes')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('classes', 1)->where('classes.0.ulid', $class->ulid),
        );
        $this->assertListsShowNothingFictitious($teacher);
    }

    private function openEveryDemoPage(User $teacher): void
    {
        foreach (self::DEMO_PAGES as $url) {
            $response = $this->actingAs($teacher)->get($url);
            $url === '/demonstracao' ? $response->assertRedirect('/demonstracao/pauta') : $response->assertOk();
        }
    }

    /** As listas reais não trazem nada da turma fictícia: nem o nome, nem os alunos, nem o código. */
    private function assertListsShowNothingFictitious(User $teacher): void
    {
        foreach (self::REAL_LISTS as $url) {
            $page = json_encode($this->pageOf($this->actingAs($teacher)->get($url)->assertOk()), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $this->assertStringNotContainsString('fictí', $page, $url);
            $this->assertStringNotContainsString('PT7DEMO', $page, $url);
            $this->assertStringNotContainsString('7.º X', $page, $url);
        }
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function pageOf(TestResponse $response): array
    {
        /** @var array<string, mixed> $page */
        $page = $response->viewData('page');

        return $page;
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return collect(self::REAL_TABLES)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    }

    /** @return array{0: User, 1: SchoolClass} */
    private function teacherWithAClass(): array
    {
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();
        $class = $this->forTenant($organization, function () use ($organization, $teacher): SchoolClass {
            $year = AcademicYear::factory()->recycle($organization)->create(['status' => 'active']);
            $subject = Subject::factory()->recycle($organization)->create();
            $class = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id]);
            $class->teachers()->attach($teacher, ['role' => 'owner']);

            return $class;
        });

        return [$teacher, $class];
    }

    /**
     * @template TValue
     *
     * @param  callable(): TValue  $callback
     * @return TValue
     */
    private function forTenant(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }
}
