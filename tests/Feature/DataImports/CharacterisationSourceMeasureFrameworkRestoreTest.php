<?php

namespace Tests\Feature\DataImports;

use App\Actions\DataExports\GenerateDataExport;
use App\Models\DataImport;
use App\Models\EnrollmentCharacterisationSourceMeasure;
use App\Models\User;
use App\Services\Import\Backup\ValidateCompletenessRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsCompleteBackupScenario;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * A redação pela qual o código de uma medida de origem foi lido (`legal_framework_code`) viaja na cópia:
 * a mesma letra nomeia medidas diferentes conforme a redação, e sem ela o restauro perdia essa leitura.
 * O campo é aditivo e opcional (esquema 62).
 */
class CharacterisationSourceMeasureFrameworkRestoreTest extends TestCase
{
    use BuildsCompleteBackupScenario;
    use RefreshDatabase;
    use SubscribesOrganizations;

    #[Test]
    public function the_framework_a_source_measure_was_read_by_survives_export_and_restore(): void
    {
        Storage::fake('local');
        $teacher = $this->scenarioTeacher();
        $source = $teacher->personalOrganization();
        $this->buildCompleteScenario($teacher);

        $export = $this->inOrganization($source, function () use ($source, $teacher) {
            EnrollmentCharacterisationSourceMeasure::query()->sole()->forceFill(['legal_framework_code' => 'pt-inclusive-education-2018'])->save();

            return app(GenerateDataExport::class)->generate($source, $teacher);
        });
        $file = new UploadedFile(Storage::disk('local')->path((string) $export->disk_path), 'backup.zip', 'application/zip', null, true);

        $user = User::factory()->create();
        $destination = $user->personalOrganization();
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $this->confirmRestore(DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->sole(), $destination, $user);

        $this->assertSame(
            ['pt-inclusive-education-2018'],
            EnrollmentCharacterisationSourceMeasure::withoutGlobalScope('organization')->where('organization_id', $destination->id)->pluck('legal_framework_code')->all(),
        );
    }

    #[Test]
    public function the_field_is_optional_and_an_unknown_code_refuses_the_row(): void
    {
        $measure = ['ulid' => (string) Str::ulid(), 'original_code' => 'MU b)'];

        [$rows, $issues] = $this->validateMeasure($measure);
        $this->assertSame([], $issues);
        $this->assertNull($rows[0]['source_measures'][0]['legal_framework_code']);

        [$rows, $issues] = $this->validateMeasure($measure + ['legal_framework_code' => 'pt-inclusive-education-2027']);
        $this->assertSame('pt-inclusive-education-2027', $rows[0]['source_measures'][0]['legal_framework_code']);

        [$rows, $issues] = $this->validateMeasure($measure + ['legal_framework_code' => 'outra-redacao']);
        $this->assertSame([], $rows);
        $this->assertNotSame([], $issues);
    }

    /**
     * @param  array<string, mixed>  $measure
     * @return array{0: list<array<string, mixed>>, 1: array<mixed>}
     */
    private function validateMeasure(array $measure): array
    {
        $issues = [];
        $validated = app(ValidateCompletenessRows::class)->validate(['enrollment_characterisations' => [[
            'ulid' => (string) Str::ulid(), 'enrollment_ulid' => (string) Str::ulid(), 'source_measures' => [$measure],
        ]]], $issues);

        return [$validated['enrollment_characterisations'] ?? [], $issues];
    }
}
