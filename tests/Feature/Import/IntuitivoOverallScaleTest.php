<?php

namespace Tests\Feature\Import;

use App\Domain\Import\Correction\CanonicalCorrectionGrid;
use App\Domain\Import\Correction\CanonicalInstrument;
use App\Domain\Import\Correction\CanonicalStudent;
use App\Domain\Import\Correction\CorrectionGridSource;
use App\Domain\Import\Correction\ImportMapping;
use App\Domain\Import\Correction\IssueCode;
use App\Domain\Import\Correction\OverallSourceScale;
use App\Models\CorrectionImport;
use App\Models\CorrectionImportStatus;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Services\Import\Correction\ImportCorrectionGrid;
use App\Support\Import\CorrectionImportException;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Import\IntuitivoWorkbookBuilder;

/**
 * Intuitivo states each student's total in POINTS — «Total (Máximo: 50)» and 40
 * for a student who got 80 %. The global result is a percentage, so the
 * simple mode has to convert with the file's own maximum: reading the 40 as
 * 40 % recorded a different classification than the student had, without a
 * word, on every test not worth exactly 100 (lapis-31, D2).
 *
 * When the maximum is not known with confidence the import is refused with a
 * sentence, at the preview and again at the confirmation. Nothing about the
 * other two modes, Plickers or the generic spreadsheet changes; their own tests
 * hold them where they were.
 */
class IntuitivoOverallScaleTest extends CorrectionImportHttpTest
{
    /** @var array<string, int> */
    protected array $roll = [];

    protected int $domainId;

    protected string $workbook;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workbook = sys_get_temp_dir().'/lapis-intuitivo-escala-'.bin2hex(random_bytes(6)).'.xlsx';

