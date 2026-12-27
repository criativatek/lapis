<?php

namespace Tests\Feature\Assessment;

use App\Models\Domain;
use App\Models\Instrument;
use App\Models\InstrumentGroup;
use App\Models\InstrumentItem;
use App\Models\ItemDomainAllocation;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\SubjectParticipation;
use App\Models\SubjectParticipationReason;
use App\Models\SubjectParticipationState;
use App\Models\User;
use App\Services\Assessment\Analysis\BuildResultsAnalysis;
use App\Services\Assessment\Analysis\InstrumentResultsContext;
use App\Services\Assessment\AssessmentSummaryQuery;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Reporting\ClassDocuments\InstrumentGrid;
use App\Services\Reporting\ClassDocuments\InstrumentGridOptions;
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

        $this->assertSame($hasRecords ? ['counted' => $counted, 'possible' => $possible, 'percent_exact' => $counted === null ? null : $engineGlobal, 'absent' => false] : null, $student['points']);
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
     * §11.4: an element that is not the student's sends no figure, whatever the cells hold. The
     * element is applied on 2026-10-20 and absences count as zero.
     *
     * @return array<string, array{string, list<array{int, string|null, int|null, bool}>}>
     */
    public static function notCoveredCases(): array
    {
        $full = [10, 'assessed', 10, false];
        $bonus = [5, 'assessed', 5, true];

        return [
            'late enrolment, 8/10 and an absence (was 40 %)' => ['late', [[10, 'assessed', 8, false], [10, 'absent', null, false]]],
            'late enrolment, 10/10 with bonus 5 (was 150 %)' => ['late', [$full, $bonus]],
            'non-attendance window, 10/10 with bonus 5 (was 150 % and «Corrigida»)' => ['window', [$full, $bonus]],
            'non-attendance window with no cells at all (was «Por corrigir»)' => ['window', [[10, null, null, false], [5, null, null, true]]],
        ];
    }

    /** @param list<array{int, string|null, int|null, bool}> $rows */
    #[Test]
    #[DataProvider('notCoveredCases')]
    public function an_element_that_is_not_the_students_sends_no_figure(string $reason, array $rows): void
    {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        [$instrument, $enrollmentId, $summary, $progress, $pending] = app(CurrentOrganization::class)->runFor($teacher->personalOrganization(), function () use ($reason, $rows): array {
            [$instrument, $enrollmentId] = $this->buildInstrument('zero_all', $rows);

            if ($reason === 'late') {
                DB::table('enrollments')->where('id', $enrollmentId)->update(['enrolled_on' => '2026-11-01']);
            } else {
                SubjectParticipation::create([
                    'enrollment_id' => $enrollmentId, 'state' => SubjectParticipationState::NotAttending,
                    'reason' => SubjectParticipationReason::AlternativeSubject, 'reason_detail' => 'PLNM',
                    'effective_from' => '2026-10-01', 'effective_until' => null,
                ]);
            }

            $completeness = app(InstrumentCompleteness::class);

            return [
                $instrument,
                $enrollmentId,
                app(AssessmentSummaryQuery::class)->summaryFor(Instrument::findOrFail($instrument->id)),
                $completeness->for(Instrument::findOrFail($instrument->id)),
                $completeness->pendingEnrollmentIds(Instrument::findOrFail($instrument->id)),
            ];
        });

        // Not in the students, the cards, the progress or the names that block «Concluir correção».
        $this->assertNull(collect($summary['students'])->firstWhere('enrollment_id', $enrollmentId));
        $this->assertNotNull(collect($summary['nonApplicableStudents'])->firstWhere('enrollment_id', $enrollmentId));
        $this->assertNotContains($enrollmentId, $pending);
        $this->assertSame(count($summary['students']), $summary['summary']['applicable']);
        $this->assertSame($progress['applicable'], $summary['summary']['applicable']);
        $this->assertSame(0, $summary['summary']['completed']);
        $this->assertSame(0, $summary['summary']['absent']);

        $this->assertArrayNotHasKey('scores', $summary);
        $this->assertArrayNotHasKey('items', $summary);

        $this->actingAs($teacher)->get("/instruments/{$instrument->ulid}")->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->where('points', function ($points) use ($enrollmentId, $reason): bool {
                $figure = collect(collect($points)->get($enrollmentId))->all();

                return $figure['applies'] === false && $figure['counted'] === null
                    && $figure['not_attending'] === ($reason === 'window')
                    && $figure['possible'] == 0 && collect($figure['groups'])->isEmpty();
            }),
        );
    }

    /**
     * B2: participation and result are two things. A full absence is «Faltou», with the engine's 0 %
     * only when absences count as zero; a bonus never turns it into a corrected element.
     *
     * Each case: absence mode, rows, state, absent, counted, engine global.
     *
     * @return array<string, array{string, list<array{int, string|null, int|null, bool}>, string, bool, float|null, string|null}>
     */
    public static function absenceCases(): array
    {
        $absent = [10, 'absent', null, false];
        $justified = [10, 'absent_justified', null, false];
        $exempt = [10, 'exempt', null, false];
        $bonus = [5, 'assessed', 5, true];
        $blankBonus = [5, null, null, true];

        return [
            'zero_all without bonus: Faltou · 0 %' => ['zero_all', [$absent, $absent], 'absent', true, 0.0, '0.000000'],
            'zero_all with bonus: Faltou · 0 %' => ['zero_all', [$absent, $absent, $bonus], 'absent', true, 0.0, '0.000000'],
            'zero_all, absent and exempt with bonus' => ['zero_all', [$absent, $exempt, $bonus], 'absent', true, 0.0, '0.000000'],
            'zero_all with a blank bonus: nothing left to decide' => ['zero_all', [$absent, $absent, $blankBonus], 'absent', true, 0.0, '0.000000'],
            'exclude_all with a blank bonus: nothing left to decide' => ['exclude_all', [$absent, $absent, $blankBonus], 'absent', true, null, null],
            'an absence and a missing cell is not a full absence' => ['zero_all', [$absent, [10, null, null, false]], 'pending', false, null, '0.000000'],
            'an absence and a question under review is not a full absence' => ['zero_all', [$absent, [10, 'under_review', null, false]], 'under_review', false, null, '0.000000'],
            'exclude_all without bonus: Faltou, no figure' => ['exclude_all', [$absent, $absent], 'absent', true, null, null],
            'exclude_all with bonus: Faltou, no figure' => ['exclude_all', [$absent, $absent, $bonus], 'absent', true, null, null],
            'exclude_all with one bonus under review and one blank' => ['exclude_all', [$absent, $absent, [5, 'under_review', null, true], $blankBonus], 'under_review', true, null, null],
            'zero_unjustified_only, justified: Faltou, no figure' => ['zero_unjustified_only', [$justified, $justified, $bonus], 'absent', true, null, null],
            'zero_unjustified_only, unjustified: Faltou · 0 %' => ['zero_unjustified_only', [$absent, $justified, $bonus], 'absent', true, 0.0, '0.000000'],
            'control: a partial absence keeps the normal percentage' => ['zero_all', [[10, 'assessed', 8, false], $absent], 'assessed', false, 8.0, '40.000000'],
            'control: blank answers marked 0 are not an absence' => ['zero_all', [[10, 'assessed', 0, false], [10, 'assessed', 0, false]], 'assessed', false, 0.0, '0.000000'],
            'exempt with bonus is neither corrected nor absent' => ['zero_all', [$exempt, $exempt, $bonus], 'exempt', false, null, null],
        ];
    }

    /** @param list<array{int, string|null, int|null, bool}> $rows */
    #[Test]
    #[DataProvider('absenceCases')]
    public function a_full_absence_is_said_apart_from_the_result(
        string $absenceMode,
        array $rows,
        string $stateKey,
        bool $absent,
        ?float $counted,
        ?string $engineGlobal,
    ): void {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        [$instrument, $enrollmentId, $summary, $official, $pending] = app(CurrentOrganization::class)->runFor($teacher->personalOrganization(), function () use ($absenceMode, $rows): array {
            [$instrument, $enrollmentId] = $this->buildInstrument($absenceMode, $rows);

            return [
                $instrument,
                $enrollmentId,
                app(AssessmentSummaryQuery::class)->summaryFor(Instrument::findOrFail($instrument->id)),
                app(BuildResultsAnalysis::class)->officialCells(Instrument::findOrFail($instrument->id)),
                app(InstrumentCompleteness::class)->pendingEnrollmentIds(Instrument::findOrFail($instrument->id)),
            ];
        });

        $student = collect($summary['students'])->firstWhere('enrollment_id', $enrollmentId);

        $this->assertSame(in_array($stateKey, ['pending', 'under_review'], true), in_array($enrollmentId, $pending, true));
        $this->assertSame($stateKey, $student['state_key']);
        $this->assertSame($absent, $student['points']['absent']);
        $this->assertSame($counted, $student['points']['counted']);
        $this->assertSame($engineGlobal, $official['students'][$enrollmentId]['global']['exact']);

        $this->actingAs($teacher)->get("/instruments/{$instrument->ulid}")->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->where('points', function ($points) use ($enrollmentId, $absent, $counted): bool {
                $figure = collect(collect($points)->get($enrollmentId))->all();

                return $figure['absent'] === $absent && $figure['counted'] == $counted && ($figure['counted'] === null) === ($counted === null);
            }),
        );

        // The grid and Resultados read one status, and neither says «por classificar» beside a full
        // absence.
        app(CurrentOrganization::class)->runFor($teacher->personalOrganization(), function () use ($instrument, $enrollmentId, $official, $absent, $engineGlobal): void {
            Instrument::query()->whereKey($instrument->id)->update(['status' => 'completed']);
            $results = app(BuildResultsAnalysis::class)->forInstrument(Instrument::findOrFail($instrument->id), false);
            $result = collect($results['students'])->firstWhere('enrollment_id', $enrollmentId);

            $this->assertSame($official['students'][$enrollmentId]['status'], $result['status']);

            if ($absent && $engineGlobal === null) {
                $this->assertContains($result['status'], ['absent', 'absent_justified', 'under_review']);
            }
        });
    }

    /**
     * Domain A (Leitura): the normal question is exempt or annulled and there is a blank bonus.
     * Domain B (Escrita): the student was absent. A says what A's own question says, not «Ausente».
     *
     * @return array<string, array{string}>
     */
    public static function otherDomainCases(): array
    {
        return ['exempt' => ['exempt'], 'annulled' => ['annulled']];
    }

    #[Test]
    #[DataProvider('otherDomainCases')]
    public function a_full_absence_does_not_turn_an_exempt_or_annulled_domain_into_absent(string $state): void
    {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        app(CurrentOrganization::class)->runFor($teacher->personalOrganization(), function () use ($state): void {
            [$instrument, $enrollmentId] = $this->buildInstrument('exclude_all', [[10, $state, null, false], [5, null, null, true], [10, 'absent', null, false]]);
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $reading = Domain::where('code', 'LEITURA')->firstOrFail()->id;
            DB::table('profile_version_domains')->where('assessment_profile_version_id', $class->assessment_profile_version_id)
                ->where('domain_id', $reading)->update(['weight_percent' => 50]);
            ItemDomainAllocation::query()
                ->whereIn('instrument_item_id', InstrumentItem::where('instrument_id', $instrument->id)->whereIn('code', ['Q1', 'Q2'])->pluck('id'))
                ->update(['domain_id' => $reading]);

            $student = app(BuildResultsAnalysis::class)->officialCells(Instrument::findOrFail($instrument->id))['students'][$enrollmentId];

            $this->assertSame('absent', $student['status']);
            $this->assertNull($student['domains']['d'.$reading]['exact']);

            Instrument::query()->whereKey($instrument->id)->update(['status' => 'completed']);
            $dimensions = app(BuildResultsAnalysis::class)->forInstrument(Instrument::findOrFail($instrument->id), false);
            $context = new InstrumentResultsContext(Instrument::findOrFail($instrument->id));
            $observation = collect(collect($context->dimensions())->firstWhere('key', 'd'.$reading)['observations'])
                ->firstWhere('key', (string) $enrollmentId);

            $this->assertSame($state, $observation->status->value);
            $this->assertNotEmpty($dimensions['students']);
        });
    }

    /** With absences counted as zero the blank bonus of a full absence is not «por avaliar»: no partial mark. */
    #[Test]
    public function a_full_absence_with_a_blank_bonus_is_not_a_partial_assessment(): void
    {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        app(CurrentOrganization::class)->runFor($teacher->personalOrganization(), function (): void {
            $absent = [10, 'absent', null, false];
            [$instrument, $enrollmentId] = $this->buildInstrument('zero_all', [$absent, $absent, [5, null, null, true]]);
            Instrument::query()->whereKey($instrument->id)->update(['status' => 'completed']);

            $results = app(BuildResultsAnalysis::class)->forInstrument(Instrument::findOrFail($instrument->id), false);
            $student = collect($results['students'])->firstWhere('enrollment_id', $enrollmentId);
            $this->assertFalse($student['global']['is_partial']);

            $document = app(InstrumentGrid::class)->build(Instrument::findOrFail($instrument->id), InstrumentGridOptions::fromQuery([]));
            $rows = collect($document['blocks'])->flatMap(fn (array $block): array => $block['rows'])
                ->filter(fn (array $row): bool => $row['name'] === 'Carolina Nunes');

            $this->assertNotEmpty($rows);

            $this->assertEmpty(array_filter($document['notes'], fn (string $note): bool => str_contains($note, 'Avaliação parcial')));

            foreach ($rows as $row) {
                $this->assertEmpty(array_filter($row['cells'], fn (array $cell): bool => str_ends_with((string) $cell['text'], '*')));
            }
        });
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
