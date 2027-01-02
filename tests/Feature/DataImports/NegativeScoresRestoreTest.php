<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\InstrumentType;
use App\Models\ResultState;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\InstrumentPointsSummary;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * Uma nota negativa JÁ EXISTENTE numa questão que não é de desconto — gravada antes de a grelha a
 * recusar — é restaurada tal como estava: a regra nova vale para introduzir e alterar notas, não
 * para apagar história. O elemento concluído volta com todas as células e o resultado do aluno é o
 * mesmo. A pré-visualização assinala cada uma (elemento, questão e n.º do aluno), sem a recusar.
 *
 * Ida e volta REAL: exportar → apagar → restaurar.
 */
class NegativeScoresRestoreTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->teacher = User::factory()->create();
    }

    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    #[Test]
    public function a_historical_negative_mark_is_restored_as_it_was_with_a_warning_and_the_result_is_unchanged(): void
    {
        ['class' => $class, 'instrument' => $instrumentUlid] = $this->scenario();

        $before = $this->inTenant(fn (): array => $this->snapshot($instrumentUlid));
        $this->assertSame(['assessed', '-3.0000'], $before['cells']['Rui:Q1'], 'O cenário tem a nota antiga.');
        $this->assertNotNull($before['results']['Rui'], 'Há resultado a comparar.');

        $backup = $this->backupUpload();
        $this->deletePedagogicalData($class);
        $import = $this->uploadInto($backup);

        // A pré-visualização assinala-a, com o elemento, a questão e o número do aluno; não a recusa.
        $plan = $this->inTenant(fn (): array => app(BuildImportPlan::class)
            ->build($import->canonical_snapshot ?? [], $this->teacher->personalOrganization(), $this->teacher, []));
        $scoreRows = collect($plan['rows']['student_item_scores']);
        $this->assertSame(0, $scoreRows->where('classification', 'invalid')->count());
        $this->assertSame(
            ['Nota negativa fora de um desconto, restaurada como estava: «Ficha com desconto», questão Q1, aluno n.º 2.'],
            $scoreRows->pluck('warning')->filter()->values()->all(),
            'Só a nota da questão normal é assinalada; o desconto negativo não.',
        );

        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->teacher->personalOrganization()->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $after = $this->inTenant(fn (): array => $this->snapshot($instrumentUlid));
        $this->assertSame('completed', $after['status'], 'O elemento volta concluído.');
        $this->assertSame($before['cells'], $after['cells'], 'Todas as células voltam, a nota negativa incluída.');
        $this->assertSame($before['results'], $after['results'], 'O resultado de cada aluno é o original.');
    }

    /**
     * @return array{status: string, cells: array<string, array{0: string, 1: string}>, results: array<string, string|null>}
     */
    private function snapshot(string $instrumentUlid): array
    {
        $instrument = Instrument::where('ulid', $instrumentUlid)->with('items')->firstOrFail();
        $scores = StudentItemScore::query()->where('instrument_id', $instrument->id)->with(['item', 'enrollment.student.identity'])->get();
        $enrollments = Enrollment::query()->where('class_id', $instrument->class_id)->with('student.identity')->get();
        $summaries = app(InstrumentPointsSummary::class)->forInstrument($instrument, $enrollments, $scores);

        return [
            'status' => $instrument->status->value,
            'cells' => $scores->mapWithKeys(fn (StudentItemScore $score): array => [
                $score->enrollment->student->identity->display_name.':'.$score->item->code => [$score->result_state->value, (string) $score->points_earned],
            ])->sortKeys()->all(),
            'results' => $enrollments->mapWithKeys(fn (Enrollment $enrollment): array => [
                $enrollment->student->identity->display_name => $summaries[(int) $enrollment->id]['percent_exact'] ?? null,
            ])->sortKeys()->all(),
        ];
    }

    /**
     * @return array{class: SchoolClass, instrument: string}
     */
    private function scenario(): array
    {
        return $this->inTenant(function (): array {
            $organization = $this->teacher->personalOrganization();
            $year = AcademicYear::factory()->recycle($organization)->create([
                'label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31',
            ]);
            $period = AcademicPeriod::factory()->recycle($organization)->for($year)->create([
                'label' => '1.º Período', 'sequence' => 1, 'starts_on' => '2025-09-01', 'ends_on' => '2025-12-31',
            ]);
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Português']);
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º A desconto',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            $instrument = Instrument::factory()->recycle($organization)->create([
                'class_id' => $class->id, 'academic_period_id' => $period->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Ficha com desconto', 'applied_on' => '2025-10-15', 'status' => 'completed', 'total_points' => 10,
            ]);
            $q1 = InstrumentItem::factory()->recycle($organization)->create([
                'instrument_id' => $instrument->id, 'code' => 'Q1', 'sequence' => 1, 'points_possible' => 10,
            ]);
            $deduction = InstrumentItem::factory()->recycle($organization)->create([
                'instrument_id' => $instrument->id, 'code' => 'D', 'sequence' => 2, 'points_possible' => 0, 'is_bonus' => true,
            ]);

            $enrollments = [];

            foreach (['Ana', 'Rui'] as $number => $name) {
                $student = Student::factory()->recycle($organization)->create();
                StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => $name]);
                $enrollments[$name] = Enrollment::factory()->recycle($organization)->create([
                    'class_id' => $class->id, 'student_id' => $student->id, 'enrolled_on' => '2025-09-01', 'class_number' => $number + 1,
                ]);
            }

            $score = fn (InstrumentItem $item, string $name, float $points) => StudentItemScore::create([
                'instrument_id' => $instrument->id, 'instrument_item_id' => $item->id, 'enrollment_id' => $enrollments[$name]->id,
                'result_state' => ResultState::Assessed, 'points_earned' => $points,
                'assessed_at' => '2025-10-16 10:00:00', 'assessed_by' => $this->teacher->id,
            ]);

            $score($q1, 'Ana', 7);
            $score($deduction, 'Ana', -2);
            // Gravada antes de a grelha recusar negativas numa questão normal.
            $score($q1, 'Rui', -3);
            $score($deduction, 'Rui', 0);

            return [
                'class' => $class->fresh(),
                'instrument' => $instrument->ulid,
            ];
        });
    }

    private function backupUpload(): UploadedFile
    {
        $organization = $this->teacher->personalOrganization();
        $this->actingAs($this->teacher)->withSession(['organization_id' => $organization->id])
            ->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    private function uploadInto(UploadedFile $file): DataImport
    {
        $organization = $this->teacher->personalOrganization();

        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_history')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actingAs($this->teacher)->withSession(['organization_id' => $organization->id])
            ->post('/data-imports', ['file' => $file])
            ->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->where('requested_by', $this->teacher->id)
            ->latest('id')
            ->firstOrFail();
    }

    private function deletePedagogicalData(SchoolClass $class): void
    {
        $this->inTenant(function () use ($class): void {
            $enrollments = Enrollment::where('class_id', $class->id)->get();
            $studentIds = $enrollments->pluck('student_id');

            DB::table('student_item_scores')->whereIn('enrollment_id', $enrollments->pluck('id'))->delete();
            DB::table('enrollment_instrument_applicability')->whereIn('enrollment_id', $enrollments->pluck('id'))->delete();
            DB::table('item_domain_allocations')->delete();
            InstrumentItem::query()->delete();
            DB::table('instrument_groups')->delete();
            Instrument::where('class_id', $class->id)->forceDelete();

            $class->teachers()->detach();
            Enrollment::where('class_id', $class->id)->delete();
            StudentIdentity::whereIn('student_id', $studentIds)->delete();
            Student::whereIn('id', $studentIds)->delete();
            DB::table('classes')->where('id', $class->id)->delete();
        });
    }
}
