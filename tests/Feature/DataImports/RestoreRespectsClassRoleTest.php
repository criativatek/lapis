<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicYear;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Services\StudentEnrollmentService;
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
 * O restauro respeita o papel na turma. Uma turma que já existe só recebe dados
 * de quem a leciona (o responsável da instituição incluído, só se a lecionar) ou
 * de quem tem a conta pessoal, e nunca enquanto estiver arquivada: a linha da turma fica `invalid`
 * com a razão e nada é escrito nela. O resto do ficheiro restaura-se.
 */
class RestoreRespectsClassRoleTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function inTenant(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    private function classIn(Organization $organization, User $teacher, string $role = 'owner'): SchoolClass
    {
        return $this->inTenant($organization, function () use ($organization, $teacher, $role): SchoolClass {
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => AcademicYear::factory()->recycle($organization)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31'])->id,
                'subject_id' => Subject::factory()->recycle($organization)->create(['name' => 'Matemática Fictícia'])->id,
                'label' => '7.º Z fictício',
            ]);
            $class->teachers()->attach($teacher, ['role' => $role]);
            app(StudentEnrollmentService::class)->enrollNew($class, ['name' => 'Aluno Fictício']);

            return $class->fresh();
        });
    }

    /** @return array{Organization, User} */
    private function institution(): array
    {
        $owner = User::factory()->withoutOrganization()->create();
        $organization = Organization::factory()->institutional()->create(['owner_id' => $owner->id]);
        $organization->members()->attach($owner, ['joined_at' => now()]);
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => now(),
        ]);

        return [$organization, $owner];
    }

    private function member(Organization $organization): User
    {
        $user = User::factory()->create();
        $organization->members()->attach($user, ['joined_at' => now()]);

        return $user;
    }

    private function exportOf(User $user, Organization $organization): UploadedFile
    {
        $this->actingAs($user)->withSession(['organization_id' => $organization->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $user->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /** O mesmo ficheiro com a turma numa identidade nova: só a chave de negócio (ano, disciplina, etiqueta) a reconhece. */
    private function withNewClassUlid(UploadedFile $file, string $oldUlid): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-restore-role-').'.zip';
        copy($file->getPathname(), $copy);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $raw = (string) $zip->getFromName('backup-lapis.json');
        $zip->addFromString('backup-lapis.json', str_replace($oldUlid, '01jzzzzzzzzzzzzzzzzzzzzzzz', $raw));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function upload(UploadedFile $file, User $actor, Organization $organization): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_history')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->where('requested_by', $actor->id)->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function classRow(DataImport $import, User $actor, Organization $organization): array
    {
        $plan = $this->inTenant($organization, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor, []));

        return $plan['rows']['classes'][0];
    }

    private function confirm(DataImport $import, User $actor, Organization $organization): void
    {
        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])->post("/data-imports/{$import->ulid}/confirm");
    }

    /** O que um restauro repõe: as inscrições apagadas depois do ficheiro. */
    private function dropEnrollments(): void
    {
        DB::table('enrollments')->delete();
    }

    private function enrollments(): int
    {
        return Enrollment::withoutGlobalScopes()->count();
    }

    #[Test]
    public function a_member_who_does_not_teach_a_class_cannot_restore_into_it(): void
    {
        [$organization] = $this->institution();
        $teacher = $this->member($organization);
        $stranger = $this->member($organization);
        $class = $this->classIn($organization, $teacher);
        $file = $this->exportOf($teacher, $organization);

        foreach ([
            'por identidade' => $file,
            'por chave de negócio' => $this->withNewClassUlid($file, $class->ulid),
        ] as $how => $crafted) {
            $this->dropEnrollments();
            $import = $this->upload($crafted, $stranger, $organization);

            $row = $this->classRow($import, $stranger, $organization);
            $this->assertSame('invalid', $row['classification'], $how);
            $this->assertSame('Não leciona esta turma: não pode restaurar dados para ela.', $row['reason'], $how);

            $this->confirm($import, $stranger, $organization);
            $this->assertSame(0, $this->enrollments(), "Nada se escreve na turma do colega ({$how}).");
        }
    }

    #[Test]
    public function the_head_of_the_institution_who_does_not_teach_the_class_cannot_restore_into_it(): void
    {
        [$organization, $head] = $this->institution();
        $teacher = $this->member($organization);
        $this->classIn($organization, $teacher);
        $file = $this->exportOf($teacher, $organization);

        $this->dropEnrollments();
        $import = $this->upload($file, $head, $organization);
        $row = $this->classRow($import, $head, $organization);

        $this->assertSame('invalid', $row['classification']);
        $this->assertSame('Não leciona esta turma: não pode restaurar dados para ela.', $row['reason']);

        $this->confirm($import, $head, $organization);
        $this->assertSame(0, $this->enrollments(), 'Na turma de um colega o responsável não escreve, nem pelo restauro.');
    }

    #[Test]
    public function the_class_teacher_still_restores_and_so_does_a_head_who_teaches_it(): void
    {
        [$organization, $head] = $this->institution();
        $teacher = $this->member($organization);
        $class = $this->classIn($organization, $teacher);
        $this->inTenant($organization, fn () => $class->teachers()->attach($head, ['role' => 'co_teacher']));
        $file = $this->exportOf($teacher, $organization);

        foreach ([$teacher, $head] as $actor) {
            $this->dropEnrollments();
            $import = $this->upload($file, $actor, $organization);

            $this->assertNotSame('invalid', $this->classRow($import, $actor, $organization)['classification']);
            $this->confirm($import, $actor, $organization);
            $this->assertSame(1, $this->enrollments(), 'Quem pode, restaura como sempre.');
        }
    }

    #[Test]
    public function an_archived_class_is_not_restored_into_until_it_is_reactivated(): void
    {
        $user = User::factory()->create();
        $organization = $user->personalOrganization();
        $class = $this->classIn($organization, $user);
        $file = $this->exportOf($user, $organization);

        $this->dropEnrollments();
        $this->inTenant($organization, fn () => $class->forceFill(['archived_at' => now()])->save());

        $import = $this->upload($file, $user, $organization);
        $row = $this->classRow($import, $user, $organization);

        $this->assertSame('invalid', $row['classification']);
        $this->assertSame('Turma arquivada: reative-a antes de restaurar dados para ela.', $row['reason']);

        $this->confirm($import, $user, $organization);
        $this->assertSame(0, $this->enrollments(), 'Nenhuma inscrição entra numa turma arquivada.');

        // Reativada, o mesmo ficheiro restaura-se.
        $this->inTenant($organization, fn () => $class->forceFill(['archived_at' => null])->save());
        $second = $this->upload($file, $user, $organization);
        $this->confirm($second, $user, $organization);
        $this->assertSame(1, $this->enrollments());
    }
}
