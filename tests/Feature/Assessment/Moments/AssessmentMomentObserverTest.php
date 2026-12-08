<?php

namespace Tests\Feature\Assessment\Moments;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Os observadores de uma turma consultam e comparam momentos consolidados, mas
 * não consolidam, retificam nem anulam (decisão do responsável do produto,
 * 0.214.1). O titular e os coprofessores mantêm tudo.
 *
 * O relógio fixa-se ANTES de qualquer dado.
 */
class AssessmentMomentObserverTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected User $coTeacher;

    protected User $observer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test', 'name' => 'Ana Martins']);
        $this->coTeacher = User::factory()->create(['name' => 'Rui Pinto']);
        $this->observer = User::factory()->create(['name' => 'Olga Observadora']);
        $this->seed(DemoDataSeeder::class);

        $organization = $this->teacher->personalOrganization();
        $class = $this->class();

        foreach ([[$this->coTeacher, 'co_teacher'], [$this->observer, 'observer']] as [$user, $role]) {
            $organization->members()->attach($user, ['joined_at' => now()]);
            $this->asTenant(fn () => $class->teachers()->attach($user, ['role' => $role]));
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function class(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function period(): AcademicPeriod
    {
        return $this->asTenant(fn (): AcademicPeriod => $this->class()->academicYear->periods()->where('sequence', 1)->firstOrFail());
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    /** @param  array<string, mixed>  $extra */
    private function saveSheet(User $as, array $extra = []): TestResponse
    {
        $class = $this->class();
        $period = $this->period();

        return $this->as($as)->post("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar", [
            'moment_label' => app(CaptureEvaluationSheet::class)->suggestedLabel($period),
            'effective_at' => $period->starts_on->copy()->addDays(30)->toDateString(),
            'scope' => 'period',
            ...$extra,
        ]);
    }

    private function saveInterim(User $as, string $name = 'Intercalar de novembro'): TestResponse
    {
        $class = $this->class();

        return $this->as($as)->post("/classes/{$class->ulid}/avaliacoes-intercalares", [
            'academic_period_id' => $this->period()->id,
            'reference_date' => '2026-11-15',
            'name' => $name,
        ]);
    }

    private function moment(): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->orderByDesc('id')->firstOrFail());
    }

    private function momentCount(): int
    {
        return $this->asTenant(fn (): int => AssessmentMoment::query()->count());
    }

    private function sheetCount(): int
    {
        return $this->asTenant(fn (): int => EvaluationSheetExport::query()->count());
    }

    private function confirmCarolina(): void
    {
        $this->asTenant(function (): void {
            $class = $this->class();
            $period = $this->period();

            app(ProposeClassifications::class)->forPeriod($class, $period, ClassificationScope::Period);

            $carolina = Classification::query()
                ->where('academic_period_id', $period->id)
                ->where('scope', ClassificationScope::Period)
                ->get()
                ->first(fn (Classification $classification): bool => $classification->enrollment->student->identity->display_name === 'Carolina Nunes');

            app(ConfirmClassification::class)->confirm($carolina, $this->teacher);
        });
    }

    /** @param  array<string, mixed>  $extra */
    private function publish(User $as, array $extra = []): TestResponse
    {
        $class = $this->class();
        $period = $this->period();

        return $this->as($as)->post("/classes/{$class->ulid}/classifications/{$period->ulid}/publish", ['scope' => 'period', ...$extra]);
    }

    // ------------------------------------------------------------ a habilidade

    #[Test]
    public function the_ability_excludes_only_observers_among_those_who_teach_the_class(): void
    {
        $class = $this->class();

        $this->assertTrue($this->teacher->can('manageAssessmentMoments', $class));
        $this->assertTrue($this->coTeacher->can('manageAssessmentMoments', $class));
        $this->assertFalse($this->observer->can('manageAssessmentMoments', $class));
        $this->assertFalse(User::factory()->create()->can('manageAssessmentMoments', $class));

        // O observador consulta a turma, mas já não a altera (product-direction §9.1).
        $this->assertFalse($this->observer->can('update', $class));
        $this->assertTrue($this->observer->can('view', $class));
    }

    // ----------------------------------------------------- portas que escrevem

    #[Test]
    public function an_observer_cannot_save_the_sheet_in_any_form(): void
    {
        $this->saveSheet($this->observer)->assertForbidden();

        // Intervalo próprio e «consolidar também» são o mesmo guardar.
        $this->saveSheet($this->observer, [
            'moment_label' => 'Do 1.º ao 2.º mês',
            'interval_starts_on' => '2026-10-01',
            'interval_ends_on' => '2026-11-15',
        ])->assertForbidden();
        $this->saveSheet($this->observer, ['consolidate_also' => true])->assertForbidden();
        $this->saveSheet($this->observer, ['moment' => 'interim'])->assertForbidden();

        $this->assertSame(0, $this->momentCount());
        $this->assertSame(0, $this->sheetCount());
    }

    #[Test]
    public function an_observer_cannot_create_an_interim_assessment(): void
    {
        $this->saveInterim($this->observer)->assertForbidden();

        $this->asTenant(function (): void {
            $this->assertSame(0, InterimAssessment::query()->count());
        });
        $this->assertSame(0, $this->momentCount());
    }

    #[Test]
    public function an_observer_cannot_rectify_or_annul(): void
    {
        $this->saveSheet($this->teacher)->assertRedirect();
        $moment = $this->moment();
        $class = $this->class();

        $this->as($this->observer)->post("/classes/{$class->ulid}/momentos/{$moment->ulid}/retificar", ['reason' => 'Tentativa de um observador.'])->assertForbidden();
        $this->as($this->observer)->post("/classes/{$class->ulid}/momentos/{$moment->ulid}/anular", ['reason' => 'Tentativa de um observador.'])->assertForbidden();

        $this->assertSame(1, $this->momentCount());
        $this->assertSame(AssessmentMomentStatus::Valid, $this->moment()->status);
    }

    #[Test]
    public function an_observer_neither_publishes_nor_consolidates_the_final(): void
    {
        $this->confirmCarolina();

        // Publicar classificações é avaliar: o observador consulta (product-direction §9.1).
        $this->publish($this->observer, ['consolidate_final' => true])->assertForbidden();

        $this->asTenant(fn () => $this->assertSame(0, Classification::query()->where('status', ClassificationStatus::Published)->count()));
        $this->assertSame(0, $this->momentCount());

        // Quem a leciona publica, e a consolidação segue a regra de sempre.
        $this->publish($this->coTeacher, ['consolidate_final' => true])->assertRedirect();
        $this->asTenant(fn () => $this->assertSame(1, Classification::query()->where('status', ClassificationStatus::Published)->count()));
    }

    #[Test]
    public function an_observer_publishing_a_closed_unit_does_not_consolidate_it_either(): void
    {
        $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));
        $this->confirmCarolina();

        $this->publish($this->observer)->assertForbidden();

        $this->asTenant(fn () => $this->assertSame(0, Classification::query()->where('status', ClassificationStatus::Published)->count()));
        $this->assertSame(0, $this->momentCount());
    }

    #[Test]
    public function the_classifications_page_offers_the_final_only_to_those_who_can_consolidate(): void
    {
        $class = $this->class();
        $url = "/classes/{$class->ulid}/classifications/{$this->period()->ulid}";

        $this->as($this->teacher)->get($url)->assertInertia(fn (Assert $page) => $page->where('finalMoment.state', 'optional'));
        $this->as($this->coTeacher)->get($url)->assertInertia(fn (Assert $page) => $page->where('finalMoment.state', 'optional'));
        $this->as($this->observer)->get($url)->assertInertia(fn (Assert $page) => $page->where('finalMoment', null));
    }

    // -------------------------------------------- titular e coprofessor mantêm

    #[Test]
    public function the_owner_and_the_co_teacher_keep_every_door(): void
    {
        $class = $this->class();

        foreach ([$this->teacher, $this->coTeacher] as $teacher) {
            $this->saveInterim($teacher, 'Intercalar de '.$teacher->name)->assertRedirect();
        }
        $this->assertSame(2, $this->momentCount());

        $this->saveSheet($this->coTeacher)->assertRedirect();
        $sheet = $this->moment();
        $this->asTenant(fn (): int => StudentItemScore::query()
            ->where('result_state', 'assessed')->orderBy('id')->firstOrFail()->update(['points_earned' => 1]));

        $this->as($this->coTeacher)->post("/classes/{$class->ulid}/momentos/{$sheet->ulid}/retificar", ['reason' => 'Corrigi uma nota lançada.'])->assertSessionHasNoErrors();
        $current = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->where('rectifies_id', $sheet->id)->firstOrFail());
        $this->as($this->teacher)->post("/classes/{$class->ulid}/momentos/{$current->ulid}/anular", ['reason' => 'Guardado por engano, não vale.'])->assertSessionHasNoErrors();
        $this->assertSame(AssessmentMomentStatus::Annulled, $this->asTenant(fn () => $current->fresh()->status));
    }

    // ------------------------------------------------- consultar e comparar

    #[Test]
    public function an_observer_still_reads_compares_and_exports_what_was_saved(): void
    {
        $this->saveSheet($this->teacher)->assertRedirect();
        $this->saveInterim($this->teacher)->assertRedirect();
        $class = $this->class();
        $export = $this->asTenant(fn (): EvaluationSheetExport => EvaluationSheetExport::query()->firstOrFail());
        $interim = $this->asTenant(fn (): InterimAssessment => InterimAssessment::query()->firstOrFail());
        $history = "/classes/{$class->ulid}/pauta-avaliacao/historico";

        $this->as($this->observer)->get($history)->assertOk();
        $this->as($this->observer)->get("{$history}/comparar")->assertOk();
        $this->as($this->observer)->get("{$history}/{$export->ulid}")->assertOk();
        $this->as($this->observer)->get("{$history}/{$export->ulid}/csv")->assertOk();
        $this->as($this->observer)->get("{$history}/{$export->ulid}/xlsx")->assertOk();
        $this->as($this->observer)->get("/classes/{$class->ulid}/pauta-avaliacao/{$this->period()->ulid}")->assertOk();
        $this->as($this->observer)->get("/classes/{$class->ulid}/avaliacoes-intercalares/{$interim->ulid}")->assertOk();
        $this->as($this->observer)->get("/classes/{$class->ulid}/avaliacoes-intercalares/{$interim->ulid}/comparar")->assertOk();
    }

    // ------------------------------------------------ props de permissão

    #[Test]
    public function the_pages_carry_the_permission_props_by_role(): void
    {
        $this->saveInterim($this->teacher)->assertRedirect();
        $class = $this->class();
        $interim = $this->asTenant(fn (): InterimAssessment => InterimAssessment::query()->firstOrFail());
        $period = $this->period();

        $expectations = [
            [$this->teacher, true],
            [$this->coTeacher, true],
            [$this->observer, false],
        ];

        foreach ($expectations as [$user, $allowed]) {
            $this->as($user)->get("/classes/{$class->ulid}/pauta-avaliacao/historico")
                ->assertInertia(fn (Assert $page) => $page->where('canManageMoments', $allowed));
            $this->as($user)->get("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}")
                ->assertInertia(fn (Assert $page) => $page->where('canConsolidate', $allowed));
            $this->as($user)->get("/classes/{$class->ulid}/avaliacoes-intercalares/{$interim->ulid}")
                ->assertInertia(fn (Assert $page) => $page->where('canManageMoments', $allowed));
            $this->as($user)->get("/classes/{$class->ulid}/results/estatistica")
                ->assertInertia(fn (Assert $page) => $page->where('canManageMoments', $allowed));
        }
    }
}
