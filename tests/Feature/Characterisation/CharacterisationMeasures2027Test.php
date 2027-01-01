<?php

namespace Tests\Feature\Characterisation;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Services\Characterisation\Import\CharacterisationImportRegime;
use App\Services\StudentEnrollmentService;
use App\Support\Characterisation\DecreeLaw54CodeResolver;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * «Adicionar medida» e a importação da Caracterização sob as duas redações do
 * Decreto-Lei n.º 54/2018 (a de 2018 até 2026-12-31 e a do Decreto-Lei
 * n.º 208/2026 a partir de 2027-01-01).
 *
 * O que protege: a redação que enquadra uma medida é a do dia em que ela
 * COMEÇOU — a data que o diálogo envia —, nunca a de hoje. O `travelTo` vem
 * sempre ANTES de criar dados.
 */
class CharacterisationMeasures2027Test extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected SchoolClass $class;

    protected Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo('2027-02-01 10:00:00');

        $this->user = User::factory()->create();
        $organization = $this->user->personalOrganization();

        $context = app(CurrentOrganization::class)->runFor($organization, fn (): array => [
            'year' => AcademicYear::factory()->recycle($organization)
                ->create(['starts_on' => '2026-09-14', 'ends_on' => '2027-06-30'])->id,
            'subject' => Subject::factory()->recycle($organization)->create()->id,
        ]);

        $this->actingAs($this->user)->post('/classes', [
            'label' => '7.º A',
            'academic_year_id' => $context['year'],
            'subject_id' => $context['subject'],
        ]);

        $this->class = SchoolClass::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())->where('label', '7.º A')->firstOrFail();

        $this->enrollment = app(CurrentOrganization::class)->runFor(
            $organization,
            fn (): Enrollment => app(StudentEnrollmentService::class)->enrollNew($this->class, ['name' => 'Ana Silva']),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function addMeasure(array $payload)
    {
        return $this->actingAs($this->user)->post(
            "/classes/{$this->class->ulid}/students/{$this->enrollment->ulid}/characterisation/measures",
            $payload,
        );
    }

    private function interventions()
    {
        return Intervention::withoutGlobalScope('organization')->with('supportMeasures')->orderBy('id')->get();
    }

    #[Test]
    public function a_measure_that_began_in_2026_is_framed_by_the_2018_wording_even_though_today_is_2027(): void
    {
        // «Diferenciação pedagógica» existed as a measure in 2026 and no longer does.
        $this->addMeasure([
            'support_measure_code' => SupportMeasureCode::PedagogicalDifferentiation->value,
            'started_on' => '2026-12-15',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $intervention = $this->interventions()->sole();

        $this->assertSame('2026-12-15', $intervention->started_on->toDateString());
        $this->assertSame('pt-inclusive-education-2018', $intervention->legal_framework_code);
        $this->assertSame(SupportMeasureLevel::Universal, $intervention->support_measure_level);
        $this->assertSame('pt-inclusive-education-2018', $intervention->supportMeasures->sole()->legal_framework_code);
    }

    #[Test]
    public function without_a_date_the_measure_begins_today_and_today_is_the_2027_wording(): void
    {
        $this->addMeasure(['support_measure_code' => SupportMeasureCode::PsychopedagogicalTutoring->value])
            ->assertRedirect()->assertSessionHasNoErrors();

        $intervention = $this->interventions()->sole();

        $this->assertSame('2027-02-01', $intervention->started_on->toDateString());
        $this->assertSame('pt-inclusive-education-2027', $intervention->legal_framework_code);
        $this->assertSame(SupportMeasureLevel::Universal, $intervention->support_measure_level);
        $this->assertSame('Tutorias psicopedagógicas e outros tipos de apoio tutorial preventivo e temporário', $intervention->intervention_type_label);
    }

    #[Test]
    public function a_code_of_the_other_wording_is_refused_with_a_message_naming_the_date_and_the_wording(): void
    {
        // 2027 date, a measure only 2018 names.
        $this->addMeasure(['support_measure_code' => SupportMeasureCode::IndividualTransitionPlan->value])
            ->assertSessionHasErrors('support_measure_code');

        // 2026 date, a measure only 2027 names.
        $response = $this->addMeasure([
            'support_measure_code' => SupportMeasureCode::FlexibleAttendanceRegime->value,
            'started_on' => '2026-12-31',
        ]);

        $response->assertSessionHasErrors('support_measure_code');
        $this->assertStringContainsString('31/12/2026', session('errors')->first('support_measure_code'));
        $this->assertStringContainsString('DL 54/2018, na redação do DL 62/2023', session('errors')->first('support_measure_code'));

        $this->assertCount(0, $this->interventions());
    }

    #[Test]
    public function the_page_offers_both_wordings_and_names_each_measure_under_its_own(): void
    {
        $this->addMeasure(['support_measure_code' => SupportMeasureCode::PedagogicalDifferentiation->value, 'started_on' => '2026-12-15'])->assertRedirect();
        $this->addMeasure(['support_measure_code' => SupportMeasureCode::PsychopedagogicalTutoring->value])->assertRedirect();

        $props = $this->actingAs($this->user)->get("/classes/{$this->class->ulid}/characterisation")->viewData('page')['props'];

        $this->assertSame(
            ['pt-inclusive-education-2018', 'pt-inclusive-education-2027'],
            array_column($props['legalFrameworkVersions'], 'code'),
        );

        $measures = collect($props['students'])->firstWhere('enrollment_ulid', $this->enrollment->ulid)['measures'];

        $this->assertEqualsCanonicalizing(
            ['DL 54/2018, na redação do DL 62/2023', 'DL 54/2018, na redação do DL 208/2026'],
            array_column($measures, 'framework_wording'),
        );
    }

    #[Test]
    public function the_import_frames_what_it_writes_by_the_day_it_is_confirmed(): void
    {
        // With nothing in the file that reads differently, the import reads it
        // as before: by the wording in force today (2027-02-01), dated today.
        $resolver = app(DecreeLaw54CodeResolver::class);

        app(CurrentOrganization::class)->runFor($this->user->personalOrganization(), function () use ($resolver): void {
            $this->assertNull($resolver->levelFor(SupportMeasureCode::PedagogicalDifferentiation));
            $this->assertSame(SupportMeasureLevel::Universal, $resolver->levelFor(SupportMeasureCode::PsychopedagogicalTutoring));
            // A date can still be asked for: the paperwork's own, when the
            // import supplies one.
            $this->assertSame(
                SupportMeasureLevel::Universal,
                $resolver->levelFor(SupportMeasureCode::PedagogicalDifferentiation, Carbon::parse('2026-12-31')),
            );
        });

        $confirmed = $this->confirmImport([
            SupportMeasureCode::FlexibleAttendanceRegime->value => 'MS f)',
        ]);
        $confirmed->assertRedirect();

        $written = $this->interventions();

        $this->assertSame([SupportMeasureCode::FlexibleAttendanceRegime], $written->pluck('support_measure_code')->all());
        $this->assertSame('pt-inclusive-education-2027', $written->sole()->legal_framework_code);
        $this->assertSame('2027-02-01', $written->sole()->started_on->toDateString());
    }

    #[Test]
    public function a_measure_the_wording_read_does_not_name_is_refused_not_dropped(): void
    {
        // It used to be dropped in silence, and the rest written. A code the
        // preview could not have produced under this wording means the
        // confirmation does not match the preview: it is refused whole.
        $this->confirmImport([
            SupportMeasureCode::PedagogicalDifferentiation->value => 'MU a)',
            SupportMeasureCode::FlexibleAttendanceRegime->value => 'MS f)',
        ])->assertSessionHasErrors('regime');

        $this->assertCount(0, $this->interventions());
    }

    /**
     * @param  array<string, string>  $rawTokensByCode
     */
    private function confirmImport(array $rawTokensByCode)
    {
        $regimes = app(CharacterisationImportRegime::class);
        $framework = $regimes->inForceToday($this->class);
        $this->assertNotNull($framework);
        $date = Carbon::today()->toDateString();

        return $this->actingAs($this->user)->post(
            "/classes/{$this->class->ulid}/characterisation-imports",
            [
                'source_kind' => 'paste',
                'decisions' => [[
                    'enrollment_ulid' => $this->enrollment->ulid,
                    'measure_codes' => array_keys($rawTokensByCode),
                    'raw_tokens' => $rawTokensByCode,
                ]],
                'framework_code' => $framework->code(),
                'reading_date' => $date,
                'regime_token' => $regimes->token($this->class, $framework->code(), $date),
            ],
        );
    }

    #[Test]
    public function a_level_and_a_letter_name_the_measure_of_the_wording_in_force_on_the_date(): void
    {
        $resolver = app(DecreeLaw54CodeResolver::class);

        app(CurrentOrganization::class)->runFor($this->user->personalOrganization(), function () use ($resolver): void {
            // «MU a)»: in 2018 the diferenciação pedagógica, in 2027 the acomodações curriculares.
            $in2018 = $resolver->resolveCell('MU a)', null, Carbon::parse('2026-12-31'))[0];
            $in2027 = $resolver->resolveCell('MU a)', null, Carbon::parse('2027-01-01'))[0];

            $this->assertSame(SupportMeasureCode::PedagogicalDifferentiation, $in2018->code);
            $this->assertSame(SupportMeasureCode::CurricularAccommodation, $in2027->code);

            // «MA f)» exists only from 2027.
            $this->assertSame(
                SupportMeasureCode::AdditionalDifferentiatedCurricularPaths,
                $resolver->resolveCell('MA f)', null, Carbon::parse('2027-01-01'))[0]->code,
            );
        });
    }

    #[Test]
    public function the_longer_2027_designations_are_one_measure_not_two(): void
    {
        $resolver = app(DecreeLaw54CodeResolver::class);

        app(CurrentOrganization::class)->runFor($this->user->personalOrganization(), function () use ($resolver): void {
            $on = Carbon::parse('2027-02-01');

            $tutoring = $resolver->resolveCell('tutorias psicopedagógicas e outros tipos de apoio tutorial preventivo e temporário', null, $on);
            $this->assertSame([SupportMeasureCode::PsychopedagogicalTutoring], array_map(fn ($resolution) => $resolution->code, $tutoring));

            $paths = $resolver->resolveCell('desenvolvimento de percursos curriculares diferenciados', null, $on);
            $this->assertSame([SupportMeasureCode::AdditionalDifferentiatedCurricularPaths], array_map(fn ($resolution) => $resolution->code, $paths));

            // The shorter words alone are still the shorter measures.
            $this->assertSame(SupportMeasureCode::TutorialSupport, $resolver->resolveCell('apoio tutorial', null, $on)[0]->code);
            $this->assertSame(SupportMeasureCode::DifferentiatedCurricularPaths, $resolver->resolveCell('percursos curriculares diferenciados', null, $on)[0]->code);
        });
    }
}
