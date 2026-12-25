<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicYear;
use App\Models\Classification;
use App\Models\Domain;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\ProposeClassifications;
use App\Services\Assessment\RecordScores;
use App\Services\StudentEnrollmentService;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\EntitlementsSeeder;
use Database\Seeders\InstrumentTypesSeeder;
use Database\Seeders\SystemScalesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * M1, segunda ronda da revisão da #498: «Sem resultado para propor» só quando não há MESMO com que propor.
 * No 2.º período, com resultados só no 1.º, não há média do período, mas «Gerar» cria a proposta a partir da
 * avaliação contínua — e o ecrã tem de o saber pelo servidor, não pela média ausente.
 */
class ProposalBasisTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->seed(EntitlementsSeeder::class);
        $this->seed(SystemScalesSeeder::class);
        $this->seed(InstrumentTypesSeeder::class);

        $this->asTenant(function (): void {
            $year = AcademicYear::create([
                'label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30',
                'status' => 'active', 'country_code' => 'PT',
            ]);
            $year->periods()->create([
                'label' => '1.º Período', 'kind' => 'term', 'sequence' => 1,
                'starts_on' => '2026-09-14', 'ends_on' => '2026-12-19', 'status' => 'open',
            ]);
            $year->periods()->create([
                'label' => '2.º Período', 'kind' => 'term', 'sequence' => 2,
                'starts_on' => '2027-01-04', 'ends_on' => '2027-03-26', 'status' => 'open',
            ]);
            $subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Matemática']);
            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil fictício', 'description' => 'M1'],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                [['name' => 'Leitura', 'weight' => 100]],
                ['8.º'],
            );
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $this->teacher);
            $class = SchoolClass::create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '8.º M',
                'grade_level' => '8.º', 'status' => 'active', 'assessment_profile_version_id' => $version->id,
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            foreach ([1, 2] as $n) {
                app(StudentEnrollmentService::class)->enrollNew($class, ['name' => "Ficticio {$n}", 'class_number' => $n, 'enrolled_on' => '2026-09-14']);
            }

            $domain = Domain::where('name', 'Leitura')->firstOrFail();
            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $year->periods()->where('sequence', 1)->firstOrFail()->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Teste do 1.º período', 'applied_on' => '2026-10-15', 'status' => 'in_correction',
                'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 20,
            ], [
                ['code' => 'Q1', 'points_possible' => 20, 'domains' => [['domain_id' => $domain->id, 'allocation_percent' => 100]]],
            ]);

            // Só o n.º 1 tem resultado (no 1.º período); o n.º 2 não tem nenhum.
            $enrollment = $class->enrollments()->where('class_number', 1)->firstOrFail();
            app(RecordScores::class)->save($instrument, [[
                'enrollment_id' => $enrollment->id,
                'instrument_item_id' => $instrument->items()->firstOrFail()->id,
                'result_state' => ResultState::Assessed->value,
                'points_earned' => 14,
            ]], $this->teacher);
        });

        $this->travelTo(Carbon::parse('2027-02-15'));
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    #[Test]
    public function classificacoes_says_there_is_a_basis_when_the_proposal_comes_from_continuous_assessment(): void
    {
        [$classUlid, $periodUlid] = $this->asTenant(function (): array {
            $class = SchoolClass::where('label', '8.º M')->firstOrFail();

            return [$class->ulid, $class->academicYear->periods()->where('sequence', 2)->firstOrFail()->ulid];
        });

        $this->actingAs($this->teacher)->get("/classes/{$classUlid}/classifications/{$periodUlid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('proposalFromContinuous', true)->where('rows', function ($rows): bool {
                $rows = collect($rows)->keyBy('name');

                // Sem média neste período, mas com avaliação contínua: há com que propor.
                $this->assertNull($rows['Ficticio 1']['weighted_average']);
                $this->assertTrue($rows['Ficticio 1']['has_proposal_basis']);
                // Sem resultado nenhum: não há.
                $this->assertFalse($rows['Ficticio 2']['has_proposal_basis']);

                return true;
            }));

        // E é verdade: «Gerar» cria a proposta de quem tinha base, e não a de quem não tinha.
        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '8.º M')->firstOrFail();
            $period = $class->academicYear->periods()->where('sequence', 2)->firstOrFail();
            app(ProposeClassifications::class)->forPeriod($class, $period);
            $one = $class->enrollments()->where('class_number', 1)->firstOrFail();

            $this->assertNotNull(Classification::query()->where('enrollment_id', $one->id)->where('academic_period_id', $period->id)->value('proposed_value'));
        });
    }

    #[Test]
    public function the_pauta_marks_only_the_student_with_nothing_to_propose(): void
    {
        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '8.º M')->firstOrFail();
            $period = $class->academicYear->periods()->where('sequence', 2)->firstOrFail();
            $students = collect(app(BuildEvaluationSheet::class)->for($class, $period)['students'])->keyBy('name');

            $this->assertNull($students['Ficticio 1']['overall']['normalized_value']);
            $this->assertArrayNotHasKey('no_proposal_basis', $students['Ficticio 1']);
            $this->assertTrue($students['Ficticio 2']['no_proposal_basis']);
        });
    }
}
