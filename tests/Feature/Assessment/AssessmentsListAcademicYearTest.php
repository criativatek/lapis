<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\ClassStatus;
use App\Models\Instrument;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A lista global de elementos de avaliação (`/assessments`) segue o ano letivo
 * escolhido na barra superior, tal como `/classes` (decisão de 2026-12-09): por
 * omissão só os elementos desse ano, `?ano=todos` para os consultar todos, e os
 * filtros da página só oferecem valores do ano em vista.
 */
class AssessmentsListAcademicYearTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // O relógio fixa-se antes de qualquer dado (os anos abaixo são datas fixas).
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
        return $this->inTenant(fn (): AcademicYear => AcademicYear::query()->where('label', sprintf('%d/%d', $startYear, $startYear + 1))->first()
            ?? AcademicYear::factory()->recycle($this->organization)->create([
                'label' => sprintf('%d/%d', $startYear, $startYear + 1),
                'starts_on' => sprintf('%d-09-01', $startYear),
                'ends_on' => sprintf('%d-08-31', $startYear + 1),
                'status' => $status,
            ]));
    }

    /** @return array{class: SchoolClass, period: AcademicPeriod, instrument: Instrument} */
    protected function element(AcademicYear $year, string $classLabel, string $title, string $role = 'owner'): array
    {
        return $this->inTenant(function () use ($year, $classLabel, $title, $role): array {
            $period = AcademicPeriod::factory()->recycle($this->organization)->for($year)->create([
                'label' => "Período {$classLabel}",
                'sequence' => AcademicPeriod::query()->where('academic_year_id', $year->getKey())->count() + 1,
            ]);
            $class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->getKey(),
                'subject_id' => Subject::factory()->recycle($this->organization)->create()->getKey(),
                'label' => $classLabel,
                'status' => ClassStatus::Active,
            ]);
            $class->teachers()->attach($this->teacher, ['role' => $role]);
            $instrument = Instrument::factory()->recycle($this->organization)->create([
                'class_id' => $class->getKey(),
                'academic_period_id' => $period->getKey(),
                'title' => $title,
            ]);

            return compact('class', 'period', 'instrument');
        });
    }

    #[Test]
    public function the_list_defaults_to_the_selected_year_and_offers_the_others(): void
    {
        $current = $this->element($this->year(2026, AcademicYearStatus::Active), '7.º A', 'Teste atual');
        $this->element($this->year(2025), '8.º B', 'Teste antigo');

        $this->actingAs($this->teacher)->get('/assessments')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('assessments/Index')
            ->has('assessments', 1)
            ->where('assessments.0.ulid', $current['instrument']->ulid)
            ->where('yearFilter.label', '2026/2027')
            ->where('yearFilter.showingAll', false)
            ->where('yearFilter.otherYearsCount', 1));

        $this->get('/assessments?ano=todos')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('assessments', 2)
            ->where('yearFilter.showingAll', true)
            ->where('yearFilter.otherYearsCount', 0));
    }

    #[Test]
    public function the_list_follows_the_year_chosen_in_the_chip(): void
    {
        $this->year(2026, AcademicYearStatus::Active);
        $older = $this->year(2025);
        $this->element($this->year(2026), '7.º A', 'Teste atual');
        $old = $this->element($older, '8.º B', 'Teste antigo');

        $this->actingAs($this->teacher)->post(route('academic-years.select', $older));

        $this->get('/assessments')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('assessments', 1)
            ->where('assessments.0.ulid', $old['instrument']->ulid)
            ->where('yearFilter.label', '2025/2026'));
    }

    #[Test]
    public function the_filters_only_offer_values_of_the_year_in_view(): void
    {
        $current = $this->element($this->year(2026, AcademicYearStatus::Active), '7.º A', 'Teste atual');
        $old = $this->element($this->year(2025), '8.º B', 'Teste antigo');

        $this->actingAs($this->teacher)->get('/assessments')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('periodOptions', 1)
            ->where('periodOptions.0.id', $current['period']->getKey())
            ->has('classOptions', 1)
            ->where('classOptions.0.ulid', $current['class']->ulid));

        $this->get('/assessments?ano=todos')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('periodOptions', 2)
            ->has('classOptions', 2));

        // Um período de outro ano, pedido à mão, não traz nada: a lista é a do ano em vista.
        $this->get('/assessments?period='.$old['period']->getKey())->assertInertia(fn (AssertableInertia $page) => $page
            ->has('assessments', 0));
    }

    #[Test]
    public function without_any_academic_year_nothing_is_filtered(): void
    {
        $this->actingAs($this->teacher)->get('/assessments')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('assessments', 0)
            ->where('yearFilter.label', null)
            ->where('yearFilter.showingAll', true)
            ->where('yearFilter.otherYearsCount', 0));
    }

    #[Test]
    public function without_classes_in_view_the_empty_list_knows_they_are_in_another_year(): void
    {
        $this->year(2026, AcademicYearStatus::Active);
        $this->element($this->year(2025), '8.º B', 'Teste antigo');

        $this->actingAs($this->teacher)->get('/assessments')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('classOptions', 0)
            ->where('hasClassesInOtherYears', true)
            ->where('hasOnlyObservedClasses', false));

        // Com todos os anos em vista a turma aparece: não há causa a dizer.
        $this->get('/assessments?ano=todos')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('classOptions', 1)
            ->where('hasClassesInOtherYears', false)
            ->where('hasOnlyObservedClasses', false));
    }

    #[Test]
    public function a_class_only_observed_is_named_as_the_cause_and_not_as_another_year(): void
    {
        $year = $this->year(2026, AcademicYearStatus::Active);
        $this->element($year, '7.º A', 'Teste observado', 'observer');
        // Uma turma observada noutro ano não conta como «turma noutro ano»: lá também não se escreve.
        $this->element($this->year(2025), '8.º B', 'Teste antigo observado', 'observer');

        $this->actingAs($this->teacher)->get('/assessments')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('classOptions', 0)
            ->where('hasClassesInOtherYears', false)
            ->where('hasOnlyObservedClasses', true));
    }

    #[Test]
    public function with_classes_to_choose_or_with_none_at_all_there_is_no_cause_to_name(): void
    {
        $year = $this->year(2026, AcademicYearStatus::Active);

        $this->actingAs($this->teacher)->get('/assessments')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('classOptions', 0)
            ->where('hasClassesInOtherYears', false)
            ->where('hasOnlyObservedClasses', false));

        $this->element($year, '7.º A', 'Teste atual');
        $this->element($this->year(2025), '8.º B', 'Teste antigo');

        $this->get('/assessments')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('classOptions', 1)
            ->where('hasClassesInOtherYears', false)
            ->where('hasOnlyObservedClasses', false));
    }

    #[Test]
    public function the_instruments_list_of_a_class_page_is_not_affected_by_the_year(): void
    {
        $this->element($this->year(2026, AcademicYearStatus::Active), '7.º A', 'Teste atual');
        $this->element($this->year(2025), '8.º B', 'Teste antigo');

        // «Elementos de avaliação» (a lista por professor) continua a mostrar tudo.
        $this->actingAs($this->teacher)->get('/instruments')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('instruments/Index')
            ->has('instruments', 2));
    }

    #[Test]
    public function both_lists_ask_the_permissions_once_whatever_the_number_of_classes(): void
    {
        $year = $this->year(2026, AcademicYearStatus::Active);
        $this->element($year, '7.º A', 'Um');

        $count = function (string $url): int {
            $queries = 0;
            DB::listen(function ($query) use (&$queries): void {
                if (str_contains($query->sql, 'class_teachers') && ! str_contains($query->sql, 'exists')) {
                    $queries++;
                }
            });
            $this->actingAs($this->teacher)->get($url)->assertOk();

            return $queries;
        };

        $withOne = [$count('/assessments'), $count('/instruments')];

        foreach (['7.º B', '7.º C', '7.º D'] as $label) {
            $this->element($year, $label, "Teste {$label}");
        }

        $withFour = [$count('/assessments'), $count('/instruments')];

        $this->assertSame($withOne, $withFour, 'o número de consultas às permissões cresceu com o número de turmas');
    }
}
