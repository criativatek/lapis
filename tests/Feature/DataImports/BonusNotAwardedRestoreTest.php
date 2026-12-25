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
use App\Services\Assessment\CompleteCorrection;
use App\Services\Assessment\InstrumentCompleteness;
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
 * «Sem bónus atribuído» numa cópia de segurança (conclusão assistida, 23/12/2026).
 *
 * Uma cópia legítima repõe a marca tal como estava: senão os zeros automáticos restaurados passariam a
 * parecer escritos pelo professor e a reabertura deixava de os devolver vazios. O restauro só a aceita numa
 * célula coerente — avaliada, 0 pontos, item de bónus; noutra célula a marca cai e fica dito no plano.
 *
 * Ida e volta REAL: exportar → (adulterar o JSON) → apagar → restaurar → reabrir.
 */
class BonusNotAwardedRestoreTest extends TestCase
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
    public function a_legitimate_backup_restores_the_marker_and_reopening_empties_only_the_marked_cells(): void
    {
        ['class' => $class, 'instrument' => $instrumentUlid, 'forged_q1' => $forgedQ1, 'forged_bonus' => $forgedBonus] = $this->scenario();

        $backup = $this->backupUpload();

        // Duas marcas forjadas no ficheiro: numa questão obrigatória com 0 e num bónus com 1 ponto.
        $mutated = $this->rewriteBackup($backup, function (array $json) use ($forgedQ1, $forgedBonus): array {
            $scores = $json['student_item_scores'];
            $this->assertIsArray($scores);

            $json['student_item_scores'] = array_map(function (array $row) use ($forgedQ1, $forgedBonus): array {
                foreach ([$forgedQ1, $forgedBonus] as [$itemUlid, $enrollmentUlid]) {
                    if ($row['item_ulid'] === $itemUlid && $row['enrollment_ulid'] === $enrollmentUlid) {
                        $row['state_reason'] = InstrumentCompleteness::BONUS_NOT_AWARDED;
                    }
                }

                return $row;
            }, array_values($scores));

            return $json;
        });

        $this->deletePedagogicalData($class);

        $import = $this->uploadInto($mutated);
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->teacher->personalOrganization()->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(
            2,
            DataImport::withoutGlobalScope('organization')->findOrFail($import->id)->summary['bonus_markers_not_restored'] ?? null,
            'As duas marcas recusadas ficam registadas no resumo do restauro.',
        );

        $this->inTenant(function () use ($instrumentUlid): void {
            $instrument = Instrument::where('ulid', $instrumentUlid)->firstOrFail();
            $cells = $this->cells($instrument);

            $this->assertSame([ResultState::Assessed->value, '0.0000', InstrumentCompleteness::BONUS_NOT_AWARDED], $cells['Ana:B'], 'O zero automático volta marcado.');
            $this->assertSame([ResultState::Assessed->value, '0.0000', null], $cells['Rui:B'], 'O zero do professor continua sem marca.');
            $this->assertSame([ResultState::Assessed->value, '0.0000', null], $cells['Rui:Q1'], 'Marca forjada numa questão obrigatória: cai.');
            $this->assertSame([ResultState::Assessed->value, '1.0000', null], $cells['Eva:B'], 'Marca forjada num bónus com pontos: cai.');

            app(CompleteCorrection::class)->reopen($instrument, $this->teacher);
            $after = $this->cells($instrument->fresh());

            // «Por avaliar» é a ausência de linha (ou uma linha pendente): a célula volta vazia.
            $this->assertContains($after['Ana:B'] ?? null, [null, [ResultState::Pending->value, null, null]], 'Reabrir devolve vazia a célula marcada.');
            unset($cells['Ana:B'], $after['Ana:B']);
            $this->assertSame($cells, $after, 'Nada mais muda ao reabrir.');
        });
    }

    /**
     * @return array<string, array{0: string, 1: string|null, 2: string|null}>
     */
    private function cells(Instrument $instrument): array
    {
        return StudentItemScore::query()->where('instrument_id', $instrument->id)->with(['item', 'enrollment.student.identity'])->get()
            ->mapWithKeys(fn (StudentItemScore $score): array => [
                $score->enrollment->student->identity->display_name.':'.$score->item->code => [
                    $score->result_state->value,
                    $score->points_earned === null ? null : number_format((float) $score->points_earned, 4, '.', ''),
                    $score->state_reason,
                ],
            ])->all();
    }

    /**
     * @return array{class: SchoolClass, instrument: string, forged_q1: array{0: string, 1: string}, forged_bonus: array{0: string, 1: string}}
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
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º A bónus',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            $instrument = Instrument::factory()->recycle($organization)->create([
                'class_id' => $class->id, 'academic_period_id' => $period->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Ficha com bónus', 'applied_on' => '2025-10-15', 'status' => 'completed', 'total_points' => 10,
            ]);
            $q1 = InstrumentItem::factory()->recycle($organization)->create([
                'instrument_id' => $instrument->id, 'code' => 'Q1', 'sequence' => 1, 'points_possible' => 10,
            ]);
            $bonus = InstrumentItem::factory()->recycle($organization)->create([
                'instrument_id' => $instrument->id, 'code' => 'B', 'sequence' => 2, 'points_possible' => 2, 'is_bonus' => true,
            ]);

            $enrollments = [];

            foreach (['Ana', 'Rui', 'Eva'] as $name) {
                $student = Student::factory()->recycle($organization)->create();
                StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => $name]);
                $enrollments[$name] = Enrollment::factory()->recycle($organization)->create([
                    'class_id' => $class->id, 'student_id' => $student->id, 'enrolled_on' => '2025-09-01',
                ]);
            }

            $score = fn (InstrumentItem $item, string $name, float $points, ?string $reason = null) => StudentItemScore::create([
                'instrument_id' => $instrument->id, 'instrument_item_id' => $item->id, 'enrollment_id' => $enrollments[$name]->id,
                'result_state' => ResultState::Assessed, 'points_earned' => $points, 'state_reason' => $reason,
                'assessed_at' => '2025-10-16 10:00:00', 'assessed_by' => $this->teacher->id,
            ]);

            $score($q1, 'Ana', 7);
            $score($bonus, 'Ana', 0, InstrumentCompleteness::BONUS_NOT_AWARDED);
            $score($q1, 'Rui', 0);
            $score($bonus, 'Rui', 0);
            $score($q1, 'Eva', 9);
            $score($bonus, 'Eva', 1);

            return [
                'class' => $class->fresh(),
                'instrument' => $instrument->ulid,
                'forged_q1' => [$q1->ulid, $enrollments['Rui']->ulid],
                'forged_bonus' => [$bonus->ulid, $enrollments['Eva']->ulid],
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
        $copy = tempnam(sys_get_temp_dir(), 'lapis-bonus-marker-backup-').'.zip';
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

        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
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
