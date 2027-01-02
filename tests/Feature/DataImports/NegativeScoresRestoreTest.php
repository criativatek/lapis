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
use ZipArchive;

/**
 * Uma nota negativa numa cópia de segurança só se repõe num item de desconto (bónus com cotação 0).
 * Numa questão normal a célula fica de fora do restauro, com o motivo no plano; o resto da cópia
 * entra. É a mesma regra da grelha (RecordScores), que o restauro simples não atravessa.
 *
 * Ida e volta REAL: exportar → (adulterar o JSON) → apagar → restaurar.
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
    public function a_negative_mark_on_an_ordinary_question_is_left_out_and_the_deduction_is_restored(): void
    {
        ['class' => $class, 'instrument' => $instrumentUlid, 'forged' => [$itemUlid, $enrollmentUlid]] = $this->scenario();

        $mutated = $this->rewriteBackup($this->backupUpload(), function (array $json) use ($itemUlid, $enrollmentUlid): array {
            $json['student_item_scores'] = array_map(function (array $row) use ($itemUlid, $enrollmentUlid): array {
                if ($row['item_ulid'] === $itemUlid && $row['enrollment_ulid'] === $enrollmentUlid) {
                    $row['points_earned'] = '-3.0000';
                }

                return $row;
            }, array_values($json['student_item_scores']));

            return $json;
        });

        $this->deletePedagogicalData($class);

        $import = $this->uploadInto($mutated);

        // A pré-visualização diz porque é que a célula fica de fora.
        $plan = $this->inTenant(fn (): array => app(BuildImportPlan::class)
            ->build($import->canonical_snapshot ?? [], $this->teacher->personalOrganization(), $this->teacher, []));
        $refused = collect($plan['rows']['student_item_scores'])->where('classification', 'invalid')->values();
        $this->assertCount(1, $refused);
        $this->assertSame('Este registo de avaliação tem uma nota negativa numa questão que não é de desconto e não foi restaurado.', $refused[0]['reason']);

        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->teacher->personalOrganization()->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->inTenant(function () use ($instrumentUlid): void {
            $instrument = Instrument::where('ulid', $instrumentUlid)->firstOrFail();
            $cells = StudentItemScore::query()->where('instrument_id', $instrument->id)->with(['item', 'enrollment.student.identity'])->get()
                ->mapWithKeys(fn (StudentItemScore $score): array => [
                    $score->enrollment->student->identity->display_name.':'.$score->item->code => [$score->result_state->value, (string) $score->points_earned],
                ])->all();

            $this->assertArrayNotHasKey('Rui:Q1', $cells, 'A nota negativa numa questão normal não entra.');
            $this->assertSame([ResultState::Assessed->value, '7.0000'], $cells['Ana:Q1']);
            $this->assertSame([ResultState::Assessed->value, '-2.0000'], $cells['Ana:D'], 'O desconto continua a repor-se negativo.');
            $this->assertSame([ResultState::Assessed->value, '0.0000'], $cells['Rui:D']);
        });
    }

    /**
     * @return array{class: SchoolClass, instrument: string, forged: array{0: string, 1: string}}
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
                'title' => 'Ficha com desconto', 'applied_on' => '2025-10-15', 'status' => 'in_correction', 'total_points' => 10,
            ]);
            $q1 = InstrumentItem::factory()->recycle($organization)->create([
                'instrument_id' => $instrument->id, 'code' => 'Q1', 'sequence' => 1, 'points_possible' => 10,
            ]);
            $deduction = InstrumentItem::factory()->recycle($organization)->create([
                'instrument_id' => $instrument->id, 'code' => 'D', 'sequence' => 2, 'points_possible' => 0, 'is_bonus' => true,
            ]);

            $enrollments = [];

            foreach (['Ana', 'Rui'] as $name) {
                $student = Student::factory()->recycle($organization)->create();
                StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => $name]);
                $enrollments[$name] = Enrollment::factory()->recycle($organization)->create([
                    'class_id' => $class->id, 'student_id' => $student->id, 'enrolled_on' => '2025-09-01',
                ]);
            }

            $score = fn (InstrumentItem $item, string $name, float $points) => StudentItemScore::create([
                'instrument_id' => $instrument->id, 'instrument_item_id' => $item->id, 'enrollment_id' => $enrollments[$name]->id,
                'result_state' => ResultState::Assessed, 'points_earned' => $points,
                'assessed_at' => '2025-10-16 10:00:00', 'assessed_by' => $this->teacher->id,
            ]);

            $score($q1, 'Ana', 7);
            $score($deduction, 'Ana', -2);
            $score($q1, 'Rui', 5);
            $score($deduction, 'Rui', 0);

            return [
                'class' => $class->fresh(),
                'instrument' => $instrument->ulid,
                'forged' => [$q1->ulid, $enrollments['Rui']->ulid],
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

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function rewriteBackup(UploadedFile $file, callable $mutate): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-negative-backup-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = $mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true));
        $zip->addFromString('backup-lapis.json', (string) json_encode($json));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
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
