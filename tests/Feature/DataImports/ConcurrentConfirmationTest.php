<?php

namespace Tests\Feature\DataImports;

use App\Actions\DataImports\ExecuteDataImport;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\StudentEnrollmentService;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * Duas confirmações da mesma importação ao mesmo tempo, ou uma confirmação e um cancelamento: o pedido que chega
 * tarde encontra a importação já aplicada. Essa importação nunca passa a «falhada» nem a «cancelada», e o professor
 * não lê «A importação falhou» sobre dados que já estão gravados.
 *
 * A corrida é reproduzida sem threads: o executor do pedido aplica primeiro a importação (o pedido que ganhou)
 * e só depois corre o deste pedido, que encontra a importação já aplicada — exatamente o que acontece ao
 * segundo pedido quando o bloqueio é libertado. Só dados fictícios.
 */
class ConcurrentConfirmationTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    #[Test]
    public function a_confirmation_that_loses_the_race_never_turns_an_applied_import_into_a_failed_one(): void
    {
        [$teacher, $organization, $import] = $this->validatedImport();

        // The request that won: the import is applied by someone else before this request's executor runs.
        $real = app(ExecuteDataImport::class);
        $this->app->instance(ExecuteDataImport::class, new class($real) extends ExecuteDataImport
        {
            public function __construct(private readonly ExecuteDataImport $real) {}

            public function execute(DataImport $import, User $actor, array $recover = [], ?string $expectedFingerprint = null, array $replace = []): DataImport
            {
                $this->real->execute($import, $actor, $recover, $expectedFingerprint);

                return $this->real->execute($import, $actor, $recover, $expectedFingerprint);
            }
        });

        $response = $this->actingAs($teacher)->withSession(['organization_id' => $organization->id])->post("/data-imports/{$import->ulid}/confirm");

        $fresh = $import->fresh();
        $this->assertSame(DataImportStatus::Imported, $fresh?->status, 'A importação aplicada continua aplicada.');
        $this->assertNotNull($fresh->summary, 'O resumo do que foi aplicado fica.');
        $this->assertNull($fresh->failure_reason);
        $response->assertRedirect(route('data-imports.edit', $import))->assertSessionHasNoErrors();
        $this->assertSame('Esta importação já tinha sido concluída.', session('inertia.flash_data')['toast']['message'] ?? null);
        $this->assertSame(1, DB::table('enrollments')->count(), 'Os dados ficaram gravados uma vez.');
        $this->assertSame(['data_import.completed' => 1], $this->auditOf($import));
    }

    #[Test]
    public function a_failure_after_the_import_was_applied_elsewhere_does_not_mark_it_failed(): void
    {
        [$teacher, $organization, $import] = $this->validatedImport();

        // The other confirmation applies the import; this request then fails for another reason.
        $real = app(ExecuteDataImport::class);
        $this->app->instance(ExecuteDataImport::class, new class($real) extends ExecuteDataImport
        {
            public function __construct(private readonly ExecuteDataImport $real) {}

            public function execute(DataImport $import, User $actor, array $recover = [], ?string $expectedFingerprint = null, array $replace = []): DataImport
            {
                $this->real->execute($import, $actor, $recover, $expectedFingerprint);

                throw new \RuntimeException('Falha técnica fictícia.');
            }
        });

        $this->actingAs($teacher)->withSession(['organization_id' => $organization->id])->post("/data-imports/{$import->ulid}/confirm")->assertRedirect();

        $fresh = $import->fresh();
        $this->assertSame(DataImportStatus::Imported, $fresh?->status);
        $this->assertNotNull($fresh->summary);
        $this->assertNull($fresh->failure_reason);
        $this->assertSame(['data_import.completed' => 1], $this->auditOf($import));
    }

    #[Test]
    public function a_cancellation_that_loses_the_race_never_turns_an_applied_import_into_a_cancelled_one(): void
    {
        [$teacher, $organization, $import] = $this->validatedImport();

        // Right after the cancellation is authorised, the confirmation (that had the lock) applies the import.
        Gate::after(function (User $user, string $ability) use ($import, $organization): void {
            if ($ability === 'cancel' && $import->fresh()?->status === DataImportStatus::Validated) {
                app(CurrentOrganization::class)->runFor($organization, fn () => app(ExecuteDataImport::class)->execute($import->fresh(), $user));
            }
        });

        $this->actingAs($teacher)->withSession(['organization_id' => $organization->id])->delete("/data-imports/{$import->ulid}")
            ->assertRedirect(route('data-imports.edit', $import));

        $fresh = $import->fresh();
        $this->assertSame(DataImportStatus::Imported, $fresh?->status, 'A importação aplicada não passa a cancelada.');
        $this->assertSame(['data_import.completed' => 1], $this->auditOf($import));
    }

    /** @return array<string, int> the audit events of the import, by name */
    private function auditOf(DataImport $import): array
    {
        return DB::table('audit_events')->where('subject_ulid', $import->ulid)->where('event', 'like', 'data_import.%')
            ->where('event', '!=', 'data_import.uploaded')->pluck('event')->countBy()->all();
    }

    #[Test]
    public function a_genuine_failure_of_an_open_import_still_marks_it_failed(): void
    {
        [$teacher, $organization, $import] = $this->validatedImport();
        $this->app->instance(ExecuteDataImport::class, new class extends ExecuteDataImport
        {
            public function __construct() {}

            public function execute(DataImport $import, User $actor, array $recover = [], ?string $expectedFingerprint = null, array $replace = []): DataImport
            {
                throw new \RuntimeException('Falha técnica fictícia.');
            }
        });

        $this->actingAs($teacher)->withSession(['organization_id' => $organization->id])->post("/data-imports/{$import->ulid}/confirm")
            ->assertSessionHasErrors(['import' => 'A importação falhou. Tente novamente ou contacte o suporte.']);

        $fresh = $import->fresh();
        $this->assertSame(DataImportStatus::Failed, $fresh?->status);
        $this->assertNull($fresh->canonical_snapshot);
        $this->assertSame(['data_import.failed' => 1], $this->auditOf($import));
    }

    /** @return array{User, Organization, DataImport} */
    private function validatedImport(): array
    {
        Storage::fake('local');
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'pro');
        $this->assertTrue(app(Entitlements::class)->allowsFor($organization, 'data_backup_restore'));

        app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $teacher): void {
            $class = SchoolClass::factory()->recycle($organization)->create();
            $class->teachers()->attach($teacher, ['role' => 'owner']);
            app(StudentEnrollmentService::class)->enrollNew($class, ['name' => 'Aluno Fictício']);
        });

        $this->actingAs($teacher)->withSession(['organization_id' => $organization->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $teacher->id)->latest('id')->firstOrFail();
        DB::table('enrollments')->delete();

        $file = new UploadedFile(Storage::disk('local')->path((string) $export->disk_path), 'backup.zip', 'application/zip', null, true);
        $this->actingAs($teacher)->withSession(['organization_id' => $organization->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();

        return [$teacher, $organization, $import];
    }
}
