<?php

namespace Tests\Feature\Interventions;

use App\Models\Intervention;
use App\Models\InterventionType;
use App\Models\SchoolClass;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The 2027 wording of Decreto-Lei n.º 54/2018 (Decreto-Lei n.º 208/2026),
 * through the forms: which law frames a measure is a function of the day it
 * BEGAN — never of the day somebody looks at it — and nothing recorded under
 * the earlier wording is ever converted, re-stamped or reclassified.
 *
 * `travelTo` always comes BEFORE the data is created (the memory of six
 * time-bomb tests): a record made «in December» must be made in December.
 */
class LegalFramework2027Test extends TestCase
{
    use RefreshDatabase;

    private const V2018 = 'pt-inclusive-education-2018';

    private const V2027 = 'pt-inclusive-education-2027';

    /** @return array{class: SchoolClass, enrollments: list<int>, teacher: User} */
    private function seedClass(): array
    {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        return app(CurrentOrganization::class)->runFor($teacher->personalOrganization(), function () use ($teacher) {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();

            return [
                'class' => $class,
                'enrollments' => $class->enrollments()->orderBy('class_number')->pluck('id')->all(),
                'teacher' => $teacher,
            ];
        });
    }

    private function inTenant(User $teacher, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($teacher->personalOrganization(), $callback);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function postMeasure(SchoolClass $class, User $teacher, int $enrollmentId, string $startedOn, SupportMeasureCode $code, array $overrides = []): TestResponse
    {
        return $this->actingAs($teacher)->postJson("/classes/{$class->ulid}/interventions", array_merge([
            'target_type' => 'student',
            'enrollment_ids' => [$enrollmentId],
            'intervention_types' => [InterventionType::Other->value],
            'domain_relation' => 'none',
            'description' => 'Medida registada à mão.',
            'started_on' => $startedOn,
            'available_for_reports' => true,
            'legal_framing' => 'manual',
            'support_measures' => [['code' => $code->value]],
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function putMeasure(User $teacher, string $ulid, int $enrollmentId, string $startedOn, SupportMeasureCode $code, array $overrides = []): TestResponse
    {
        return $this->actingAs($teacher)->putJson("/interventions/{$ulid}", array_merge([
            'target_type' => 'student',
            'enrollment_ids' => [$enrollmentId],
            'intervention_type' => InterventionType::Other->value,
            'domain_relation' => 'none',
            'description' => 'Medida registada à mão.',
            'started_on' => $startedOn,
            'available_for_reports' => true,
            'support_measures' => [['code' => $code->value]],
        ], $overrides));
    }

    // ----------------------------------------------------------- no retroactivity

    #[Test]
    public function a_measure_started_in_december_2026_keeps_its_framework_after_being_edited_in_january_2027(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['class' => $class, 'enrollments' => $enrollments, 'teacher' => $teacher] = $this->seedClass();

        // «Diferenciação pedagógica» was a universal measure in 2026.
        $this->postMeasure($class, $teacher, $enrollments[0], '2026-12-10', SupportMeasureCode::PedagogicalDifferentiation)->assertRedirect();

        $ulid = $this->inTenant($teacher, fn () => Intervention::firstOrFail()->ulid);

        $this->travelTo('2027-01-12 09:00:00');

        $this->putMeasure($teacher, $ulid, $enrollments[0], '2026-12-10', SupportMeasureCode::PedagogicalDifferentiation, [
            'description' => 'Descrição corrigida em janeiro.',
        ])->assertRedirect();

        $this->inTenant($teacher, function (): void {
            $intervention = Intervention::with('supportMeasures')->firstOrFail();

            $this->assertSame('Descrição corrigida em janeiro.', $intervention->description);
            $this->assertSame(self::V2018, $intervention->legal_framework_code);
            $this->assertSame(SupportMeasureCode::PedagogicalDifferentiation, $intervention->support_measure_code);
            $this->assertSame(SupportMeasureLevel::Universal, $intervention->support_measure_level);
            $this->assertSame(self::V2018, $intervention->supportMeasures->sole()->legal_framework_code);
            $this->assertSame(SupportMeasureLevel::Universal, $intervention->supportMeasures->sole()->support_measure_level);
        });

        // And read in 2027 it is still named by the 2018 text, with a note that
        // the law has since stopped listing it — never hidden, never rewritten.
        $row = collect($this->actingAs($teacher)->get("/classes/{$class->ulid}/interventions")->viewData('page')['props']['interventions'])->sole();

        $this->assertSame('DL 54/2018, na redação do DL 62/2023', $row['legal_framework_wording']);
        $this->assertSame('Medida universal', $row['support_measures'][0]['level_label']);
        $this->assertSame('Diferenciação pedagógica', $row['support_measures'][0]['code_label']);
        $this->assertSame('artigo 8.º, n.º 2, alínea a)', $row['support_measures'][0]['citation']);
        $this->assertSame('Deixou de ser uma medida', $row['support_measures'][0]['current_status_label']);
    }

    #[Test]
    public function moving_the_start_date_of_a_framed_measure_across_the_boundary_is_refused_not_converted(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['class' => $class, 'enrollments' => $enrollments, 'teacher' => $teacher] = $this->seedClass();

        $this->postMeasure($class, $teacher, $enrollments[0], '2026-12-10', SupportMeasureCode::TutorialSupport)->assertRedirect();
        $ulid = $this->inTenant($teacher, fn () => Intervention::firstOrFail()->ulid);

        $this->travelTo('2027-01-12 09:00:00');

        // A measure both wordings name: the validation passes and it is the
        // boundary itself that stops the edit.
        $this->putMeasure($teacher, $ulid, $enrollments[0], '2027-01-05', SupportMeasureCode::TutorialSupport)
            ->assertJsonValidationErrors('started_on');

        $this->inTenant($teacher, function (): void {
            $intervention = Intervention::firstOrFail();

            $this->assertSame('2026-12-10', $intervention->started_on->toDateString());
            $this->assertSame(self::V2018, $intervention->legal_framework_code);
        });

        // Clearing the framing first is the explicit way, and it is allowed.
        $this->putMeasure($teacher, $ulid, $enrollments[0], '2027-01-05', SupportMeasureCode::TutorialSupport, [
            'legal_framing' => 'none',
            'support_measures' => [],
        ])->assertRedirect();
    }

    #[Test]
    public function editing_an_old_measure_inside_its_own_wording_still_works_for_a_code_the_law_no_longer_lists(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['class' => $class, 'enrollments' => $enrollments, 'teacher' => $teacher] = $this->seedClass();

        $this->postMeasure($class, $teacher, $enrollments[0], '2026-12-10', SupportMeasureCode::IndividualTransitionPlan)->assertRedirect();
        $ulid = $this->inTenant($teacher, fn () => Intervention::firstOrFail()->ulid);

        $this->travelTo('2027-02-01 09:00:00');

        // The plano individual de transição is revoked from 2027, and a record
        // of 2026 that holds it remains readable and editable.
        $this->putMeasure($teacher, $ulid, $enrollments[0], '2026-12-10', SupportMeasureCode::IndividualTransitionPlan, [
            'description' => 'Acrescentei um pormenor.',
        ])->assertRedirect();

        $this->inTenant($teacher, function (): void {
            $intervention = Intervention::firstOrFail();

            $this->assertSame(SupportMeasureCode::IndividualTransitionPlan, $intervention->support_measure_code);
            $this->assertSame(SupportMeasureLevel::Additional, $intervention->support_measure_level);
            $this->assertSame(self::V2018, $intervention->legal_framework_code);
        });
    }

    #[Test]
    public function the_note_that_the_law_stopped_listing_a_2026_measure_appears_only_once_2027_has_begun(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['class' => $class, 'enrollments' => $enrollments, 'teacher' => $teacher] = $this->seedClass();

        $this->postMeasure($class, $teacher, $enrollments[0], '2026-12-10', SupportMeasureCode::IndividualTransitionPlan)->assertRedirect();
        $this->postMeasure($class, $teacher, $enrollments[1], '2026-12-10', SupportMeasureCode::PedagogicalDifferentiation)->assertRedirect();

        $notes = function () use ($class, $teacher): array {
            return collect($this->actingAs($teacher)->get("/classes/{$class->ulid}/interventions")->viewData('page')['props']['interventions'])
                ->mapWithKeys(fn (array $row) => [$row['support_measures'][0]['code'] => $row['support_measures'][0]['current_status_label']])
                ->all();
        };

        // Still the law in force: no note.
        $this->travelTo('2026-12-20 09:00:00');
        $this->assertEquals(['individual_transition_plan' => null, 'pedagogical_differentiation' => null], $notes());

        // Once 2027 has begun, each says what the law now does with it.
        $this->travelTo('2027-01-15 09:00:00');
        $this->assertEquals([
            'individual_transition_plan' => 'Revogada',
            'pedagogical_differentiation' => 'Deixou de ser uma medida',
        ], $notes());
    }

    // -------------------------------------------------------------- new measures

    #[Test]
    public function a_measure_started_in_january_2027_is_framed_by_the_2027_wording(): void
    {
        $this->travelTo('2027-01-12 09:00:00');
        ['class' => $class, 'enrollments' => $enrollments, 'teacher' => $teacher] = $this->seedClass();

        $this->postMeasure($class, $teacher, $enrollments[0], '2027-01-12', SupportMeasureCode::PsychopedagogicalTutoring)->assertRedirect();

        $this->inTenant($teacher, function (): void {
            $intervention = Intervention::with('supportMeasures')->firstOrFail();

            $this->assertSame(self::V2027, $intervention->legal_framework_code);
            $this->assertSame(SupportMeasureLevel::Universal, $intervention->support_measure_level);
            $this->assertSame(SupportMeasureCode::PsychopedagogicalTutoring, $intervention->support_measure_code);
            $this->assertSame(self::V2027, $intervention->supportMeasures->sole()->legal_framework_code);
        });
    }

    #[Test]
    public function the_additional_percursos_curriculares_diferenciados_are_additional_and_the_selective_ones_stay_selective(): void
    {
        $this->travelTo('2027-01-12 09:00:00');
        ['class' => $class, 'enrollments' => $enrollments, 'teacher' => $teacher] = $this->seedClass();

        $this->postMeasure($class, $teacher, $enrollments[0], '2027-01-12', SupportMeasureCode::AdditionalDifferentiatedCurricularPaths)->assertRedirect();
        $this->postMeasure($class, $teacher, $enrollments[1], '2027-01-12', SupportMeasureCode::DifferentiatedCurricularPaths)->assertRedirect();

        $levels = $this->inTenant($teacher, fn () => Intervention::orderBy('id')->get()->map(fn (Intervention $intervention) => [
            $intervention->support_measure_code->value => $intervention->support_measure_level->value,
        ])->collapse()->all());

        $this->assertSame([
            'additional_differentiated_curricular_paths' => 'additional',
            'differentiated_curricular_paths' => 'selective',
        ], $levels);
    }

    #[Test]
    public function a_2027_measure_rejects_a_code_that_only_exists_in_2018_with_a_message_not_an_error(): void
    {
        $this->travelTo('2027-01-12 09:00:00');
        ['class' => $class, 'enrollments' => $enrollments, 'teacher' => $teacher] = $this->seedClass();

        foreach ([SupportMeasureCode::PedagogicalDifferentiation, SupportMeasureCode::IndividualTransitionPlan] as $only2018) {
            $response = $this->postMeasure($class, $teacher, $enrollments[0], '2027-01-12', $only2018);

            $response->assertStatus(422)->assertJsonValidationErrors('support_measures.0.code');
            $this->assertStringContainsString('DL 54/2018, na redação do DL 208/2026', $response->json('errors')['support_measures.0.code'][0]);
        }

        $this->inTenant($teacher, fn () => $this->assertSame(0, Intervention::count()));
    }

    #[Test]
    public function a_2026_measure_rejects_a_code_that_only_exists_in_2027(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['class' => $class, 'enrollments' => $enrollments, 'teacher' => $teacher] = $this->seedClass();

        foreach ([
            SupportMeasureCode::PsychopedagogicalTutoring,
            SupportMeasureCode::FlexibleAttendanceRegime,
            SupportMeasureCode::AdditionalDifferentiatedCurricularPaths,
        ] as $only2027) {
            $response = $this->postMeasure($class, $teacher, $enrollments[0], '2026-12-31', $only2027);

            $response->assertStatus(422)->assertJsonValidationErrors('support_measures.0.code');
            $this->assertStringContainsString('DL 54/2018, na redação do DL 62/2023', $response->json('errors')['support_measures.0.code'][0]);
        }
    }

    #[Test]
    public function a_pedagogical_type_is_framed_by_the_wording_of_its_own_date(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['class' => $class, 'enrollments' => $enrollments, 'teacher' => $teacher] = $this->seedClass();

        foreach (['2026-12-31', '2027-01-01'] as $date) {
            $this->actingAs($teacher)->postJson("/classes/{$class->ulid}/interventions", [
                'target_type' => 'student',
                'enrollment_ids' => [$enrollments[0]],
                'intervention_types' => [InterventionType::PedagogicalDifferentiation->value],
                'domain_relation' => 'none',
                'started_on' => $date,
                'available_for_reports' => true,
                'legal_framing' => 'auto',
            ])->assertRedirect();
        }

        $rows = $this->inTenant($teacher, fn () => Intervention::orderBy('started_on')->get());

        // 2026-12-31: a measure (universal). 2027-01-01: ordinary practice.
        $this->assertSame(SupportMeasureCode::PedagogicalDifferentiation, $rows[0]->support_measure_code);
        $this->assertSame(self::V2018, $rows[0]->legal_framework_code);
        $this->assertNull($rows[1]->support_measure_code);
        $this->assertNull($rows[1]->legal_framework_code);
    }

    // ----------------------------------------------------------------- the page

    #[Test]
    public function the_page_carries_every_version_so_the_form_can_offer_the_list_of_the_chosen_date(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['class' => $class, 'teacher' => $teacher] = $this->seedClass();

        $props = $this->actingAs($teacher)->get("/classes/{$class->ulid}/interventions")->viewData('page')['props'];

        $versions = collect($props['legalFrameworkVersions']);

        $this->assertSame([self::V2018, self::V2027], $versions->pluck('code')->all());
        $this->assertSame(['2018-07-07', '2027-01-01'], $versions->pluck('valid_from')->all());
        $this->assertSame(['2026-12-31', null], $versions->pluck('valid_until')->all());

        $codesOf = fn (array $version): array => collect($version['supportMeasureLevels'])->flatMap(fn (array $level) => array_column($level['measures'], 'value'))->all();

        $this->assertContains('pedagogical_differentiation', $codesOf($versions[0]));
        $this->assertNotContains('psychopedagogical_tutoring', $codesOf($versions[0]));
        $this->assertContains('psychopedagogical_tutoring', $codesOf($versions[1]));
        $this->assertNotContains('pedagogical_differentiation', $codesOf($versions[1]));

        // Today's list (December 2026) is still the 2018 one.
        $this->assertSame(self::V2018, $props['legalFramework']['code']);

        // The type catalogue is read per version too: the same type, two readings.
        $mapping = fn (array $version) => collect($version['types'])->firstWhere('value', 'pedagogical_differentiation')['legal_mapping'];
        $this->assertSame('universal', $mapping($versions[0])['level']);
        $this->assertNull($mapping($versions[1]));
    }

    // -------------------------------------------------------------- database CHECK

    #[Test]
    public function the_database_accepts_every_code_of_the_catalogue_and_on_mysql_refuses_one_it_does_not_know(): void
    {
        $this->travelTo('2027-01-12 09:00:00');
        ['class' => $class, 'enrollments' => $enrollments, 'teacher' => $teacher] = $this->seedClass();

        $this->postMeasure($class, $teacher, $enrollments[0], '2027-01-12', SupportMeasureCode::PsychopedagogicalTutoring, [
            'legal_framing' => 'none',
            'support_measures' => [],
        ])->assertRedirect();
        $interventionId = $this->inTenant($teacher, fn () => Intervention::firstOrFail()->id);

        $row = fn (string $code): array => [
            'ulid' => (string) Str::ulid(),
            'intervention_id' => $interventionId,
            'support_measure_level' => 'universal',
            'support_measure_code' => $code,
            'legal_mapping_source' => 'manual',
            'legal_framework_code' => self::V2027,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        foreach (SupportMeasureCode::cases() as $measure) {
            DB::table('intervention_support_measures')->insert($row($measure->value));
        }

        $this->assertGreaterThanOrEqual(count(SupportMeasureCode::cases()), DB::table('intervention_support_measures')->count());

        // SQLite does not enforce CHECK constraints; MySQL (CI: 9.7) does.
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->expectException(QueryException::class);

            DB::table('intervention_support_measures')->insert($row('not_a_measure'));
        }
    }
}
