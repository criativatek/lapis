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
use App\Models\InstrumentItem;
use App\Models\InstrumentStatus;
use App\Models\InstrumentType;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Services\Assessment\InstrumentBuilder;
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
        $this->assertStringContainsString('A ficha declara um total de 60 pontos, mas as cotações das perguntas somam 50', $refusal['message']);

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
    public function a_total_header_that_declares_no_maximum_is_refused_and_nothing_is_written(): void
    {
        // «Total» with no «(Máximo: X)». The cotações add up to 50, but they are
        // not taken for the maximum: a bonus question would make them wrong.
        $import = $this->uploadBuilt($this->workbook(50)->totalWithoutDeclaredMaximum());
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());

        $preview = $this->preview($import);
        $this->assertFalse($preview['can_confirm']);
        $refusal = collect($preview['issues'])->firstWhere('code', IssueCode::UnknownSourceScale->value);
        $this->assertNotNull($refusal);
        $this->assertStringContainsString('não declara o total máximo', $refusal['message']);

        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertForbidden();

        app(CurrentOrganization::class)->runFor($this->organization, function (): void {
            $this->assertSame(0, Instrument::count());
            $this->assertSame(0, StudentItemScore::count());
        });
    }

    #[Test]
    public function a_student_total_above_the_maximum_is_refused_with_a_sentence_not_a_500(): void
    {
        // Before: 110 % reached RecordScores, which refused it with an
        // exception the controller does not catch — a 500.
        $import = $this->uploadBuilt($this->workbook(50)->overridingTotalOf(0, 55));
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());

        $preview = $this->preview($import);
        $this->assertFalse($preview['can_confirm']);
        $refusal = collect($preview['issues'])->firstWhere('code', IssueCode::UnknownSourceScale->value);
        $this->assertNotNull($refusal);
        $this->assertStringContainsString('1 aluno tem um total acima do máximo da ficha (50 pontos)', $refusal['message']);

        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertForbidden();

        app(CurrentOrganization::class)->runFor($this->organization, function () use ($import): void {
            $import->fresh()->forceFill(['status' => CorrectionImportStatus::Ready])->save();

            try {
                app(ImportCorrectionGrid::class)->confirm($import->fresh(), $this->teacher);
                $this->fail('Um total acima do máximo não devia ser importado.');
            } catch (CorrectionImportException $exception) {
                $this->assertStringContainsString('acima do máximo', $exception->getMessage());
            }

            $this->assertSame(0, StudentItemScore::count());
        });
    }

    #[Test]
    public function on_an_existing_evaluation_the_destination_cotacao_decides(): void
    {
        $target = app(CurrentOrganization::class)->runFor($this->organization, fn (): Instrument => app(InstrumentBuilder::class)->create(
            $this->class,
            [
                'academic_period_id' => $this->period->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Ficha já existente',
                'applied_on' => now()->subDays(3)->toDateString(),
                'status' => InstrumentStatus::InCorrection->value,
                'counts_toward_classification' => true,
                'purpose' => 'formative',
                'total_points' => '20',
            ],
            [['code' => 'G', 'label' => 'Global', 'points_possible' => 20.0, 'group_index' => 0, 'domains' => []]],
        ));
        $itemId = app(CurrentOrganization::class)->runFor($this->organization, fn (): int => (int) InstrumentItem::where('instrument_id', $target->id)->firstOrFail()->id);

        $import = $this->uploadBuilt($this->workbook(50));
        $mapping = $this->overallMapping();
        $mapping['mode'] = ImportMapping::MODE_ASSOCIATE;
        $mapping['instrument_id'] = $target->id;
        $mapping['overall_item_id'] = $itemId;
        unset($mapping['instrument'], $mapping['overall_domains']);

        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $mapping);
        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        // 40/50 = 80 % of a 20-point item is 16; before the fix it was 8.
        app(CurrentOrganization::class)->runFor($this->organization, function () use ($target): void {
            $marks = [];

            foreach ($this->roll as $name => $enrollmentId) {
                $marks[$name] = (string) StudentItemScore::where('instrument_id', $target->id)->where('enrollment_id', $enrollmentId)->value('points_earned');
            }

            $this->assertSame(['Ana Exemplo' => '16.0000', 'Bruno Teste' => '20.0000', 'Carla Fictícia' => '10.0000'], $marks);
        });
    }

    #[Test]
    public function the_provenance_records_the_scale_in_the_simple_mode_and_nothing_changes_in_the_others(): void
    {
        $overall = $this->uploadBuilt($this->workbook(50));
        $this->actingAs($this->teacher)->patch("/imports/correction/{$overall->ulid}", $this->overallMapping());
        $this->actingAs($this->teacher)->post("/imports/correction/{$overall->ulid}/confirm")->assertRedirect();

        $snapshot = app(CurrentOrganization::class)->runFor($this->organization, fn () => $overall->fresh()->canonical_snapshot);
        $this->assertSame(['kind' => 'points', 'maximum' => '50'], $snapshot['overall_scale']);
        $ana = collect($snapshot['student_results'])->firstWhere('enrollment_id', $this->roll['Ana Exemplo']);
        $this->assertSame('40', $ana['source_score']);
        $this->assertSame('80.0000', $ana['source_percent']);

        // By questions: the file's own reading, exactly as before — even with a
        // contradictory Total, which this mode never reads.
        $detailed = $this->uploadBuilt($this->workbook(50)->declaringMaximum(60));
        $this->actingAs($this->teacher)->patch("/imports/correction/{$detailed->ulid}", ['mode' => ImportMapping::MODE_CREATE, 'result_mode' => ImportMapping::RESULT_PER_QUESTION]);
        $preview = $this->preview($detailed);
        $this->assertNull(collect($preview['issues'])->firstWhere('code', IssueCode::UnknownSourceScale->value));
        $this->assertNull(collect($preview['issues'])->firstWhere('code', IssueCode::ConvertedSourceScale->value));

        $mapping = $this->overallMapping();
        $mapping['result_mode'] = ImportMapping::RESULT_PER_QUESTION;
        unset($mapping['overall_domains']);
        foreach ($preview['items'] as $item) {
            $mapping['points'][$item['source_key']] = $item['points'];
            $mapping['domains'][$item['source_key']] = [['domain_id' => $this->domainId, 'allocation_percent' => '100']];
        }
        $this->actingAs($this->teacher)->patch("/imports/correction/{$detailed->ulid}", $mapping);
        $this->actingAs($this->teacher)->post("/imports/correction/{$detailed->ulid}/confirm")->assertRedirect();

        $snapshot = app(CurrentOrganization::class)->runFor($this->organization, fn () => $detailed->fresh()->canonical_snapshot);
        $this->assertNull($snapshot['overall_scale']);
        $ana = collect($snapshot['student_results'])->firstWhere('enrollment_id', $this->roll['Ana Exemplo']);
        $this->assertSame('40', $ana['source_percent'], 'Fora do modo global, a proveniência não muda.');
    }

    #[Test]
    public function a_file_without_a_total_column_says_it_carries_no_classification(): void
    {
        $import = $this->uploadBuilt($this->workbook(50)->withoutTotalColumn());
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());

        $preview = $this->preview($import);
        $messages = array_column($preview['issues'], 'message');

        $this->assertFalse($preview['can_confirm']);
        $this->assertNull(collect($preview['issues'])->firstWhere('code', IssueCode::UnknownSourceScale->value));
        $this->assertNotEmpty(array_filter($messages, fn (string $message): bool => str_contains($message, 'não traz uma classificação por aluno')));
    }

    #[Test]
    public function two_students_above_the_maximum_are_counted_in_the_plural(): void
    {
        $import = $this->uploadBuilt($this->workbook(50)->overridingTotalOf(0, 55)->overridingTotalOf(1, 51));
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());

        $refusal = collect($this->preview($import)['issues'])->firstWhere('code', IssueCode::UnknownSourceScale->value);
        $this->assertStringContainsString('2 alunos têm um total acima do máximo da ficha (50 pontos)', $refusal['message']);
    }

    #[Test]
    public function a_row_left_out_does_not_block_the_class_even_above_the_maximum(): void
    {
        // A fourth row — a test entry, say — with 60 out of 50. The teacher
        // leaves it out; the three students are imported.
        $import = $this->uploadBuilt($this->workbook(50)->student('Linha de teste', [20, 20, 10, 10]));
        $mapping = $this->overallMapping();
        $mapping['students']['student:6'] = null;
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $mapping);

        $preview = $this->preview($import);
        $this->assertTrue($preview['can_confirm']);
        $this->assertNull(collect($preview['issues'])->firstWhere('code', IssueCode::UnknownSourceScale->value));

        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();
        $this->assertSame(['Ana Exemplo' => '80.0000', 'Bruno Teste' => '100.0000', 'Carla Fictícia' => '50.0000'], $this->recorded());
    }

    #[Test]
    public function a_total_without_a_maximum_over_cotacoes_of_exactly_100_imports_unconverted(): void
    {
        // These files imported correctly before the fix and still do: points
        // out of 100 are the percentage.
        $import = $this->uploadBuilt($this->workbook(100)->totalWithoutDeclaredMaximum());
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());

        $preview = $this->preview($import);
        $this->assertTrue($preview['can_confirm']);
        $this->assertNull(collect($preview['issues'])->firstWhere('code', IssueCode::ConvertedSourceScale->value));

        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();
        $this->assertSame(['Ana Exemplo' => '80.0000', 'Bruno Teste' => '100.0000', 'Carla Fictícia' => '50.0000'], $this->recorded());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function totalHeaders(): array
    {
        return [
            'minúsculas' => ['Total (máximo: 50)'],
            'sem acento' => ['Total (Maximo: 50)'],
            'maiúsculas' => ['TOTAL (MÁXIMO: 50)'],
            'espaços' => ['Total ( Máximo :  50 )'],
            'vírgula decimal' => ['Total (Máximo: 50,00)'],
        ];
    }

    #[Test]
    #[DataProvider('totalHeaders')]
    public function the_declared_maximum_is_read_however_the_header_is_spelt(string $header): void
    {
        $import = $this->uploadBuilt($this->workbook(50)->totalHeaderReading($header));
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());
        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame('80.0000', $this->recorded()['Ana Exemplo']);
    }

    #[Test]
    public function the_one_cent_tolerance_is_exact_at_its_edge(): void
    {
        // Declared 50; cotações 25 + 25,01 = 50,01: within one cent, accepted.
        $edge = IntuitivoWorkbookBuilder::make()
            ->group('GRUPO I', [25, 25.01])
            ->declaringMaximum(50)
            ->student('Ana Exemplo', [20, 20])
            ->student('Bruno Teste', [25, 15])
            ->student('Carla Fictícia', [10, 15]);

        $import = $this->uploadBuilt($edge);
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());
        $this->assertTrue($this->preview($import)['can_confirm']);

        // 25 + 25,02 = 50,02: beyond it, refused.
        $beyond = IntuitivoWorkbookBuilder::make()
            ->group('GRUPO I', [25, 25.02])
            ->declaringMaximum(50)
            ->student('Ana Exemplo', [20, 20])
            ->student('Bruno Teste', [25, 15])
            ->student('Carla Fictícia', [10, 15]);

        $import = $this->uploadBuilt($beyond);
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());
        $refusal = collect($this->preview($import)['issues'])->firstWhere('code', IssueCode::UnknownSourceScale->value);
        $this->assertNotNull($refusal);
        $this->assertStringContainsString('somam 50,02', $refusal['message']);
    }

    #[Test]
    public function a_student_without_a_total_in_the_middle_of_the_file_gets_no_result_and_the_others_do(): void
    {
        // Bruno has a blank, so the Total column is empty for him alone.
        $builder = IntuitivoWorkbookBuilder::make()
            ->group('GRUPO I', [12.5, 12.5])
            ->group('GRUPO II', [12.5, 12.5])
            ->student('Ana Exemplo', [12.5, 12.5, 7.5, 7.5])
            ->student('Bruno Teste', [12.5, null, 12.5, 12.5])
            ->student('Carla Fictícia', [6.25, 6.25, 6.25, 6.25]);

        $import = $this->uploadBuilt($builder);
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $this->overallMapping());
        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame(['Ana Exemplo' => '80.0000', 'Bruno Teste' => null, 'Carla Fictícia' => '50.0000'], $this->recorded());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function maximumSpellings(): array
    {
        return ['minúsculas' => ['máximo'], 'sem acento' => ['Maximo'], 'maiúsculas' => ['MÁXIMO']];
    }

    #[Test]
    #[DataProvider('maximumSpellings')]
    public function by_questions_the_cotacoes_are_read_however_maximo_is_spelt(string $word): void
    {
        // The token is case- and accent-insensitive since the global-result fix,
        // and it is the same token the question and group headers use. Smoke
        // test: the detailed import is unchanged by it.
        $import = $this->uploadBuilt($this->workbook(50)->spellingMaximumAs($word));
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", ['mode' => ImportMapping::MODE_CREATE, 'result_mode' => ImportMapping::RESULT_PER_QUESTION]);

        $preview = $this->preview($import);
        $this->assertSame(['12.5', '12.5', '12.5', '12.5'], array_column($preview['items'], 'points'));

        $mapping = $this->overallMapping();
        $mapping['result_mode'] = ImportMapping::RESULT_PER_QUESTION;
        unset($mapping['overall_domains']);
        foreach ($preview['items'] as $item) {
            $mapping['points'][$item['source_key']] = $item['points'];
            $mapping['domains'][$item['source_key']] = [['domain_id' => $this->domainId, 'allocation_percent' => '100']];
        }
        $this->actingAs($this->teacher)->patch("/imports/correction/{$import->ulid}", $mapping);
        $this->actingAs($this->teacher)->post("/imports/correction/{$import->ulid}/confirm")->assertRedirect();

        app(CurrentOrganization::class)->runFor($this->organization, function (): void {
            $instrument = Instrument::firstOrFail();
            $this->assertEqualsWithDelta(50.0, (float) $instrument->items()->sum('points_possible'), 0.0001);
            $ana = StudentItemScore::where('instrument_id', $instrument->id)->where('enrollment_id', $this->roll['Ana Exemplo'])->sum('points_earned');
            $this->assertEqualsWithDelta(40.0, (float) $ana, 0.0001);
        });
    }

    #[Test]
    public function a_percentage_source_is_read_exactly_as_before(): void
    {
        $plickers = new CanonicalCorrectionGrid(
            source: CorrectionGridSource::Plickers,
            instrument: new CanonicalInstrument,
            students: [new CanonicalStudent(sourceKey: 'student:1', sourceScore: '85%')],
        );

        $scale = OverallSourceScale::of($plickers);

        $this->assertSame(OverallSourceScale::PERCENT, $scale->kind);
        $this->assertSame('85', $scale->percentOf($plickers->students[0]));
        $this->assertNull($scale->refusal());
        $this->assertFalse($scale->converts());
    }
}
