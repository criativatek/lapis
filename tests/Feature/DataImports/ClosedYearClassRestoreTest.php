<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * A recusa de turmas novas em anos encerrados (AcademicYearAcceptsNewClasses) vive
 * só no pedido HTTP de criação. O restauro de uma cópia de segurança repõe história:
 * uma turma de um ano encerrado tem de voltar, com o ano ainda encerrado. Feito como
 * CrossOrganizationCloneTest: uma exportação REAL, depois upload / pré-visualização /
 * confirmação REAIS para uma organização vazia. Tudo fictício.
 */
class ClosedYearClassRestoreTest extends TestCase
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

    private function inOrganization(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    private function backupOf(Organization $organization): UploadedFile
    {
        $this->actingAs($this->teacher)->withSession(['organization_id' => $organization->id])
            ->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    #[Test]
    public function a_backup_with_a_class_in_a_closed_year_still_restores_into_another_organization(): void
    {
        $source = $this->teacher->personalOrganization();
        $this->inOrganization($source, function () use ($source): void {
            $year = AcademicYear::factory()->recycle($source)->create([
                'label' => '2024/2025', 'starts_on' => '2024-09-01', 'ends_on' => '2025-08-31', 'status' => AcademicYearStatus::Closed,
            ]);
            $subject = Subject::factory()->recycle($source)->create(['name' => 'Matemática Fictícia']);
            $class = SchoolClass::factory()->recycle($source)->create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '9.º Z fictício',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);
        });
        $backup = $this->backupOf($source);

        $destination = Organization::factory()->withMember($this->teacher)->create(['owner_id' => $this->teacher->id, 'name' => 'Destino vazio']);
        if (! app(Entitlements::class)->allowsFor($destination, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($destination, 'pro');
        }

        $this->actingAs($this->teacher)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', ['file' => $backup])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();

        $preview = $this->actingAs($this->teacher)->withSession(['organization_id' => $destination->id])->get("/data-imports/{$import->ulid}");
        $preview->assertOk();
        $this->assertSame(1, data_get($preview->viewData('page'), 'props.plan.counts.classes.new'));
        $this->assertSame(0, data_get($preview->viewData('page'), 'props.plan.counts.classes.invalid', 0));

        $this->actingAs($this->teacher)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertSessionHasNoErrors();

        [$restoredYear, $restoredClass] = $this->inOrganization($destination, fn (): array => [
            AcademicYear::query()->where('label', '2024/2025')->firstOrFail(),
            SchoolClass::query()->where('label', '9.º Z fictício')->firstOrFail(),
        ]);
        $this->assertSame(AcademicYearStatus::Closed, $restoredYear->status);
        $this->assertSame($restoredYear->id, $restoredClass->academic_year_id);

        // E a porta HTTP continua fechada nesse mesmo ano restaurado: só a criação manual é recusada.
        $destinationSubject = $this->inOrganization($destination, fn (): Subject => Subject::query()->firstOrFail());
        $this->actingAs($this->teacher)->withSession(['organization_id' => $destination->id])
            ->postJson('/classes', ['label' => '9.º Y fictício', 'academic_year_id' => $restoredYear->id, 'subject_id' => $destinationSubject->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('academic_year_id');
    }
}
