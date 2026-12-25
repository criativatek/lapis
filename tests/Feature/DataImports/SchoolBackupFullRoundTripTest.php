<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\Classification;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Organization;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\BuildResultsProgression;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use ReflectionProperty;
use ZipArchive;

/**
 * E5 — a escola (Linha A) ao longo do esquema 56, SEM Ensino Superior: um ficheiro no formato 54 (o da
 * main e da produção) restaura-se, a exportação passa a 56, e essa exportação restaura-se noutra conta
 * limpa sem uma única diferença (anos, períodos, perfis, turmas, relatórios e classificações escolares).
 * Só dados fictícios. Usa o cenário escolar completo do `PedagogicalRoundTripTest`.
 */
class SchoolBackupFullRoundTripTest extends PedagogicalRoundTripTest
{
    #[Test]
    public function a_54_school_backup_restores_exports_as_57_and_restores_again_without_any_difference(): void
    {
        $teacher = $this->owner();
        $source = $teacher->personalOrganization();
        $sourceClass = (new ReflectionMethod(PedagogicalRoundTripTest::class, 'scenario'))->invoke($this, 'complete', true);
        $sourceProgression = $this->progressionOf($source, $sourceClass);
        $sourceState = $this->stateOf($source);
        $this->assertNotEmpty($sourceState['classifications']);
        $this->assertNotEmpty($sourceState['reports']);

        // 1. Um ficheiro no formato 54, como o da produção.
        $file56 = $this->exportOf($teacher, $source);
        $this->assertSame(57, $this->jsonOf($file56)['schema_version']);
        $file54 = $this->asVersion54($file56);

        // 2. Restauro numa conta limpa B.
        $accountB = Organization::factory()->withMember($teacher)->create(['owner_id' => $teacher->id, 'name' => 'Destino B']);
        $import = $this->uploadInto54($file54, $accountB, $teacher);
        $this->assertSame(54, $import->source_schema_version);
        $this->confirmInto($import, $accountB, $teacher);
        $classB = $this->in($accountB, fn (): SchoolClass => SchoolClass::query()->firstOrFail());
        $this->assertSame($this->semantic($sourceProgression), $this->semantic($this->progressionOf($accountB, $classB)));
        $stateB = $this->stateOf($accountB);
        $this->assertSame($sourceState, $stateB);

        // 3. A exportação da conta B é do esquema 57, escolar, sem nada do Ensino Superior.
        $fileB = $this->exportOf($teacher, $accountB);
        $jsonB = $this->jsonOf($fileB);
        $this->assertSame(57, $jsonB['schema_version']);
        $this->assertSame([], $jsonB['higher_education_regimes']);
        $this->assertSame([], $jsonB['higher_education_score_events']);
        foreach ($jsonB['academic_years'] as $year) {
            $this->assertSame(['school', null, ''], [$year['education_level'], $year['institution_name'], $year['institution_key']]);
        }
        foreach ($jsonB['classes'] as $row) {
            $this->assertNotNull($row['academic_year_ulid']);
        }

        // 4. Restauro dessa exportação noutra conta limpa C: nenhuma diferença.
        $accountC = Organization::factory()->withMember($teacher)->create(['owner_id' => $teacher->id, 'name' => 'Destino C']);
        $importC = $this->uploadInto54($fileB, $accountC, $teacher);
        $this->assertSame(57, $importC->source_schema_version);
        $this->confirmInto($importC, $accountC, $teacher);
        $classC = $this->in($accountC, fn (): SchoolClass => SchoolClass::query()->firstOrFail());
        $this->assertSame($this->semantic($sourceProgression), $this->semantic($this->progressionOf($accountC, $classC)));
        $this->assertSame($sourceState, $this->stateOf($accountC));
        $this->assertSame($this->countsOf($source), $this->countsOf($accountC));
        $this->assertSame($this->countsOf($accountB), $this->countsOf($accountC));

        // A segunda restauração do mesmo ficheiro não acrescenta nada.
        $before = $this->countsOf($accountC);
        $again = $this->uploadInto54($fileB, $accountC, $teacher);
        $this->confirmOrNothingNew($again, $accountC, $teacher);
        $this->assertSame($before, $this->countsOf($accountC));
    }

    private function owner(): User
    {
        return (new ReflectionProperty(PedagogicalRoundTripTest::class, 'teacher'))->getValue($this);
    }

