<?php

namespace Tests\Feature\DataImports;

use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionAdequacy;
use App\Models\InterventionDecision;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionEffectiveness;
use App\Models\InterventionImplementation;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * Schema v31 (D11): a revisão de uma medida leva implementação, adequação e
 * decisão — e o fim previsto da medida — no backup e restaura-os; um backup
 * anterior (sem os campos) restaura como antes, com tudo em branco («não
 * avaliada»), nunca com um valor inventado.
 */
class InterventionReviewDecisionPortabilityTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function scenario(): void
    {
        $this->inTenant(function (): void {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $enrollment = Enrollment::where('class_id', $class->id)->orderBy('class_number')->firstOrFail();

            $intervention = Intervention::create([
                'class_id' => $class->id,
                'enrollment_id' => $enrollment->id,
                'target_type' => InterventionTargetType::Student,
                'intervention_type' => InterventionType::TutorialSupport,
                'domain_relation' => InterventionDomainRelation::None,
                'title' => 'Apoio tutorial',
                'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress,
                'started_on' => '2026-10-01',
                'expected_end_on' => '2026-12-18',
                'created_by' => $this->teacher->id,
            ]);
            $intervention->participants()->attach($enrollment->id);

            // Uma revisão antiga (só o que sempre existiu) e uma nova, completa.
            InterventionReview::create([
                'intervention_id' => $intervention->id,
                'reviewed_on' => '2026-10-20',
                'effectiveness' => InterventionEffectiveness::NeedsReformulation,
                'notes' => 'Revisão antiga.',
                'reviewed_by' => $this->teacher->id,
            ]);
            InterventionReview::create([
                'intervention_id' => $intervention->id,
                'reviewed_on' => '2026-11-20',
                'effectiveness' => InterventionEffectiveness::PartiallyEffective,
                'implementation' => InterventionImplementation::Partially,
                'adequacy' => InterventionAdequacy::PartlyAdequate,
                'decision' => InterventionDecision::Reformulate,
                'notes' => 'Reformular o horário.',
                'reviewed_by' => $this->teacher->id,
            ]);
        });
    }

    private function backupUpload(): UploadedFile
    {
        $organization = $this->teacher->personalOrganization();
        $this->actingAs($this->teacher)->withSession(['organization_id' => $organization->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /** @return array<string, mixed> */
    private function backupJson(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        /** @var array<string, mixed> $json */
        return $json;
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $mutate */
    private function rewrite(UploadedFile $file, callable $mutate): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-review-decision-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = $mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true));
        $zip->addFromString('backup-lapis.json', (string) json_encode($json));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function deleteMeasures(): void
    {
        $this->inTenant(function (): void {
            InterventionReview::query()->delete();
            DB::table('intervention_enrollment')->delete();
            Intervention::query()->forceDelete();
        });
    }

    private function restore(UploadedFile $file): void
    {
        $organization = $this->teacher->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'pro');

        $this->actingAs($this->teacher)->withSession(['organization_id' => $organization->id])
            ->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();

        $this->actingAs($this->teacher)->withSession(['organization_id' => $organization->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
    }

    /** @return list<InterventionReview> */
    private function reviews(): array
    {
        return $this->inTenant(fn (): array => InterventionReview::query()->orderBy('reviewed_on')->get()->all());
    }

    #[Test]
    public function the_backup_carries_the_three_elements_and_the_end_of_validity_and_a_restore_brings_them_back(): void
    {
        $this->scenario();
        $file = $this->backupUpload();
        $json = $this->backupJson($file);

        $this->assertSame(BackupSchemaCompatibility::CURRENT, $json['schema_version']);
        $this->assertSame('2026-12-18', $json['interventions'][0]['expected_end_on']);

        $rows = collect($json['intervention_reviews'])->sortBy('reviewed_on')->values();
        $this->assertNull($rows[0]['implementation']);
        $this->assertNull($rows[0]['decision']);
        $this->assertSame('partially', $rows[1]['implementation']);
        $this->assertSame('partly_adequate', $rows[1]['adequacy']);
        $this->assertSame('reformulate', $rows[1]['decision']);

        $this->deleteMeasures();
        $this->restore($file);

        [$old, $new] = $this->reviews();
        $this->assertSame(InterventionEffectiveness::NeedsReformulation, $old->effectiveness, 'o valor legado não é reescrito');
        $this->assertNull($old->implementation);
        $this->assertNull($old->adequacy);
        $this->assertNull($old->decision);
        $this->assertSame(InterventionImplementation::Partially, $new->implementation);
        $this->assertSame(InterventionAdequacy::PartlyAdequate, $new->adequacy);
        $this->assertSame(InterventionDecision::Reformulate, $new->decision);
        $this->assertSame('Reformular o horário.', $new->notes);

        $intervention = $this->inTenant(fn (): Intervention => Intervention::query()->firstOrFail());
        $this->assertSame('2026-12-18', $intervention->expected_end_on->toDateString());
    }

    #[Test]
    public function a_v31_backup_from_before_the_elements_existed_restores_them_blank(): void
    {
        $this->scenario();
        $legacy = $this->rewrite($this->backupUpload(), function (array $json): array {
            $json['schema_version'] = 31;
            $json['intervention_reviews'] = array_map(function (array $row): array {
                unset($row['implementation'], $row['adequacy'], $row['decision']);

                return $row;
            }, $json['intervention_reviews']);

            return $json;
        });

        $this->deleteMeasures();
        $this->restore($legacy);

        foreach ($this->reviews() as $review) {
            $this->assertNull($review->implementation);
            $this->assertNull($review->adequacy);
            $this->assertNull($review->decision);
        }
        $this->assertCount(2, $this->reviews());
    }

    #[Test]
    public function a_value_outside_the_closed_lists_is_dropped_never_guessed(): void
    {
        $this->scenario();
        $tampered = $this->rewrite($this->backupUpload(), function (array $json): array {
            $json['intervention_reviews'] = array_map(function (array $row): array {
                $row['decision'] = 'apagar_tudo';
                $row['implementation'] = 'perfeita';

                return $row;
            }, $json['intervention_reviews']);

            return $json;
        });

        $this->deleteMeasures();
        $this->restore($tampered);

        foreach ($this->reviews() as $review) {
            $this->assertNull($review->decision);
            $this->assertNull($review->implementation);
        }
    }

    #[Test]
    public function restoring_the_same_file_twice_does_not_duplicate_the_reviews(): void
    {
        $this->scenario();
        $file = $this->backupUpload();

        $this->deleteMeasures();
        $this->restore($file);
        $this->restore($file);

        $this->assertCount(2, $this->reviews());
    }
}
