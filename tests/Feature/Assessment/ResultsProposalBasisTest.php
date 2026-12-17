<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\Classification;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ProposeClassifications;
use App\Services\Assessment\ScaleProposalResolver;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A «Proposta» da Grelha de resultados é a que «Usar proposta» grava: a mesma
 * de Classificações e da Pauta, assente em `FormalProposalBasis`.
 */
class ResultsProposalBasisTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    #[Test]
    public function the_first_unit_still_proposes_from_its_own_result(): void
    {
        $this->useScaleZeroToTwenty();
        [$class, $first] = $this->context(1);
        $own = $this->ownProposals(1);

        $this->assertSame($own, $this->shownProposals($class, $first));

        $this->propose(1);

        $this->assertSame($own, $this->shownProposals($class, $first));
        $this->assertSame($own, $this->classificationProposals($class, $first));
    }

    #[Test]
    public function the_last_unit_grid_shows_what_classifications_shows(): void
    {
        $this->useScaleZeroToTwenty();
        [$class, $last] = $this->context(2);
        $this->propose(2);

        $shown = $this->shownProposals($class, $last);

        $this->assertSame($this->classificationProposals($class, $last), $shown);
        $this->assertNotSame($this->ownProposals(2), $shown, 'O cenário tem de distinguir as duas bases.');
    }

    #[Test]
    public function without_stored_proposals_the_last_unit_previews_what_proposing_would_store(): void
    {
        $this->useScaleZeroToTwenty();
        [$class, $last] = $this->context(2);

        $before = $this->shownProposals($class, $last);
        $this->assertNotSame($this->ownProposals(2), $before);

        $this->propose(2);

        $this->assertSame($this->classificationProposals($class, $last), $before);
    }

    #[Test]
    public function the_last_unit_level_matches_the_sheet_and_is_what_using_the_proposal_records(): void
    {
        [$class, $last] = $this->context(2);
        $this->propose(2);

        $shown = $this->shownProposals($class, $last);

        $sheet = $this->asTenant(function (): array {
            $class = $this->schoolClass();

            return app(BuildEvaluationSheet::class)->for($class, $this->period($class, 2))['students'];
        });

        foreach ($sheet as $student) {
            if ($student['classification'] === null) {
                continue;
            }

            $this->assertSame($student['classification']['current_scale_level_code'], $shown[$student['name']]['value']);
        }

        foreach ($this->rows($class, $last, 'results') as $row) {
            if (($row['classification']['can_confirm'] ?? false) !== true) {
                continue;
            }

            $this->actingAs($this->teacher)
                ->post("/classes/{$class}/classifications/{$last}/{$row['enrollment_ulid']}/decide", [])
                ->assertSessionHasNoErrors();
        }

        $decided = 0;

        foreach ($this->rows($class, $last, 'results') as $row) {
            if (($row['classification']['final'] ?? null) === null) {
                continue;
            }

            $this->assertSame($shown[$row['name']]['value'], $row['classification']['final']['code']);
            $this->assertSame($shown[$row['name']], $row['proposal']);
            $decided++;
        }

        $this->assertGreaterThan(0, $decided);
    }

    #[Test]
    public function a_stored_proposal_is_shown_as_stored_even_when_the_data_moved_on(): void
    {
        $this->useScaleZeroToTwenty();
        [$class, $last] = $this->context(2);
        $this->propose(2);

        $this->asTenant(function (): void {
            $class = $this->schoolClass();

            Classification::query()
                ->where('academic_period_id', $this->period($class, 2)->id)
                ->update(['proposed_normalized_value' => '5.000000', 'proposed_value' => '5.000']);
        });

        $shown = $this->shownProposals($class, $last);

        $this->assertSame($this->classificationProposals($class, $last), $shown);
        $this->assertContains('1', array_column($shown, 'value'));
    }

    private function useScaleZeroToTwenty(): void
    {
        $this->asTenant(function (): void {
            DB::table('assessment_profile_versions')
                ->where('id', $this->schoolClass()->assessment_profile_version_id)
                ->update(['scale_id' => Scale::where('name', 'Escala 0 a 20')->firstOrFail()->id]);
        });
    }

    private function propose(int $sequence): void
    {
        $this->asTenant(function () use ($sequence): void {
            $class = $this->schoolClass();
            app(ProposeClassifications::class)->forPeriod($class, $this->period($class, $sequence));
        });
    }

    /**
     * @return array{string, string} class ulid, period ulid
     */
    private function context(int $sequence): array
    {
        return $this->asTenant(function () use ($sequence): array {
            $class = $this->schoolClass();

            return [$class->ulid, $this->period($class, $sequence)->ulid];
        });
    }

    /**
     * The proposals the unit's OWN result would give, by student name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function ownProposals(int $sequence): array
    {
        return $this->asTenant(function () use ($sequence): array {
            $class = $this->schoolClass();
            $version = $class->profileVersion;
            $scale = $version->scale()->with('levels')->first();
            $proposals = [];

            foreach (app(ClassResultsCalculator::class)->forPeriod($class, $this->period($class, $sequence)) as $row) {
                $proposals[$row['enrollment']->student->identity->display_name] = app(ScaleProposalResolver::class)->resolve(
                    $scale,
                    $row['outcome']->scaleLevelId,
                    $row['outcome']->normalizedValue,
                    $row['outcome']->proposedValue,
                    $version->rounding_mode ?? 'half_up',
                    $version->rounding_scale ?? 0,
                )->toPayload();
            }

            ksort($proposals);

            return $proposals;
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $class, string $period, string $screen): array
    {
        $response = $this->actingAs($this->teacher)->get("/classes/{$class}/{$screen}/{$period}");
        $response->assertOk();

        /** @var array{props: array{rows: list<array<string, mixed>>}} $page */
        $page = $response->viewData('page');

        return $page['props']['rows'];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function shownProposals(string $class, string $period): array
    {
        $proposals = array_column($this->rows($class, $period, 'results'), 'proposal', 'name');
        ksort($proposals);

        return $proposals;
    }

    /**
     * Classificações, with «no row yet» read as that student having no result.
     *
     * @return array<string, array<string, mixed>>
     */
    private function classificationProposals(string $class, string $period): array
    {
        $proposals = [];

        foreach ($this->rows($class, $period, 'classifications') as $row) {
            $proposals[$row['name']] = $row['classification']['proposal']
                ?? ['value' => null, 'state' => 'no_result', 'is_percentage' => false];
        }

        ksort($proposals);

        return $proposals;
    }

    private function schoolClass(): SchoolClass
    {
        return SchoolClass::where('label', '7.º A')->firstOrFail();
    }

    private function period(SchoolClass $class, int $sequence): AcademicPeriod
    {
        return $class->academicYear->periods()->where('sequence', $sequence)->firstOrFail();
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
}