    private function in(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    /** @return array<string, mixed> */
    private function progressionOf(Organization $organization, SchoolClass $class): array
    {
        return $this->in($organization, fn (): array => app(BuildResultsProgression::class)->for($class->fresh()));
    }

    /** @param array<string, mixed> $progression */
    private function semantic(array $progression): array
    {
        return (new ReflectionMethod(PedagogicalRoundTripTest::class, 'semanticProgression'))->invoke($this, $progression);
    }

    /**
     * O que a escola guarda, sem identidade de base de dados: anos, períodos, perfis, turmas, relatórios e classificações.
     *
     * @return array<string, mixed>
     */
    private function stateOf(Organization $organization): array
    {
        return $this->in($organization, fn (): array => [
            'years' => AcademicYear::query()->orderBy('label')->get()->map(fn (AcademicYear $year): array => [
                $year->label, $year->starts_on->toDateString(), $year->ends_on->toDateString(), $year->status->value,
                $year->education_level->value, $year->institution_name, $year->institution_key,
            ])->all(),
            'periods' => AcademicPeriod::query()->orderBy('sequence')->get()->map(fn (AcademicPeriod $period): array => [$period->label, $period->sequence, $period->starts_on->toDateString(), $period->ends_on->toDateString()])->all(),
            'profiles' => AssessmentProfile::query()->orderBy('name')->pluck('name')->all(),
            'classes' => SchoolClass::query()->with('academicYear')->orderBy('label')->get()->map(fn (SchoolClass $class): array => [$class->label, $class->academicYear->label, $class->academicYear->education_level->value])->all(),
            'reports' => Report::query()->orderBy('document_hash')->pluck('document_hash')->all(),
            'classifications' => Classification::query()->get()->map(fn (Classification $classification): array => [
                (string) json_encode($classification->only(['status', 'scope', 'proposed_value', 'final_value', 'decided_value'])),
            ])->sort()->values()->all(),
        ]);
    }

    /** @return array<string, int> */
    private function countsOf(Organization $organization): array
    {
        $counts = [];

        foreach (['academic_years', 'academic_periods', 'assessment_profiles', 'assessment_profile_versions', 'classes', 'students', 'enrollments', 'instruments', 'classifications', 'reports', 'interim_assessments'] as $table) {
            $counts[$table] = DB::table($table)->where('organization_id', $organization->id)->count();
        }

        return $counts;
    }

    private function exportOf(User $teacher, Organization $organization): UploadedFile
    {
        $this->actingAs($teacher)->withSession(['organization_id' => $organization->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /** @return array<string, mixed> */
    private function jsonOf(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        /** @var array<string, mixed> $json */
        return $json;
    }

    /** Um ficheiro como o da main/produção o escreveria: o esquema 54, sem nada do que o 55 e o 56 acrescentaram. */
    private function asVersion54(UploadedFile $file): UploadedFile
    {
        $json = $this->jsonOf($file);
        $json['schema_version'] = 54;
        $higher = ['higher_education_regimes', 'higher_education_components', 'higher_education_component_scores', 'higher_education_improvements', 'higher_education_exam_attempts', 'higher_education_score_events'];

        foreach ($higher as $table) {
            $this->assertSame([], $json[$table] ?? [], 'A escola não leva nada do Ensino Superior.');
            unset($json[$table]);
        }

        $json['capabilities'] = array_values(array_diff($json['capabilities'], $higher));

        foreach ($json['academic_years'] as $index => $year) {
            unset($json['academic_years'][$index]['education_level'], $json['academic_years'][$index]['institution_name'], $json['academic_years'][$index]['institution_key']);
        }

        foreach (['classes', 'academic_periods', 'assessment_profiles', 'reports'] as $domain) {
            foreach ($json[$domain] ?? [] as $index => $row) {
                unset($json[$domain][$index]['academic_year_ulid']);
            }
        }

        $copy = tempnam(sys_get_temp_dir(), 'lapis-school-').'.zip';
        copy($file->getPathname(), $copy);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $zip->addFromString('backup-lapis.json', (string) json_encode($json));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function uploadInto54(UploadedFile $file, Organization $destination, User $user): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($destination, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($destination, 'pro');
        }

        $this->actingAs($user)->withSession(['organization_id' => $destination->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();
    }

    private function confirmInto(DataImport $import, Organization $destination, User $user): void
    {
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
    }

    private function confirmOrNothingNew(DataImport $import, Organization $destination, User $user): void
    {
        $plan = $this->in($destination, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $destination, $user, []));
        $this->assertFalse($plan['can_confirm'], 'Uma segunda restauração não tem nada de novo.');
    }
}
