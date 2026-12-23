<?php

namespace Tests\Feature\AcademicYears;

use App\Actions\ConfigSharing\PrepareYearClasses;
use App\Actions\ConfigSharing\PrepareYearConflictException;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * «Preparar o ano letivo», bloco das turmas, num ano encerrado ou arquivado: como
 * em «Nova turma» (AcademicYearAcceptsNewClasses), nenhuma turma nova nasce lá.
 * O controlador recusa com um erro em `classes`, a ação recusa também (defesa em
 * profundidade) e a página não oferece candidatos. Montado como
 * PrepareYearSequencesAndClassesTest. Tudo fictício.
 */
class PrepareClassesInClosedYearTest extends TestCase
{
    use RefreshDatabase, SubscribesOrganizations;

    private User $teacher;

    private SchoolClass $sourceClass;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->subscribeOrganizationTo($this->teacher->personalOrganization(), 'pro');

        $this->sourceClass = $this->inTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function asTeacher(): static
    {
        return $this->actingAs($this->teacher)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    private function target(AcademicYearStatus $status): AcademicYear
    {
        return $this->inTenant(fn (): AcademicYear => AcademicYear::factory()
            ->recycle($this->teacher->personalOrganization())
            ->create(['label' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-08-31', 'status' => $status]));
    }

    private function classesIn(AcademicYear $year): int
    {
        return $this->inTenant(fn (): int => SchoolClass::where('academic_year_id', $year->id)->count());
    }

    /**
     * @return array<string, array{0: AcademicYearStatus, 1: string}>
     */
    public static function closedStatuses(): array
    {
        return [
            'encerrado' => [AcademicYearStatus::Closed, 'encerrado'],
            'arquivado' => [AcademicYearStatus::Archived, 'arquivado'],
        ];
    }

    #[Test]
    #[DataProvider('closedStatuses')]
    public function preparing_classes_in_a_closed_or_archived_year_is_refused(AcademicYearStatus $status, string $word): void
    {
        $target = $this->target($status);

        $this->asTeacher()->post("/academic-years/{$target->ulid}/prepare", ['classes' => [
            ['source' => $this->sourceClass->ulid, 'label' => '8.º A', 'grade_level' => '8.º'],
        ]])->assertSessionHasErrors([
            'classes' => "O ano letivo 2027/2028 já está {$word} e não recebe turmas novas. Escolha o ano letivo ativo (ou um em rascunho) para criar a turma.",
        ]);

        $this->assertSame(0, $this->classesIn($target));
    }

    #[Test]
    #[DataProvider('closedStatuses')]
    public function the_page_offers_no_class_candidates_for_a_closed_or_archived_year(AcademicYearStatus $status, string $word): void
    {
        $target = $this->target($status);

        $this->asTeacher()->get("/academic-years/{$target->ulid}/prepare")->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->where('can.classes', true)
                ->where('classGroups', [])
                ->where('classesBlocked', "O ano letivo 2027/2028 já está {$word} e não recebe turmas novas. Escolha o ano letivo ativo (ou um em rascunho) para criar a turma."),
        );
    }

    #[Test]
    #[DataProvider('closedStatuses')]
    public function the_action_itself_refuses_a_closed_year(AcademicYearStatus $status, string $word): void
    {
        $target = $this->target($status);

        try {
            $this->inTenant(fn () => app(PrepareYearClasses::class)->handle($target, [
                ['source' => $this->sourceClass->ulid, 'label' => '8.º A'],
            ], $this->teacher));
            $this->fail('A ação devia recusar um ano fechado.');
        } catch (PrepareYearConflictException $exception) {
            $this->assertSame('classes', $exception->field);
            $this->assertStringContainsString("já está {$word}", $exception->getMessage());
        }

        $this->assertSame(0, $this->classesIn($target));
    }

    #[Test]
    public function an_active_year_still_receives_prepared_classes(): void
    {
        $target = $this->target(AcademicYearStatus::Active);

        $this->asTeacher()->get("/academic-years/{$target->ulid}/prepare")->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->where('classesBlocked', null)
                ->where('classGroups.0.classes.0.ulid', $this->sourceClass->ulid),
        );

        $this->asTeacher()->post("/academic-years/{$target->ulid}/prepare", ['classes' => [
            ['source' => $this->sourceClass->ulid, 'label' => '8.º A', 'grade_level' => '8.º'],
        ]])->assertSessionHasNoErrors()->assertRedirect(route('classes.index'));

        $this->assertSame(1, $this->classesIn($target));
    }
}
