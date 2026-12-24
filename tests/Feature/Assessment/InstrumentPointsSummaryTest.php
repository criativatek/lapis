<?php

namespace Tests\Feature\Assessment;

use App\Models\Domain;
use App\Models\Instrument;
use App\Models\InstrumentGroup;
use App\Models\InstrumentItem;
use App\Models\ItemDomainAllocation;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\Analysis\BuildResultsAnalysis;
use App\Services\Assessment\AssessmentSummaryQuery;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The points that count and the effective denominator that both «Avaliações» and the grid receive:
 * the profile's absence rule and the bonus rule applied on the server, never rebuilt by the client.
 * Fictitious data.
 */
class InstrumentPointsSummaryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Each row is [points possible, state (null: no record), points earned, is bonus].
     *
     * @return array<string, array{string, list<array{int, string|null, int|null, bool}>, float|null, float, string|null}>
     */
    public static function cases(): array
    {
        $scored = [10, 'assessed', 8, false];
        $absent = [10, 'absent', null, false];
        $justified = [10, 'absent_justified', null, false];
        $bonus = [5, 'assessed', 5, true];
        $pending = [10, 'pending', null, false];

        return [
            'zero_all, absence with bonus: 65 %, not 130 %' => ['zero_all', [$scored, $absent, $bonus], 13.0, 20.0, '65.000000'],
            'zero_all, absence without bonus: 40 %, not 80 %' => ['zero_all', [$scored, $absent], 8.0, 20.0, '40.000000'],
            'exclude_all, absence with bonus' => ['exclude_all', [$scored, $absent, $bonus], 10.0, 10.0, '100.000000'],
            'exclude_all, absence without bonus' => ['exclude_all', [$scored, $absent], 8.0, 10.0, '80.000000'],
            'zero_unjustified_only, justified absence stays out' => ['zero_unjustified_only', [$scored, $justified], 8.0, 10.0, '80.000000'],
            'every question pending' => ['zero_all', [$pending, $pending], null, 0.0, null],
            'no records at all' => ['zero_all', [[10, null, null, false], [10, null, null, false]], null, 0.0, null],
        ];
    }

    /** @param list<array{int, string|null, int|null, bool}> $rows */
    #[Test]
    #[DataProvider('cases')]
    public function both_surfaces_receive_the_counted_points_and_the_effective_denominator(
        string $absenceMode,
        array $rows,
        ?float $counted,
        float $possible,
        ?string $engineGlobal,
    ): void {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        [$instrument, $enrollmentId] = app(CurrentOrganization::class)->runFor(
            $teacher->personalOrganization(),
            fn (): array => $this->buildInstrument($absenceMode, $rows),
        );
        $hasRecords = collect($rows)->contains(fn (array $row): bool => $row[1] !== null);

        [$summary, $official] = app(CurrentOrganization::class)->runFor($teacher->personalOrganization(), fn (): array => [
            app(AssessmentSummaryQuery::class)->summaryFor(Instrument::findOrFail($instrument->id)),
            app(BuildResultsAnalysis::class)->officialCells(Instrument::findOrFail($instrument->id)),
        ]);
        $student = collect($summary['students'])->firstWhere('enrollment_id', $enrollmentId);

        $this->assertSame($hasRecords ? ['counted' => $counted, 'possible' => $possible] : null, $student['points']);
        // The by-points figure agrees with the engine on a single-domain element.
        $this->assertSame($engineGlobal, $official['students'][$enrollmentId]['global']['exact']);

        $this->actingAs($teacher)->get("/instruments/{$instrument->ulid}")->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->component('instruments/Grid')->where('points', function ($points) use ($enrollmentId, $hasRecords, $counted, $possible): bool {
                $figure = collect($points)->get($enrollmentId);

                if (! $hasRecords) {
                    return $figure === null;
                }

                // JSON writes 13.0 as 13: compared by value.
                return $figure['counted'] == $counted && ($figure['counted'] === null) === ($counted === null)
                    && $figure['possible'] == $possible
                    && $figure['groups'][0]['possible'] == $possible;
            }),
        );
    }

    /**
     * @param  list<array{int, string|null, int|null, bool}>  $rows
     * @return array{Instrument, int}
     */
    private function buildInstrument(string $absenceMode, array $rows): array
    {
        $class = SchoolClass::where('label', '7.º A')->firstOrFail();
        $enrollment = $class->enrollments()->with('student.identity')->get()
            ->firstOrFail(fn ($candidate) => $candidate->student->identity->display_name === 'Carolina Nunes');
        $domainId = Domain::where('code', 'ESCRITA')->firstOrFail()->id;

        DB::table('assessment_profile_versions')->where('id', $class->assessment_profile_version_id)->update(['absence_mode' => $absenceMode]);
        DB::table('profile_version_domains')->where('assessment_profile_version_id', $class->assessment_profile_version_id)->update(['weight_percent' => 0]);
        DB::table('profile_version_domains')->where('assessment_profile_version_id', $class->assessment_profile_version_id)
            ->where('domain_id', $domainId)->update(['weight_percent' => 100]);

        $base = Instrument::query()->orderBy('id')->firstOrFail();
        $baseGroup = InstrumentGroup::where('instrument_id', $base->id)->firstOrFail();
        Instrument::query()->update(['status' => 'cancelled']);

        $instrument = $base->replicate(['ulid']);
        $instrument->fill(['title' => 'Teste fictício', 'status' => 'in_correction', 'applied_on' => '2026-10-20', 'total_points' => null, 'counts_toward_classification' => true]);
        $instrument->save();
        $group = $baseGroup->replicate(['ulid']);
        $group->instrument_id = $instrument->id;
        $group->save();

        foreach ($rows as $index => [$pointsPossible, $state, $pointsEarned, $isBonus]) {
            $item = InstrumentItem::create([
                'instrument_id' => $instrument->id, 'instrument_group_id' => $group->id, 'code' => 'Q'.($index + 1), 'label' => '',
                'sequence' => $index + 1, 'points_possible' => $pointsPossible, 'scoring_mode' => 'points', 'is_bonus' => $isBonus,
            ]);
            ItemDomainAllocation::create(['instrument_item_id' => $item->id, 'domain_id' => $domainId, 'allocation_percent' => '100']);

            if ($state !== null) {
                StudentItemScore::create([
                    'instrument_id' => $instrument->id, 'instrument_item_id' => $item->id, 'enrollment_id' => $enrollment->id,
                    'result_state' => $state, 'points_earned' => $pointsEarned,
                ]);
            }
        }

        return [$instrument->fresh(), $enrollment->id];
    }
}
