<?php

namespace Tests\Feature\DataImports;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentOrigin;
use App\Models\AuditEvent;
use App\Models\ClassificationScope;
use App\Models\DataImport;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\CaptureInterimAssessment;
use App\Services\Assessment\Moments\AssessmentMomentBasis;
use App\Services\Assessment\Moments\ConvertLegacyAssessmentRecords;
use App\Services\Audit\AuditLog;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\BuildsRectificationChainBackups;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * Backup v29 e o histórico anterior à consolidação (E08, conclusão): os momentos convertidos
 * viajam (origem nova, uma só pauta), um backup antigo (sem momentos) fica integrado no fim do
 * restauro e nada se duplica.
 *
 * A fonte tem Pautas e uma avaliação intercalar guardadas ANTES dos momentos. O relógio fixa-se
 * ANTES de qualquer dado.
 */
class ConvertLegacyAssessmentRecordsRestoreTest extends TestCase
{
    use BuildsRectificationChainBackups;
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->other = User::factory()->create(['email' => 'rui.pinto@lapis.test']);
    }

    private function org(User $user): Organization
    {
        return $user->personalOrganization();
    }

    /** Uma Pauta do período, uma acumulada e uma intercalar, todas anteriores aos momentos. */
    private function legacyWorld(): void
    {
        $this->inTenant($this->org($this->teacher), function (): void {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $period = $class->academicYear->periods()->where('sequence', 1)->firstOrFail();
            $date = Carbon::parse($period->starts_on->copy()->addDays(30)->toDateString());

            $sheets = app(CaptureEvaluationSheet::class);
            $sheets->capture($class, $period, ClassificationScope::Period, '1.º Semestre', $date, $this->teacher);
            $sheets->capture($class, $period, ClassificationScope::Accumulated, 'Só acumulada', $date, $this->teacher);
            app(CaptureInterimAssessment::class)->capture($class, $period, Carbon::parse('2026-11-15'), $this->teacher, ['name' => 'Intercalar de novembro']);
        });
    }

    private function convertSource(): void
    {
        app(ConvertLegacyAssessmentRecords::class)->convertOrganization($this->org($this->teacher));
    }

    /** @return array<string, mixed> */
    private function sourceJson(): array
    {
        return $this->backupJson($this->exportBackup($this->teacher, $this->org($this->teacher)));
    }

    private function restore(UploadedFile $file): DataImport
    {
        $import = $this->uploadInto($file, $this->other, $this->org($this->other));
        $this->confirmImport($import, $this->other, $this->org($this->other));

        return $import->refresh();
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function fileWith(callable $mutate): UploadedFile
    {
        return $this->rewriteBackup($this->exportBackup($this->teacher, $this->org($this->teacher)), $mutate);
    }

    /** @return array{moments: int, legacy: int, sheets: int, interims: int, kinds: list<string>, hashes: list<string>} */
    private function snapshotOf(User $user): array
    {
        return $this->inTenant($this->org($user), fn (): array => [
            'moments' => AssessmentMoment::query()->count(),
            'legacy' => AssessmentMoment::query()->where('origin', AssessmentMomentOrigin::LegacyConversion->value)->count(),
            'sheets' => EvaluationSheetExport::query()->count(),
            'interims' => InterimAssessment::query()->count(),
            'kinds' => AssessmentMoment::query()->orderBy('basis_hash')->get()->map(fn (AssessmentMoment $moment): string => $moment->kind->value)->all(),
            'hashes' => AssessmentMoment::query()->orderBy('basis_hash')->pluck('basis_hash')->all(),
        ]);
    }

    #[Test]
    public function the_backup_is_v29_and_carries_the_converted_moments_with_their_single_pauta(): void
    {
        $this->legacyWorld();
        $this->convertSource();

        $json = $this->sourceJson();

        $this->assertSame(37, $json['schema_version']);
        $this->assertSame(37, BackupSchemaCompatibility::CURRENT);
        $this->assertCount(3, $json['assessment_moments']);
        $this->assertSame(['legacy_conversion'], array_values(array_unique(array_column($json['assessment_moments'], 'origin'))));

        $oneSheet = collect($json['assessment_moments'])->filter(fn (array $row): bool => $row['interim_assessment_ulid'] === null);
        foreach ($oneSheet as $row) {
            $this->assertTrue(($row['period_sheet_ulid'] === null) !== ($row['accumulated_sheet_ulid'] === null), 'exatamente uma pauta');
        }
    }

    #[Test]
    public function converted_moments_round_trip_into_another_account_without_being_duplicated_by_the_final_conversion(): void
    {
        $this->legacyWorld();
        $this->convertSource();
        $origin = $this->snapshotOf($this->teacher);

        $import = $this->restore($this->fileWith(fn (array $json): array => $json));

        $restored = $this->snapshotOf($this->other);
        $this->assertSame(3, $import->summary['assessment_moments_created']);
        $this->assertSame($origin, $restored);
        $this->assertSame(3, $restored['legacy']);

        $this->inTenant($this->org($this->other), function (): void {
            foreach (AssessmentMoment::query()->get() as $moment) {
                $this->assertTrue($moment->isLegacy());
                $this->assertSame(CanonicalPayload::hash($moment->basis), $moment->basis_hash);
                $this->assertNull($moment->basis['profile']);
                // Nunca a quem importa.
                $this->assertNull($moment->confirmed_by);
            }
        });

        // E correr o comando por cima não cria nada.
        $this->assertSame(0, app(ConvertLegacyAssessmentRecords::class)->convertOrganization($this->org($this->other))['converted_total']);
        $this->assertSame($origin, $this->snapshotOf($this->other));
    }

    #[Test]
    public function an_old_backup_without_moments_is_integrated_at_the_end_of_the_restore(): void
    {
        $this->legacyWorld();
        $json = $this->sourceJson();

        // A fonte nunca foi convertida: o ficheiro traz as Pautas e a intercalar soltas.
        $this->assertSame([], $json['assessment_moments']);
        $this->assertCount(2, $json['evaluation_sheet_exports']);

        $file = $this->fileWith(function (array $json): array {
            $json['schema_version'] = 28;

            return $json;
        });
        $import = $this->restore($file);

        $this->assertSame(28, $import->source_schema_version);
        $restored = $this->snapshotOf($this->other);
        $this->assertSame(3, $restored['moments']);
        $this->assertSame(3, $restored['legacy']);
        $this->assertSame(2, $restored['sheets']);
        $this->assertSame(1, $restored['interims']);
        $this->assertSame(0, $this->snapshotOf($this->teacher)['moments'], 'a conta de origem não é tocada');

        $this->inTenant($this->org($this->other), function (): void {
            foreach (AssessmentMoment::query()->get() as $moment) {
                // A autoria é a original do registo (aqui, por resolver) e nunca a de quem importa.
                $this->assertNull($moment->confirmed_by);
            }
            $this->assertSame(
                ['custom', 'interim', 'period_final'],
                AssessmentMoment::query()->get()->map(fn (AssessmentMoment $moment): string => $moment->kind->value)->sort()->values()->all(),
            );
        });

        // Um evento por organização, sem causador, só com contagens.
        $events = AuditEvent::withoutGlobalScopes()->where('organization_id', $this->org($this->other)->id)->where('event', 'assessment_moments.legacy_converted')->get();
        $this->assertCount(1, $events);
        $this->assertNull($events[0]->causer_id);

        // Restaurar de novo o mesmo ficheiro não duplica nada.
        $before = $this->snapshotOf($this->other);
        $this->restore($file);
        $this->assertSame($before, $this->snapshotOf($this->other));
    }

    #[Test]
    public function a_failure_of_the_final_conversion_never_fails_the_restore(): void
    {
        $this->legacyWorld();
        $this->app->bind(ConvertLegacyAssessmentRecords::class, fn ($app) => new class($app->make(AssessmentMomentBasis::class), $app->make(CaptureEvaluationSheet::class), $app->make(AuditLog::class), $app->make(CurrentOrganization::class)) extends ConvertLegacyAssessmentRecords
        {
            public function convertOrganization(Organization $organization, ?string $classUlid = null, bool $dryRun = false): array
            {
                throw new RuntimeException('falha simulada');
            }
        });

        $import = $this->restore($this->fileWith(fn (array $json): array => $json));

        $this->assertSame('imported', $import->status->value);
        $this->assertSame(0, $this->snapshotOf($this->other)['moments']);
        $this->assertSame(2, $this->snapshotOf($this->other)['sheets']);
    }

    #[Test]
    public function a_converted_moment_with_two_pautas_or_a_pauta_in_the_wrong_reading_is_refused(): void
    {
        $this->legacyWorld();
        $this->convertSource();
        $json = $this->sourceJson();
        $sheets = collect($json['assessment_moments'])->filter(fn (array $row): bool => $row['interim_assessment_ulid'] === null)->values();
        $period = $sheets->firstWhere('accumulated_sheet_ulid', null);
        $accumulated = $sheets->firstWhere('period_sheet_ulid', null);

        // Duas pautas com a origem convertida.
        $twoSheets = $this->fileWith(function (array $json) use ($period, $accumulated): array {
            foreach ($json['assessment_moments'] as &$row) {
                if ($row['ulid'] === $period['ulid']) {
                    $row['accumulated_sheet_ulid'] = $accumulated['accumulated_sheet_ulid'];
                }
            }

            return $json;
        });
        $import = $this->restore($twoSheets);

        // O momento recusado leva consigo a sua pauta do período (só se restaura com ele); os outros dois entram.
        $this->assertSame(2, $import->summary['assessment_moments_created']);
        $restored = $this->snapshotOf($this->other);
        $this->assertSame(2, $restored['moments']);
        $this->assertSame(1, $restored['sheets']);
        $this->assertSame(0, $this->inTenant($this->org($this->other), fn (): int => AssessmentMoment::query()->whereNotNull('period_sheet_id')->count()));
    }

    #[Test]
    public function a_pauta_in_the_column_of_the_wrong_reading_is_refused_with_its_moment(): void
    {
        $this->legacyWorld();
        $this->convertSource();
        $json = $this->sourceJson();
        $period = collect($json['assessment_moments'])->first(fn (array $row): bool => $row['period_sheet_ulid'] !== null);
        $accumulated = collect($json['assessment_moments'])->first(fn (array $row): bool => $row['accumulated_sheet_ulid'] !== null);

        // As duas colunas trocadas: a pauta do período a constar como acumulada e vice-versa.
        $import = $this->restore($this->fileWith(function (array $json) use ($period, $accumulated): array {
            foreach ($json['assessment_moments'] as &$row) {
                if ($row['ulid'] === $period['ulid']) {
                    $row['accumulated_sheet_ulid'] = $row['period_sheet_ulid'];
                    $row['period_sheet_ulid'] = null;
                }
                if ($row['ulid'] === $accumulated['ulid']) {
                    $row['period_sheet_ulid'] = $row['accumulated_sheet_ulid'];
                    $row['accumulated_sheet_ulid'] = null;
                }
            }

            return $json;
        }));

        // Nenhum dos dois cabeçalhos errados entra (e as pautas só se restauram com o seu momento); o da intercalar sim.
        $this->assertSame(1, $import->summary['assessment_moments_created']);
        $this->assertSame(1, $this->snapshotOf($this->other)['moments']);
        $this->assertSame(0, $this->snapshotOf($this->other)['sheets']);
    }

    #[Test]
    public function a_converted_moment_that_claims_a_year_final_or_a_rectification_is_refused(): void
    {
        $this->legacyWorld();
        $this->convertSource();

        $import = $this->restore($this->fileWith(function (array $json): array {
            $json['assessment_moments'][0]['kind'] = AssessmentMomentKind::YearFinal->value;

            return $json;
        }));

        $this->assertSame(2, $import->summary['assessment_moments_created']);
        $this->assertNotContains('year_final', $this->snapshotOf($this->other)['kinds']);
    }
}