        [$this->roll, $this->domainId] = app(CurrentOrganization::class)->runFor($this->organization, function (): array {
            $roll = [];
            $next = (int) Enrollment::where('class_id', $this->class->id)->max('class_number');

            foreach (['Ana Exemplo', 'Bruno Teste', 'Carla Fictícia'] as $index => $name) {
                $student = Student::factory()->recycle($this->organization)->create();

                StudentIdentity::create([
                    'student_id' => $student->getKey(),
                    'organization_id' => $this->organization->getKey(),
                    'display_name' => $name,
                ]);

                $roll[$name] = (int) Enrollment::factory()->recycle($this->organization)->create([
                    'class_id' => $this->class->id,
                    'student_id' => $student->getKey(),
                    'class_number' => $next + $index + 1,
                    'enrolled_on' => now()->subMonths(6)->toDateString(),
                ])->getKey();
            }

            return [$roll, (int) Domain::query()->firstOrFail()->getKey()];
        });
    }

    protected function tearDown(): void
    {
        @unlink($this->workbook);
        parent::tearDown();
    }

    /**
     * Two groups of two questions, each worth a quarter of the total. Ana gets
     * 80 %, Bruno 100 %, Carla 50 % — whatever the total is.
     */
    protected function workbook(float $total): IntuitivoWorkbookBuilder
    {
        $quarter = $total / 4;

        return IntuitivoWorkbookBuilder::make()
            ->group('GRUPO I', [$quarter, $quarter])
            ->group('GRUPO II', [$quarter, $quarter])
            ->student('Ana Exemplo', [$quarter, $quarter, $quarter * 0.6, $quarter * 0.6])
            ->student('Bruno Teste', [$quarter, $quarter, $quarter, $quarter])
            ->student('Carla Fictícia', [$quarter / 2, $quarter / 2, $quarter / 2, $quarter / 2]);
    }

    protected function uploadBuilt(IntuitivoWorkbookBuilder $builder): CorrectionImport
    {
        Storage::fake('local');
        $builder->writeTo($this->workbook);

        $this->actingAs($this->teacher)->post('/imports/correction', [
            'class_id' => $this->class->id,
            'source' => CorrectionGridSource::Intuitivo->value,
            'file' => new UploadedFile($this->workbook, 'Teste.xlsx', null, null, true),
        ])->assertRedirect();

        return app(CurrentOrganization::class)->runFor(
            $this->organization,
            fn () => CorrectionImport::latest('id')->firstOrFail(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function overallMapping(): array
    {
        $students = [];

        foreach (array_values($this->roll) as $index => $enrollmentId) {
            $students['student:'.($index + 3)] = $enrollmentId;
        }

        return [
            'mode' => ImportMapping::MODE_CREATE,
            'result_mode' => ImportMapping::RESULT_OVERALL,
            'students' => $students,
            'overall_domains' => [['domain_id' => $this->domainId, 'allocation_percent' => '100']],
            'instrument' => [
                'title' => 'Teste fictício',
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'applied_on' => now()->subDays(2)->toDateString(),
                'academic_period_id' => $this->period->id,
                'purpose' => 'summative',
                'counts_toward_classification' => true,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function preview(CorrectionImport $import): array
    {
        return $this->actingAs($this->teacher)
            ->get("/imports/correction/{$import->ulid}")
            ->viewData('page')['props']['preview'];
    }

    /**
     * @return array<string, string|null>
     */
    protected function recorded(): array
    {
        return app(CurrentOrganization::class)->runFor($this->organization, function (): array {
            $instrument = Instrument::firstOrFail();
            $marks = [];

            foreach ($this->roll as $name => $enrollmentId) {
                $score = StudentItemScore::where('instrument_id', $instrument->getKey())
                    ->where('enrollment_id', $enrollmentId)->first();
                $marks[$name] = $score?->points_earned === null ? null : (string) $score->points_earned;
            }

            return $marks;
        });
    }

    /**
     * @return array<string, array{0: float}>
     */
    public static function totals(): array
    {
        return ['20 pontos' => [20], '50 pontos' => [50], '100 pontos' => [100], '200 pontos' => [200]];
    }

    #[Test]
    #[DataProvider('totals')]
    public function the_global_result_is_the_students_share_of_the_files_own_total(float $total): void
    {
        $import = $this->uploadBuilt($this->workbook($total));

        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());

        $preview = $this->preview($import);
        $shown = array_column($preview['students'], 'lapis_percentage', 'enrollment_id');

        // What the teacher reads before confirming is what will be written.
        $this->assertTrue($preview['can_confirm']);
        $this->assertSame('80.0', $shown[$this->roll['Ana Exemplo']]);
        $this->assertSame('100.0', $shown[$this->roll['Bruno Teste']]);
        $this->assertSame('50.0', $shown[$this->roll['Carla Fictícia']]);

        // Converting is said, not discovered — and only when there is something to convert.
        $converted = array_values(array_filter($preview['issues'], fn (array $issue): bool => $issue['code'] === IssueCode::ConvertedSourceScale->value));
        $this->assertCount($total === 100.0 ? 0 : 1, $converted);

        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        // Before the fix: 20 → 16/20/10, 50 → 40/50/25, and 200 refused the whole
        // import with a 500 because 160 «exceeds» the item's 100.
        $this->assertSame([
            'Ana Exemplo' => '80.0000',
            'Bruno Teste' => '100.0000',
            'Carla Fictícia' => '50.0000',
        ], $this->recorded());
    }

    #[Test]
    public function a_total_of_two_hundred_with_low_marks_is_not_written_as_if_it_were_out_of_a_hundred(): void
    {
        // The silent case: nobody exceeds 100 points, so nothing refused the
        // import before, and 80/200 became 80 %.
        $builder = IntuitivoWorkbookBuilder::make()
            ->group('GRUPO I', [50, 50])
            ->group('GRUPO II', [50, 50])
            ->student('Ana Exemplo', [20, 20, 20, 20])     // 80 / 200 = 40 %
            ->student('Bruno Teste', [25, 25, 25, 25])     // 100 / 200 = 50 %
            ->student('Carla Fictícia', [10, 10, 5, 5]);   // 30 / 200 = 15 %

        $import = $this->uploadBuilt($builder);
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());
        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame([
            'Ana Exemplo' => '40.0000',
            'Bruno Teste' => '50.0000',
            'Carla Fictícia' => '15.0000',
        ], $this->recorded());
    }

    #[Test]
    public function a_total_that_does_not_divide_evenly_is_rounded_like_the_generic_spreadsheet(): void
    {
        $builder = IntuitivoWorkbookBuilder::make()
            ->group('GRUPO I', [10, 10, 10])
            ->student('Ana Exemplo', [10, 0, 0])     // 10 / 30
            ->student('Bruno Teste', [10, 10, 0])    // 20 / 30
            ->student('Carla Fictícia', [10, 10, 10]);

        $import = $this->uploadBuilt($builder);
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());
        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame([
            'Ana Exemplo' => '33.3333',
            'Bruno Teste' => '66.6667',
            'Carla Fictícia' => '100.0000',
        ], $this->recorded());
    }

    #[Test]
    public function a_file_whose_total_contradicts_its_cotacoes_is_refused_and_nothing_is_written(): void
    {
        // «Total (Máximo: 60)» over questions that add up to 50: 40 could be
        // 80 % or 66,7 %. Not guessed.
        $import = $this->uploadBuilt($this->workbook(50)->declaringMaximum(60));

        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());

        $preview = $this->preview($import);
        $this->assertFalse($preview['can_confirm']);
        $refusal = collect($preview['issues'])->firstWhere('code', IssueCode::UnknownSourceScale->value);
        $this->assertNotNull($refusal);
        $this->assertSame('error', $refusal['severity']);
        $this->assertStringContainsString('60', $refusal['message']);
        $this->assertStringContainsString('50', $refusal['message']);

        // The door agrees with the preview…
        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertForbidden();

        // …and the importer refuses on its own, even for an import some other
        // path marked ready.
        app(CurrentOrganization::class)->runFor($this->organization, function () use ($import): void {
            $import->fresh()->forceFill(['status' => CorrectionImportStatus::Ready])->save();

            try {
                app(ImportCorrectionGrid::class)->confirm($import->fresh(), $this->teacher);
                $this->fail('A ficha com o total contraditório não devia ser importada.');
            } catch (CorrectionImportException $exception) {
                $this->assertStringContainsString('Nada foi importado', $exception->getMessage());
            }
        });

        app(CurrentOrganization::class)->runFor($this->organization, function () use ($import): void {
            $this->assertSame(0, Instrument::count());
            $this->assertSame(0, StudentItemScore::count());
            $this->assertNotSame(CorrectionImportStatus::Imported, $import->fresh()->status);
        });
    }

    #[Test]
    public function points_out_of_a_maximum_nobody_stated_are_never_a_percentage(): void
    {
        // The Intuitivo reader refuses a question without «(Máximo: X)», so a
        // real export always declares its cotações. The rule is still stated
        // here, for a snapshot or a future reader that does not.
        $grid = new CanonicalCorrectionGrid(
            source: CorrectionGridSource::Intuitivo,
            instrument: new CanonicalInstrument,
            students: [new CanonicalStudent(sourceKey: 'student:3', sourceScore: '40')],
        );

        $scale = OverallSourceScale::of($grid);

        $this->assertFalse($scale->isKnown());
        $this->assertNull($scale->percentOf($grid->students[0]));
        $this->assertStringContainsString('Nada foi importado', (string) $scale->refusal());

        // A percentage source is read exactly as before.
        $plickers = new CanonicalCorrectionGrid(
            source: CorrectionGridSource::Plickers,
            instrument: new CanonicalInstrument,
            students: [new CanonicalStudent(sourceKey: 'student:1', sourceScore: '85%')],
        );

        $this->assertSame('85', OverallSourceScale::of($plickers)->percentOf($plickers->students[0]));
        $this->assertNull(OverallSourceScale::of($plickers)->refusal());
    }

    #[Test]
    public function the_same_file_by_questions_is_untouched_by_the_scale(): void
    {
        // A contradictory Total does not stop the modes that never read it.
        $import = $this->uploadBuilt($this->workbook(50)->declaringMaximum(60));

        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", [
            'mode' => ImportMapping::MODE_CREATE,
            'result_mode' => ImportMapping::RESULT_PER_QUESTION,
        ]);

        $preview = $this->preview($import);

        $this->assertNull(collect($preview['issues'])->firstWhere('code', IssueCode::UnknownSourceScale->value));
        $this->assertNull(collect($preview['issues'])->firstWhere('code', IssueCode::ConvertedSourceScale->value));
    }
}
