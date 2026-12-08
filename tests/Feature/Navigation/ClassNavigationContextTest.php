<?php

namespace Tests\Feature\Navigation;

use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\ClassStatus;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\OrganizationType;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * E11 — navegação e integração funcional: o que a turma, a lista de turmas e as
 * listas «Escolha a turma» dizem ao professor, sem tocar nos menus.
 */
class ClassNavigationContextTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        // Antes de criar dados (CLAUDE.md): os anos abaixo são datas fixas.
        $this->travelTo('2026-12-08 10:00:00');

        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
    }

    protected function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    protected function year(int $startYear, AcademicYearStatus $status = AcademicYearStatus::Closed): AcademicYear
    {
        return $this->inTenant(fn (): AcademicYear => AcademicYear::query()
            ->where('label', sprintf('%d/%d', $startYear, $startYear + 1))->first()
            ?? AcademicYear::factory()->recycle($this->organization)->create([
                'label' => sprintf('%d/%d', $startYear, $startYear + 1),
                'starts_on' => sprintf('%d-09-01', $startYear),
                'ends_on' => sprintf('%d-08-31', $startYear + 1),
                'status' => $status,
            ]));
    }

    protected function makeClass(string $label, AcademicYear $year, string $role = 'owner', ?User $teacher = null): SchoolClass
    {
        return $this->inTenant(function () use ($label, $year, $role, $teacher): SchoolClass {
            $class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->getKey(),
                'subject_id' => Subject::factory()->recycle($this->organization)->create()->getKey(),
                'label' => $label,
                'status' => ClassStatus::Active,
            ]);
            $class->teachers()->attach($teacher ?? $this->teacher, ['role' => $role]);

            return $class;
        });
    }

    protected function colleague(SchoolClass $class, string $role): User
    {
        $colleague = User::factory()->create();
        $colleague->organizations()->attach($this->organization, ['joined_at' => now()]);
        $this->inTenant(fn () => $class->teachers()->attach($colleague, ['role' => $role]));

        return $colleague;
    }

    protected function asMember(User $user): static
    {
        return $this->withSession(['organization_id' => $this->organization->id])->actingAs($user);
    }

    protected function upgradeTo(string $planKey): void
    {
        $version = Plan::where('key', $planKey)->firstOrFail()->currentVersionOrFail();

        OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())
            ->update(['plan_id' => $version->plan_id, 'plan_version_id' => $version->getKey(), 'status' => SubscriptionStatus::Active, 'starts_at' => Carbon::now()->subDay()]);
        app(Entitlements::class)->flush();
    }

    // ------------------------------------------------------------ 1: atalhos

    #[Test]
    public function the_class_page_offers_shortcuts_with_the_class_already_chosen(): void
    {
        $class = $this->makeClass('7.º A', $this->year(2026, AcademicYearStatus::Active));

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}")->assertInertia(function (AssertableInertia $page) use ($class): void {
            $shortcuts = collect($page->toArray()['props']['shortcuts'])->keyBy('key');

            $this->assertSame("/classes/{$class->ulid}/instruments/create", $shortcuts['instruments']['href']);
            $this->assertSame("/classes/{$class->ulid}/classifications", $shortcuts['classifications']['href']);
            $this->assertSame("/classes/{$class->ulid}/pauta-avaliacao", $shortcuts['evaluation-sheet']['href']);
            $this->assertSame("/classes/{$class->ulid}/results/estatistica", $shortcuts['results']['href']);
            $this->assertSame("/classes/{$class->ulid}/records", $shortcuts['records']['href']);
            $this->assertSame("/classes/{$class->ulid}/interventions", $shortcuts['interventions']['href']);
        });
    }

    #[Test]
    public function the_lessons_shortcut_only_exists_with_the_lessons_module(): void
    {
        $class = $this->makeClass('7.º A', $this->year(2026, AcademicYearStatus::Active));

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}")->assertInertia(function (AssertableInertia $page): void {
            $this->assertNotContains('lessons', array_column($page->toArray()['props']['shortcuts'], 'key'));
        });

        $this->upgradeTo('pro');

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}")->assertInertia(function (AssertableInertia $page) use ($class): void {
            $lessons = collect($page->toArray()['props']['shortcuts'])->firstWhere('key', 'lessons');

            $this->assertSame("/lessons?view=turma&class={$class->ulid}", $lessons['href']);
        });
    }

    #[Test]
    public function an_observer_gets_the_reading_shortcuts_but_not_the_one_that_writes(): void
    {
        $class = $this->makeClass('7.º A', $this->year(2026, AcademicYearStatus::Active));
        $observer = $this->colleague($class, 'observer');

        $this->asMember($observer)->get("/classes/{$class->ulid}")->assertInertia(function (AssertableInertia $page): void {
            $keys = array_column($page->toArray()['props']['shortcuts'], 'key');

            $this->assertNotContains('instruments', $keys);
            $this->assertContains('classifications', $keys);
            $this->assertContains('evaluation-sheet', $keys);
        });
    }

    // ------------------------------------------------ 4: lista de turmas e ano

    #[Test]
    public function the_class_list_defaults_to_the_selected_academic_year_and_offers_all_years(): void
    {
        $current = $this->year(2026, AcademicYearStatus::Active);
        $older = $this->year(2025);
        $this->makeClass('7.º A', $current);
        $this->makeClass('8.º B', $older);

        $this->actingAs($this->teacher)->get('/classes')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('classes', 1)
            ->where('classes.0.label', '7.º A')
            ->where('yearFilter.label', '2026/2027')
            ->where('yearFilter.showingAll', false)
            ->where('yearFilter.otherYearsCount', 1));

        $this->get('/classes?ano=todos')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('classes', 2)
            ->where('yearFilter.showingAll', true));
    }

    #[Test]
    public function the_class_list_follows_the_year_chosen_in_the_chip(): void
    {
        $this->year(2026, AcademicYearStatus::Active);
        $older = $this->year(2025);
        $this->makeClass('7.º A', $this->year(2026));
        $this->makeClass('8.º B', $older);

        $this->actingAs($this->teacher)->post(route('academic-years.select', $older));

        $this->get('/classes')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('classes', 1)
            ->where('classes.0.label', '8.º B'));
    }

    #[Test]
    public function archived_classes_stay_reachable_from_every_year(): void
    {
        $this->year(2026, AcademicYearStatus::Active);
        $old = $this->makeClass('8.º B', $this->year(2025));
        $this->inTenant(fn () => $old->forceFill(['archived_at' => now(), 'status' => ClassStatus::Archived])->save());

        $this->actingAs($this->teacher)->get('/classes/archived')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('classes', 1)
            ->where('classes.0.label', '8.º B'));
    }

    // ----------------------------------------------------- 8: «Retificações»

    #[Test]
    public function rectifications_in_the_menu_is_only_for_the_owner_of_an_institution(): void
    {
        $this->upgradeTo('institutional');

        $keys = fn (AssertableInertia $page): array => collect($page->toArray()['props']['nav']['sections'])
            ->flatMap(fn (array $section): array => array_column($section['items'], 'key'))
            ->all();

        $this->actingAs($this->teacher)->get('/dashboard')->assertInertia(function (AssertableInertia $page) use ($keys): void {
            $this->assertNotContains('rectifications', $keys($page));
            $this->assertContains('team', $keys($page));
        });

        DB::table('organizations')->where('id', $this->organization->id)
            ->update(['type' => OrganizationType::Institutional->value]);
        app(CurrentOrganization::class)->forget();
        app(Entitlements::class)->flush();

        $this->actingAs($this->teacher)->get('/dashboard')->assertInertia(function (AssertableInertia $page) use ($keys): void {
            $this->assertContains('rectifications', $keys($page));
        });
    }

    // ------------------------------------------------------- 5: listas de turma

    #[Test]
    public function the_three_class_pickers_order_by_most_recent_year_then_label(): void
    {
        $this->year(2026, AcademicYearStatus::Active);
        $this->makeClass('10.º A', $this->year(2025));
        $this->makeClass('7.º B', $this->year(2026));
        $this->makeClass('7.º A', $this->year(2026));
        $this->makeClass('9.º A', $this->year(2025));
        $expected = ['7.º A', '7.º B', '9.º A', '10.º A'];

        foreach (['/avaliacao/pautas', '/results', '/evolucao'] as $url) {
            $this->actingAs($this->teacher)->get($url)->assertInertia(function (AssertableInertia $page) use ($expected, $url): void {
                $classes = $page->toArray()['props']['classes'];

                $this->assertSame($expected, array_column($classes, 'label'), $url);
                $this->assertSame(['2026/2027', '2026/2027', '2025/2026', '2025/2026'], array_column($classes, 'academic_year'), $url);
            });
        }
    }

    // ------------------------------------------- 6: eliminar só a quem pode

    #[Test]
    public function only_the_owner_is_offered_permanent_deletion(): void
    {
        $class = $this->makeClass('7.º A', $this->year(2026, AcademicYearStatus::Active));
        $this->inTenant(fn () => $class->forceFill(['status' => ClassStatus::Preparation])->save());
        $coTeacher = $this->colleague($class, 'co_teacher');
        $observer = $this->colleague($class, 'observer');

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('schoolClass.can_delete_in_preparation', true));

        foreach ([$coTeacher, $observer] as $other) {
            $this->asMember($other)->get("/classes/{$class->ulid}")
                ->assertInertia(fn (AssertableInertia $page) => $page->where('schoolClass.can_delete_in_preparation', false));
        }
    }

    #[Test]
    public function only_the_owner_is_offered_deletion_of_an_archived_class_past_retention(): void
    {
        $class = $this->makeClass('7.º A', $this->year(2020));
        $this->inTenant(fn () => $class->forceFill(['archived_at' => now()->subYears(4), 'status' => ClassStatus::Archived])->save());
        $coTeacher = $this->colleague($class, 'co_teacher');

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('schoolClass.is_eligible_for_deletion', true)
            ->where('schoolClass.retention_elapsed', true));

        $this->asMember($coTeacher)->get("/classes/{$class->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('schoolClass.is_eligible_for_deletion', false)
            ->where('schoolClass.retention_elapsed', true));
    }

    // -------------------------------------------- 7: «Configurar horários»

    #[Test]
    public function configure_schedules_is_only_offered_with_the_lessons_module(): void
    {
        $this->makeClass('7.º A', $this->year(2026, AcademicYearStatus::Active));

        $this->actingAs($this->teacher)->get('/classes')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canConfigureSchedules', false));

        $this->upgradeTo('pro');

        $this->get('/classes')->assertInertia(fn (AssertableInertia $page) => $page->where('canConfigureSchedules', true));
    }

    // ------------------------------------------------ 9: do aluno para Registos

    #[Test]
    public function records_accept_a_way_back_to_the_student_of_the_same_class_only(): void
    {
        $class = $this->makeClass('7.º A', $this->year(2026, AcademicYearStatus::Active));
        $other = $this->makeClass('7.º B', $this->year(2026));
        $student = "/classes/{$class->ulid}/evolucao/01JABCDEFGHJKMNPQRSTVWXYZ0";

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/records?".http_build_query(['voltar' => $student]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('backUrl', $student)
                ->where('backLabel', 'Voltar ao aluno'));

        foreach (["/classes/{$other->ulid}/evolucao/01JABCDEFGHJKMNPQRSTVWXYZ0", 'https://example.com/records', '//example.com/records'] as $foreign) {
            $this->get("/classes/{$class->ulid}/records?".http_build_query(['voltar' => $foreign]))
                ->assertInertia(fn (AssertableInertia $page) => $page->where('backUrl', null)->where('backLabel', null));
        }

        $this->get("/classes/{$class->ulid}/records?voltar=/records%3Fview%3Dlateness")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('backUrl', '/records?view=lateness')
                ->where('backLabel', 'Voltar à consulta'));
    }
}
