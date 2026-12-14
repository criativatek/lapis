<?php

namespace Tests\Feature\Accompaniment;

use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\StudentGoal;
use App\Models\SupportMeasureCode;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use App\Support\Interventions\CurricularAdaptationContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Esquema v50 (EE06, parte 1): o conteúdo de uma adaptação curricular — numa medida da turma e
 * numa do acompanhamento — e as medidas que servem um objetivo viajam na exportação pessoal e
 * voltam no restauro. Um ficheiro v49 restaura como antes. Exportação e importação REAIS.
 */
class CurricularAdaptationPortabilityTest extends TestCase
{
    use BuildsAccompanimentFixtures, BuildsGoalFixtures, RefreshDatabase;

    private const FIELDS = ['curricular_changes' => 'ADAPTA-QUE-VIAJA', 'curricular_expectations' => 'ESPERA-QUE-VIAJA', 'curricular_assessment' => 'AVALIA-QUE-VIAJA'];

    private User $owner;

    private Organization $personal;

    private Intervention $ofClass;

    private Intervention $anchored;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $class = $this->makeClass($this->personal, '7.º A', [$this->owner->id => 'owner']);
        $student = $this->enrolled($this->personal, $class, 'A. B.', number: 1);
        $accompaniment = $this->accompany($this->personal, $student, $this->owner, $this->owner);

        $this->ofClass = $this->measureFor($this->personal, $class, $student, $this->owner, self::FIELDS + [
            'intervention_type' => InterventionType::NonSignificantCurricularAdaptation,
            'support_measure_code' => SupportMeasureCode::NonSignificantCurricularAdaptation,
            'title' => 'Medida da turma',
        ]);
        $this->anchored = $this->inTenant($this->personal, function () use ($accompaniment): Intervention {
            $measure = new Intervention;
            $measure->forceFill(self::FIELDS + [
                'student_id' => $accompaniment->student_id, 'accompaniment_id' => $accompaniment->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::SignificantCurricularAdaptation, 'title' => 'Medida do acompanhamento',
                'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20', 'available_for_reports' => false, 'created_by' => $this->owner->id,
            ])->save();

            return $measure;
        });
        $goal = $this->goalOn($this->personal, $accompaniment);
        $this->inTenant($this->personal, fn () => $goal->measures()->attach([$this->ofClass->id, $this->anchored->id]));
    }

    private function backupUpload(): UploadedFile
    {
        $this->actAs($this->owner, $this->personal)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->owner->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /** @return array<string, mixed> */
    private function backupJson(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        return $json;
    }

    /**
     * Restaura o ficheiro numa conta pessoal nova, como se fosse a mesma pessoa.
     *
     * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $also
     */
    private function restoreElsewhere(UploadedFile $file, ?callable $also = null): Organization
    {
        $actor = User::factory()->create(['email' => 'destino-ee06@example.test']);
        $destination = $actor->personalOrganization();
        $this->grantAccompaniment($destination);

        if (! app(Entitlements::class)->allowsFor($destination, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($destination, 'pro');
        }

        $json = $this->backupJson($file);

        foreach ($json['accompaniments'] as $index => $row) {
            $json['accompaniments'][$index]['professional_email'] = $actor->email;
        }

        foreach ($json['student_goals'] as $index => $row) {
            $json['student_goals'][$index]['author_email'] = $actor->email;
        }

        $copy = tempnam(sys_get_temp_dir(), 'lapis-ee06-').'.zip';
        copy($file->getPathname(), $copy);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $zip->addFromString('backup-lapis.json', (string) json_encode($also === null ? $json : $also($json)));
        $zip->close();

        $this->actAs($actor, $destination)->post('/data-imports', ['file' => new UploadedFile($copy, 'backup.zip', 'application/zip', null, true)])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();
        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        return $destination;
    }

    #[Test]
    public function the_export_carries_the_block_and_the_links(): void
    {
        $backup = $this->backupJson($this->backupUpload());

        $this->assertGreaterThanOrEqual(50, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(BackupSchemaCompatibility::CURRENT, $backup['schema_version']);

        foreach (self::FIELDS as $field => $text) {
            $this->assertSame($text, $backup['interventions'][0][$field]);
            $this->assertSame($text, $backup['accompaniments'][0]['measures'][0][$field]);
        }

        $this->assertEqualsCanonicalizing([$this->ofClass->ulid, $this->anchored->ulid], $backup['student_goals'][0]['measure_ulids']);
    }

    #[Test]
    public function the_restore_brings_both_measures_back_encrypted_and_linked_to_the_goal(): void
    {
        $destination = $this->restoreElsewhere($this->backupUpload());

        $this->inTenant($destination, function (): void {
            $measures = Intervention::query()->with('supportMeasures')->get();
            $this->assertCount(2, $measures);

            foreach ($measures as $measure) {
                $this->assertSame('AVALIA-QUE-VIAJA', CurricularAdaptationContent::assessmentFor($measure));
                $this->assertStringNotContainsString('QUE-VIAJA', (string) $measure->getRawOriginal('curricular_changes'));
            }

            $this->assertEqualsCanonicalizing($measures->modelKeys(), StudentGoal::query()->sole()->measures()->pluck('interventions.id')->all());
        });
    }

    #[Test]
    public function an_older_file_restores_as_before_and_a_malformed_element_falls_on_its_own(): void
    {
        $file = $this->backupUpload();
        $older = $this->restoreElsewhere($file, function (array $json): array {
            $json['schema_version'] = 49;
            unset($json['student_goals'][0]['measure_ulids']);
            foreach (array_keys(self::FIELDS) as $field) {
                unset($json['interventions'][0][$field], $json['accompaniments'][0]['measures'][0][$field]);
            }
            $json['interventions'][0]['curricular_changes'] = ['não é texto'];
            $json['accompaniments'][0]['measures'][0]['curricular_changes'] = str_repeat('a', 1001);

            return $json;
        });

        $this->inTenant($older, function (): void {
            $this->assertSame(2, Intervention::query()->whereNull('curricular_changes')->count());
            $this->assertSame(1, StudentGoal::query()->count());
            $this->assertSame(0, DB::table('intervention_student_goals')->whereIn('student_goal_id', StudentGoal::query()->pluck('id'))->count());
        });
    }
}
