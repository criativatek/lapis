<?php

namespace Tests\Feature\Assessment;

use App\Actions\SubjectParticipation\MarkNotAttendingSubject;
use App\Models\AcademicYear;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\ScaleLevel;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubjectParticipationReason;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\CompleteCorrection;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentItemAnalysis;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\RecordScores;
use App\Services\Reporting\ClassDocuments\InstrumentGrid;
use App\Services\Reporting\ClassDocuments\InstrumentGridOptions;
use App\Services\StudentEnrollmentService;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\InstrumentTypesSeeder;
use Database\Seeders\SystemScalesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The item analysis of an instrument (F1-C): per question, group, domain and content,
 * descriptive, in decimal arithmetic, with the absences, exemptions, «não aplicável» and
 * marks still to give counted as COVERAGE and never as zeros — and the very same
 * figures the grid's PDF draws.
 *
 * Seven students attend from the start (#1–#7); #8 enrols on 2026-12-01, after the
 * instrument was applied, and is nobody's zero. Marks (Q1 and Q2 have a quota of 10,
 * Q3 is a bonus of 2, Q4 has no quota):
 *
 *   #1  Q1 10 · Q2 5  · Q3 2          #5  Q1 n/a · Q2 10
 *   #2  Q1 5  · Q2 0                  #6  nothing marked
 *   #3  absent in all but Q4          #7  Q1 0 · Q2 10 · Q3 absent
 *   #4  exempt in all but Q4
 */
class InstrumentItemAnalysisTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();

        $this->seed(SystemScalesSeeder::class);
        $this->seed(InstrumentTypesSeeder::class);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback, ?Organization $organization = null): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization ?? $this->organization, $callback);
    }

    /**
     * @return array{0: SchoolClass, 1: Domain, 2: Domain}
     */
    private function classWithStudents(): array
    {
        return $this->asTenant(function (): array {
            $year = AcademicYear::create([
                'label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30',
                'status' => 'active', 'country_code' => 'PT',
            ]);
            $year->periods()->create([
                'label' => '1.º Período', 'kind' => 'term', 'sequence' => 1,
                'starts_on' => '2026-09-14', 'ends_on' => '2026-12-19', 'status' => 'open',
            ]);
            $subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Matemática']);

            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil', 'description' => 'Cenário.'],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                [['name' => 'Números', 'weight' => 60], ['name' => 'Geometria', 'weight' => 40]],
                ['8.º'],
            );
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $this->teacher);

            $class = SchoolClass::create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id,
                'label' => '8.º A', 'grade_level' => '8.º', 'status' => 'active',
                'assessment_profile_version_id' => $version->id,
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            $service = app(StudentEnrollmentService::class);
            foreach (range(1, 7) as $number) {
                $service->enrollNew($class, ['name' => "Aluno {$number}", 'class_number' => $number, 'enrolled_on' => '2026-09-14']);
            }
            $service->enrollNew($class, ['name' => 'Aluno 8', 'class_number' => 8, 'enrolled_on' => '2026-12-01']);

            return [$class, Domain::where('name', 'Números')->firstOrFail(), Domain::where('name', 'Geometria')->firstOrFail()];
        });
    }

    /**
     * The instrument of the class docblock, left `in_correction` unless `$conclude`.
     */
    private function scenario(bool $conclude = false): Instrument
    {
        [$class, $numbers, $geometry] = $this->classWithStudents();

        return $this->asTenant(function () use ($class, $numbers, $geometry, $conclude): Instrument {
            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $class->academicYear->periods()->firstOrFail()->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Teste 1', 'applied_on' => '2026-10-15', 'status' => 'in_correction',
                'counts_toward_classification' => true, 'purpose' => 'summative',
                'total_points' => 20, 'allow_bonus' => true,
            ], [
                ['code' => 'Q1', 'label' => 'Frações', 'points_possible' => 10, 'group_index' => 0, 'domains' => [['domain_id' => $numbers->id, 'allocation_percent' => 100]]],
                ['code' => 'Q3', 'label' => '  frações ', 'points_possible' => 2, 'is_bonus' => true, 'group_index' => 0, 'domains' => [['domain_id' => $numbers->id, 'allocation_percent' => 100]]],
                ['code' => 'Q2', 'label' => 'Triângulos', 'points_possible' => 10, 'group_index' => 1, 'domains' => [['domain_id' => $geometry->id, 'allocation_percent' => 100]]],
                ['code' => 'Q4', 'label' => null, 'points_possible' => null, 'group_index' => 1],
            ], [['label' => 'Grupo I'], ['label' => 'Grupo II']]);

            $byNumber = $class->enrollments()->get()->keyBy('class_number');
            $items = $instrument->items()->get()->keyBy('code');
            $cells = [];

            $mark = function (int $number, string $code, ResultState $state, ?float $points = null) use (&$cells, $byNumber, $items): void {
                $cells[] = [
                    'enrollment_id' => $byNumber[$number]->id,
                    'instrument_item_id' => $items[$code]->id,
                    'result_state' => $state->value,
                    ...($points === null ? [] : ['points_earned' => $points]),
                ];
            };

            $mark(1, 'Q1', ResultState::Assessed, 10);
            $mark(1, 'Q2', ResultState::Assessed, 5);
            $mark(1, 'Q3', ResultState::Assessed, 2);
            $mark(2, 'Q1', ResultState::Assessed, 5);
            $mark(2, 'Q2', ResultState::Assessed, 0);
            $mark(5, 'Q1', ResultState::NotApplicable);
            $mark(5, 'Q2', ResultState::Assessed, 10);
            $mark(7, 'Q1', ResultState::Assessed, 0);
            $mark(7, 'Q2', ResultState::Assessed, 10);
            $mark(7, 'Q3', ResultState::Absent);
            foreach (['Q1', 'Q2', 'Q3'] as $code) {
                $mark(3, $code, ResultState::Absent);
                $mark(4, $code, ResultState::Exempt);
            }
            app(RecordScores::class)->save($instrument, $cells, $this->teacher);

            if ($conclude) {
                // Close the cells still pending so the correction may be concluded.
                $rest = [];
                foreach ([[2, 'Q3'], [5, 'Q3'], [6, 'Q1'], [6, 'Q2'], [6, 'Q3'], [1, 'Q4'], [2, 'Q4'], [3, 'Q4'], [4, 'Q4'], [5, 'Q4'], [6, 'Q4'], [7, 'Q4']] as [$number, $code]) {
                    $rest[] = ['enrollment_id' => $byNumber[$number]->id, 'instrument_item_id' => $items[$code]->id, 'result_state' => ResultState::Exempt->value];
                }
                app(RecordScores::class)->save($instrument, $rest, $this->teacher);
                app(CompleteCorrection::class)->complete(Instrument::findOrFail($instrument->id), $this->teacher);
            }

            return Instrument::findOrFail($instrument->id);
        });
    }

    /**
     * A class WITHOUT an assessment profile, with `$students` attending from the start
     * (#1…) — the engine has no domain there and so no `out_of_scope` of its own.
     *
     * @return array{0: SchoolClass, 1: Instrument}
     */
    private function profilelessInstrument(int $students): array
    {
        return $this->asTenant(function () use ($students): array {
            $year = AcademicYear::create([
                'label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30',
                'status' => 'active', 'country_code' => 'PT',
            ]);
            $year->periods()->create([
                'label' => '1.º Período', 'kind' => 'term', 'sequence' => 1,
                'starts_on' => '2026-09-14', 'ends_on' => '2026-12-19', 'status' => 'open',
            ]);
            $subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Matemática']);
            $class = SchoolClass::create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id,
                'label' => '8.º B', 'grade_level' => '8.º', 'status' => 'active',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            $service = app(StudentEnrollmentService::class);
            foreach (range(1, $students) as $number) {
                $service->enrollNew($class, ['name' => "Aluno {$number}", 'class_number' => $number, 'enrolled_on' => '2026-09-14']);
            }

            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $year->periods()->firstOrFail()->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Teste sem perfil', 'applied_on' => '2026-10-15', 'status' => 'in_correction',
                'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
            ], [['code' => 'Q1', 'label' => 'Frações', 'points_possible' => 10]]);

            return [$class, Instrument::findOrFail($instrument->id)];
        });
    }

    /**
     * @param  array<int, array{0: ResultState, 1: float|null}>  $marks  by class number, for Q1
     */
    private function markQ1(SchoolClass $class, Instrument $instrument, array $marks): void
    {
        $this->asTenant(function () use ($class, $instrument, $marks): void {
            $byNumber = $class->enrollments()->get()->keyBy('class_number');
            $item = $instrument->items()->firstOrFail();
            $cells = [];

            foreach ($marks as $number => [$state, $points]) {
                $cells[] = [
                    'enrollment_id' => $byNumber[$number]->id,
                    'instrument_item_id' => $item->id,
                    'result_state' => $state->value,
                    ...($points === null ? [] : ['points_earned' => $points]),
                ];
            }

            app(RecordScores::class)->save($instrument, $cells, $this->teacher);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function pdfDocument(Instrument $instrument): array
    {
        // The charts exist only for a concluded correction.
        $this->asTenant(fn () => Instrument::whereKey($instrument->id)->update(['status' => 'completed']));

        return $this->asTenant(fn (): array => app(InstrumentGrid::class)->build(
            Instrument::findOrFail($instrument->id),
            InstrumentGridOptions::fromQuery(['graficos' => '1']),
        ));
    }

    /** @param  array<string, mixed>  $document */
    private function printedRows(array $document): int
    {
        return count($document['blocks'][0]['rows']);
    }

    /**
     * @return array<string, mixed>
     */
    private function analysis(Instrument $instrument): array
    {
        return $this->asTenant(fn (): array => app(InstrumentItemAnalysis::class)->forInstrument(Instrument::findOrFail($instrument->id)) ?? []);
    }

    /**
     * @param  array<string, mixed>  $analysis
     * @return array<string, mixed>
     */
    private function question(array $analysis, string $code): array
    {
        foreach ($analysis['questions'] as $question) {
            if ($question['code'] === $code) {
                return $question;
            }
        }

        $this->fail("No question {$code} in the analysis.");
    }

    #[Test]
    public function a_question_is_measured_among_the_assessed_and_the_rest_is_coverage_never_zero(): void
    {
        $analysis = $this->analysis($this->scenario());

        // The late entrant (#8) is not on the roster.
        $this->assertSame(7, $analysis['covered']);

        $q1 = $this->question($analysis, 'Q1');
        $this->assertSame(3, $q1['assessed']);
        $this->assertSame('5', $q1['mean_points']);
        $this->assertSame('50.0', $q1['mean_percent']);
        $this->assertSame([1, 1, 1], [$q1['full'], $q1['partial'], $q1['zero']]);
        $this->assertSame(['0', '10'], [$q1['minimum'], $q1['maximum']]);
        $this->assertEquals(
            ['absent' => 1, 'exempt' => 1, 'not_applicable' => 1, 'pending' => 1, 'other' => 0],
            array_intersect_key($q1, array_flip(['absent', 'exempt', 'not_applicable', 'pending', 'other'])),
        );
        // Everyone on the roster is in exactly one bucket.
        $this->assertSame(7, $q1['assessed'] + $q1['absent'] + $q1['exempt'] + $q1['not_applicable'] + $q1['pending'] + $q1['other']);

        $q2 = $this->question($analysis, 'Q2');
        $this->assertSame(4, $q2['assessed']);
        $this->assertSame('6.25', $q2['mean_points']);
        $this->assertSame('62.5', $q2['mean_percent']);
        $this->assertSame([2, 1, 1], [$q2['full'], $q2['partial'], $q2['zero']]);
    }

    #[Test]
    public function a_bonus_question_is_flagged_and_its_mean_is_not_capped(): void
    {
        $analysis = $this->analysis($this->scenario());

        $q3 = $this->question($analysis, 'Q3');
        $this->assertTrue($q3['is_bonus']);
        $this->assertSame(1, $q3['assessed']);
        $this->assertSame('100.0', $q3['mean_percent']);
        $this->assertSame(2, $q3['absent']);
        $this->assertSame(1, $q3['exempt']);
        $this->assertSame(3, $q3['pending']);
    }

    #[Test]
    public function a_question_without_quota_has_no_mean_and_no_split(): void
    {
        $analysis = $this->analysis($this->scenario());

        $q4 = $this->question($analysis, 'Q4');
        $this->assertTrue($q4['without_quota']);
        $this->assertNull($q4['mean_percent']);
        $this->assertNull($q4['mean_points']);
        $this->assertNull($q4['full']);
        $this->assertNull($q4['zero']);
        $this->assertSame(7, $q4['pending']);
    }

    #[Test]
    public function groups_domains_and_contents_pool_the_assessed_cells_and_a_bonus_never_enters_the_denominator(): void
    {
        $analysis = $this->analysis($this->scenario());

        // Grupo I = Q1 + Q3 (bonus): (15 + 2) / (3 × 10) = 56.7 %.
        $this->assertSame(['Grupo I', 'Grupo II'], array_column($analysis['groups'], 'label'));
        $this->assertSame('56.7', $analysis['groups'][0]['mean_percent']);
        // Grupo II = Q2 + Q4 (no quota): 25 / 40 = 62.5 %.
        $this->assertSame('62.5', $analysis['groups'][1]['mean_percent']);

        $this->assertSame(['Números', 'Geometria'], array_column($analysis['domains'], 'label'));
        $this->assertSame('56.7', $analysis['domains'][0]['mean_percent']);
        $this->assertSame('62.5', $analysis['domains'][1]['mean_percent']);
        $this->assertSame(1, $analysis['questions_without_domain']);

        // «Frações» and «  frações » are one content; the first wording is shown.
        $contents = array_column($analysis['contents'], null, 'label');
        $this->assertSame(['Frações', 'Triângulos', 'Sem conteúdo indicado'], array_keys($contents));
        $this->assertSame(2, $contents['Frações']['questions']);
        $this->assertSame('56.7', $contents['Frações']['mean_percent']);
        $this->assertNull($contents['Sem conteúdo indicado']['mean_percent']);
    }

    #[Test]
    public function a_single_group_domain_or_content_is_not_offered(): void
    {
        [$class, $numbers] = $this->classWithStudents();

        $instrument = $this->asTenant(fn (): Instrument => app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => $class->academicYear->periods()->firstOrFail()->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Simples', 'applied_on' => '2026-10-15', 'status' => 'in_correction',
            'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
        ], [
            ['code' => 'Q1', 'label' => 'Frações', 'points_possible' => 10, 'domains' => [['domain_id' => $numbers->id, 'allocation_percent' => 100]]],
        ]));

        $analysis = $this->analysis($instrument);

        $this->assertSame([], $analysis['groups']);
        $this->assertSame([], $analysis['domains']);
        $this->assertSame([], $analysis['contents']);
        $this->assertCount(1, $analysis['questions']);
    }

    #[Test]
    public function the_analysis_carries_no_names_no_identifiers_and_an_empty_documented_signals_list(): void
    {
        $analysis = $this->analysis($this->scenario());
        $encoded = json_encode($analysis, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('Aluno', $encoded);
        $this->assertStringNotContainsString('enrollment', $encoded);
        $this->assertSame([], $analysis['signals']);
        $this->assertNull($analysis['caution'] ?? null, 'seven students: no caution');
    }

    #[Test]
    public function fewer_than_five_students_carry_a_caution(): void
    {
        [$class, $numbers] = $this->classWithStudents();
        $this->asTenant(function () use ($class): void {
            // Leave only three of the seven on the roster.
            $class->enrollments()->whereIn('class_number', [4, 5, 6, 7])->update(['enrolled_on' => '2026-12-01']);
        });

        $instrument = $this->asTenant(fn (): Instrument => app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => $class->academicYear->periods()->firstOrFail()->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Poucos', 'applied_on' => '2026-10-15', 'status' => 'in_correction',
            'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
        ], [['code' => 'Q1', 'label' => 'Frações', 'points_possible' => 10, 'domains' => [['domain_id' => $numbers->id, 'allocation_percent' => 100]]]]));

        $analysis = $this->analysis($instrument);

        $this->assertSame(3, $analysis['covered']);
        $this->assertStringContainsString('n = 3', (string) $analysis['caution']);
    }

    #[Test]
    public function a_draft_instrument_has_no_analysis(): void
    {
        $instrument = $this->scenario();
        $this->asTenant(fn () => Instrument::whereKey($instrument->id)->update(['status' => 'draft']));

        $this->assertSame([], $this->analysis($instrument));
    }

    #[Test]
    public function the_pdf_chart_reads_the_same_figures_as_the_analysis(): void
    {
        $instrument = $this->scenario(conclude: true);
        // The grid prints a quota; a question with a quota of zero is the printable
        // form of «sem cotação» (a NULL quota is a pre-existing gap of the grid itself).
        $this->asTenant(fn () => InstrumentItem::query()->where('instrument_id', $instrument->id)->where('code', 'Q4')->update(['points_possible' => 0]));
        $analysis = $this->analysis($instrument);

        $document = $this->asTenant(fn (): array => app(InstrumentGrid::class)->build(
            Instrument::findOrFail($instrument->id),
            InstrumentGridOptions::fromQuery(['graficos' => '1']),
        ));
        $bars = array_column($document['charts']['questions']['bars'], null, 'label');

        foreach ($analysis['questions'] as $question) {
            if ($question['mean_percent'] === null) {
                // No mean: the PDF draws no bar for it, only its coverage.
                $this->assertSame('—', $bars[$question['code']]['value_text']);
                $this->assertNull($bars[$question['code']]['width']);

                continue;
            }

            $this->assertSame(str_replace('.', ',', $question['mean_percent']).' %', $bars[$question['code']]['value_text']);
            $this->assertStringStartsWith($question['assessed'].' de '.$question['covered'].' avaliad', $bars[$question['code']]['detail']);
        }
    }

    // ================================================== roster: ecrã × gráfico do PDF

    #[Test]
    public function without_a_profile_the_screen_and_the_pdf_chart_share_the_roster_and_the_late_entrant_stays_in_the_printed_rows(): void
    {
        [$class, $instrument] = $this->profilelessInstrument(2);

        // #3 enrols after the test was applied.
        $this->asTenant(fn () => app(StudentEnrollmentService::class)->enrollNew($class, ['name' => 'Aluno 3', 'class_number' => 3, 'enrolled_on' => '2026-12-01']));
        $this->markQ1($class, $instrument, [1 => [ResultState::Assessed, 10.0], 2 => [ResultState::Assessed, 0.0], 3 => [ResultState::Assessed, 10.0]]);

        $analysis = $this->analysis($instrument);
        $document = $this->pdfDocument($instrument);
        $bar = $document['charts']['questions']['bars'][0];

        $this->assertSame(2, $analysis['covered']);
        $this->assertSame('50.0', $this->question($analysis, 'Q1')['mean_percent']);
        $this->assertSame('50,0 %', $bar['value_text']);
        $this->assertStringStartsWith('2 de 2 avaliad', $bar['detail']);
        // The printed rows follow the grid's own roster, as before: the late entrant is on it.
        $this->assertSame(3, $this->printedRows($document));
    }

    #[Test]
    public function a_leaver_and_a_non_attendance_window_are_off_the_screen_and_the_pdf_chart_alike(): void
    {
        [$class, $instrument] = $this->profilelessInstrument(4);

        $this->asTenant(function () use ($class): void {
            $byNumber = $class->enrollments()->get()->keyBy('class_number');
            // #3 left before the test; #4 stopped attending the subject before it.
            Enrollment::whereKey($byNumber[3]->id)->update(['left_on' => '2026-10-01']);
            app(MarkNotAttendingSubject::class)->execute($byNumber[4], SubjectParticipationReason::AlternativeSubject, '2026-10-01');
        });
        $this->markQ1($class, $instrument, [
            1 => [ResultState::Assessed, 10.0], 2 => [ResultState::Assessed, 0.0],
            3 => [ResultState::Assessed, 10.0], 4 => [ResultState::Assessed, 10.0],
        ]);

        $analysis = $this->analysis($instrument);
        $bar = $this->pdfDocument($instrument)['charts']['questions']['bars'][0];

        $this->assertSame(2, $analysis['covered']);
        $this->assertSame('50.0', $this->question($analysis, 'Q1')['mean_percent']);
        $this->assertSame('50,0 %', $bar['value_text']);
        $this->assertStringStartsWith('2 de 2 avaliad', $bar['detail']);
    }

    #[Test]
    public function justified_absence_counts_as_absent_and_review_annulled_and_level_marked_cells_count_as_other_never_in_the_mean(): void
    {
        [$class, $instrument] = $this->profilelessInstrument(6);

        $this->markQ1($class, $instrument, [
            1 => [ResultState::Assessed, 10.0],
            2 => [ResultState::Assessed, 5.0],
            3 => [ResultState::AbsentJustified, null],
            4 => [ResultState::UnderReview, null],
            5 => [ResultState::Annulled, null],
            6 => [ResultState::Assessed, 10.0],
        ]);
        // A cell assessed by a LEVEL of the scale, with no points: the only
        // pointless «assessed» the database accepts (sis_assessed_has_value_check:
        // assessed needs points_earned OR scale_level_id). It has no points to
        // measure against the quota, so it counts as «other», never in the mean.
        $levelId = ScaleLevel::query()
            ->whereHas('scale', fn ($query) => $query->where('name', 'Escala 1 a 5'))
            ->value('id');
        $this->asTenant(fn () => DB::table('student_item_scores')
            ->where('instrument_id', $instrument->id)
            ->where('enrollment_id', $class->enrollments()->where('class_number', 6)->value('id'))
            ->update(['points_earned' => null, 'scale_level_id' => $levelId]));

        $q1 = $this->question($this->analysis($instrument), 'Q1');

        $this->assertSame(6, $q1['covered']);
        $this->assertSame(2, $q1['assessed']);
        $this->assertSame('75.0', $q1['mean_percent']);
        $this->assertSame(1, $q1['absent']);
        $this->assertSame(3, $q1['other']);
        $this->assertSame(0, $q1['pending']);
    }

    #[Test]
    public function a_shared_question_weighs_each_domain_by_its_allocation_percent(): void
    {
        [$class, $numbers, $geometry] = $this->classWithStudents();

        $instrument = $this->asTenant(function () use ($class, $numbers, $geometry): Instrument {
            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $class->academicYear->periods()->firstOrFail()->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Partilhada', 'applied_on' => '2026-10-15', 'status' => 'in_correction',
                'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 20,
            ], [
                ['code' => 'Q1', 'label' => 'Frações', 'points_possible' => 10, 'domains' => [
                    ['domain_id' => $numbers->id, 'allocation_percent' => 60],
                    ['domain_id' => $geometry->id, 'allocation_percent' => 40],
                ]],
                ['code' => 'Q2', 'label' => 'Triângulos', 'points_possible' => 10, 'domains' => [['domain_id' => $geometry->id, 'allocation_percent' => 100]]],
            ]);

            $byNumber = $class->enrollments()->get()->keyBy('class_number');
            $items = $instrument->items()->get()->keyBy('code');
            $cells = [];
            foreach ([1 => 10, 2 => 5, 3 => 0] as $number => $points) {
                $cells[] = ['enrollment_id' => $byNumber[$number]->id, 'instrument_item_id' => $items['Q1']->id, 'result_state' => 'assessed', 'points_earned' => $points];
                $cells[] = ['enrollment_id' => $byNumber[$number]->id, 'instrument_item_id' => $items['Q2']->id, 'result_state' => 'assessed', 'points_earned' => 10];
            }
            app(RecordScores::class)->save($instrument, $cells, $this->teacher);

            return Instrument::findOrFail($instrument->id);
        });

        $domains = array_column($this->analysis($instrument)['domains'], null, 'label');

        // Números: Q1 only, 15 earned × 0.6 over 3 × 10 × 0.6 → 9 / 18 = 50.0 %.
        $this->assertSame('50.0', $domains['Números']['mean_percent']);
        // Geometria: Q1 at 0.4 and Q2 at 1 → (15 × 0.4 + 30) / (3 × 10 × 0.4 + 30) = 36 / 42 = 85.7 %.
        $this->assertSame('85.7', $domains['Geometria']['mean_percent']);
    }

    #[Test]
    public function aggregate_rows_carry_a_stable_key(): void
    {
        $analysis = $this->analysis($this->scenario());

        foreach (['groups', 'domains', 'contents'] as $kind) {
            $keys = array_column($analysis[$kind], 'key');
            $this->assertCount(count($analysis[$kind]), array_unique($keys));
        }
    }

    #[Test]
    public function a_class_observer_sees_the_block_on_the_results_page(): void
    {
        $instrument = $this->scenario();
        $observer = User::factory()->create();
        $this->organization->members()->attach($observer, ['joined_at' => now()]);
        $this->asTenant(fn () => $instrument->schoolClass->teachers()->attach($observer, ['role' => 'observer']));

        $this->actingAs($observer)->withSession(['organization_id' => $this->organization->id])
            ->get("/instruments/{$instrument->ulid}/resultados")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('instruments/Results')
                ->where('item_analysis.covered', 7));
    }

    // ==================================================================== página

    #[Test]
    public function the_results_page_delivers_the_block_while_the_instrument_is_still_in_correction(): void
    {
        $instrument = $this->scenario();

        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}/resultados")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('instruments/Results')
                ->where('availability.official', false)
                ->where('item_analysis.covered', 7)
                ->has('item_analysis.questions', 4)
                ->where('item_analysis.questions.0.code', 'Q1')
                ->where('item_analysis.questions.0.mean_percent', '50.0')
                ->where('item_analysis.signals', []));
    }

    #[Test]
    public function the_results_page_of_a_concluded_instrument_delivers_the_block_too(): void
    {
        $instrument = $this->scenario(conclude: true);

        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}/resultados")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('availability.official', true)
                ->where('item_analysis.questions.0.assessed', 3));
    }

    #[Test]
    public function a_teacher_from_another_organization_gets_a_404_and_no_block(): void
    {
        $instrument = $this->scenario();
        $intruder = User::factory()->create();

        $this->actingAs($intruder)->get("/instruments/{$instrument->ulid}/resultados")->assertNotFound();
    }
}
