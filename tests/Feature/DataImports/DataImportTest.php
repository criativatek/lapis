<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AuditEvent;
use App\Models\ClassTeachingPeriod;
use App\Models\ClassTeachingStartReason;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\ProfileBuilder;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

class DataImportTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    /** @return array{Organization, User} */
    private function institutionalOrganization(): array
    {
        $owner = User::factory()->withoutOrganization()->create();
        $organization = Organization::factory()->institutional()->create(['owner_id' => $owner->id]);
        $organization->members()->attach($owner, ['joined_at' => now()]);

        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::now(),
        ]);

        return [$organization, $owner];
    }

    private function classWithEnrollment(Organization $organization, User $teacher, string $yearLabel = '2026/2027', string $subjectName = 'Matemática', string $classLabel = '7.º A'): SchoolClass
    {
        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $teacher, $yearLabel, $subjectName, $classLabel): SchoolClass {
            $year = AcademicYear::factory()->recycle($organization)->create(['label' => $yearLabel]);
            $subject = Subject::factory()->recycle($organization)->create(['name' => $subjectName]);
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
                'label' => $classLabel,
            ]);
            $class->teachers()->attach($teacher, ['role' => 'owner']);
            Enrollment::factory()->recycle($organization)->create(['class_id' => $class->id]);

            return $class->fresh();
        });
    }

    /**
     * Generates a real export and returns the ZIP as an upload — a
     * self-contained call that internally switches the test's "acting as"
     * user/session to the SOURCE. Always resolve this into a variable
     * BEFORE opening the destination's own actingAs()/withSession() chain:
     * PHP evaluates a call's arguments before invoking it, so inlining this
     * inside post('/data-imports', ['file' => $this->backupUpload(...)])
     * would run the source's actingAs() last, silently uploading as the
     * wrong user into the wrong organization.
     */
    private function backupUpload(Organization $sourceOrganization, User $sourceUser): UploadedFile
    {
        $this->actingAs($sourceUser)->withSession(['organization_id' => $sourceOrganization->id])
            ->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $sourceUser->id)->latest('id')->firstOrFail();
        $zipPath = Storage::disk('local')->path($export->disk_path);

        return new UploadedFile($zipPath, 'backup.zip', 'application/zip', null, true);
    }

    /**
     * `classes.ulid` (and students', and enrollments') is unique across the
     * WHOLE table, not per-organization — restoring a class while its
     * source row still exists ANYWHERE would always collide. A realistic
     * "creates new records" scenario is therefore restore-after-loss: the
     * class is exported, then removed (the way it would be if it were
     * genuinely gone), only then imported back — into the same
     * organization it came from, or into a different one, either way now
     * legitimately free of that ulid.
     */
    private function deletePedagogicalData(Organization $organization, SchoolClass $class): void
    {
        app(CurrentOrganization::class)->runFor($organization, function () use ($class) {
            $enrollments = Enrollment::where('class_id', $class->id)->get();
            $studentIds = $enrollments->pluck('student_id');
            Enrollment::where('class_id', $class->id)->delete();

            foreach (Student::whereIn('id', $studentIds)->get() as $student) {
                $student->identity?->delete();
                $student->delete();
            }

            $class->teachers()->detach();
            $class->delete();
        });
    }

    private function uploadInto(Organization $destination, User $actor, UploadedFile $file): DataImport
    {
        // The restore wizard is Pro and Institucional since the Base/Pro
        // realignment (Matriz §7, `data_backup_restore`). This test is about
        // what the wizard DOES, so the destination is put on a plan that
        // reaches it — the gate itself is asserted in
        // tests/Feature/DataImports/DataImportEntitlementTest.php.
        if (! app(Entitlements::class)->allowsFor($destination, 'data_backup_history')) {
            $this->subscribeOrganizationTo($destination, 'pro');
        }

        $this->actingAs($actor)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', ['file' => $file])
            ->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')
            ->where('organization_id', $destination->id)
            ->where('requested_by', $actor->id)
            ->latest('id')
            ->firstOrFail();
    }

    /**
     * The `organization` global scope ANDs every query with whichever tenant
     * is currently bound in the container — which, in a feature test, is
     * whatever the LAST simulated HTTP request resolved, not necessarily the
     * organization an assertion cares about. Counting through it as-is would
     * silently intersect two different organizations and read as zero
     * either way, hiding a real leak as easily as it would fabricate one.
     * Bypassing it here is the same legitimate cross-tenant pattern the
     * production code itself uses for admin/report reads.
     */
    private function classCount(Organization $organization): int
    {
        return SchoolClass::withoutGlobalScope('organization')->where('organization_id', $organization->id)->count();
    }

    private function studentCount(Organization $organization): int
    {
        return Student::withoutGlobalScope('organization')->where('organization_id', $organization->id)->count();
    }

    private function enrollmentCount(Organization $organization): int
    {
        return Enrollment::withoutGlobalScope('organization')->where('organization_id', $organization->id)->count();
    }

    private function onlyClassIn(Organization $organization): SchoolClass
    {
        return SchoolClass::withoutGlobalScope('organization')->where('organization_id', $organization->id)->firstOrFail();
    }

    #[Test]
    public function uploading_a_backup_builds_a_preview_and_writes_nothing_pedagogical(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $class = $this->classWithEnrollment($sourceOrg, $sourceOwner);
        $file = $this->backupUpload($sourceOrg, $sourceOwner);
        $this->deletePedagogicalData($sourceOrg, $class);

        $import = $this->uploadInto($sourceOrg, $sourceOwner, $file);

        $this->assertSame('validated', $import->status->value);
        $this->assertNotNull($import->canonical_snapshot);
        $this->assertSame(BackupSchemaCompatibility::CURRENT, $import->source_schema_version);
        $this->assertSame(0, $this->classCount($sourceOrg));
        $this->assertSame(0, $this->studentCount($sourceOrg));
    }

    #[Test]
    public function confirming_restores_deleted_records_and_makes_the_importer_the_teacher_in_a_personal_organization(): void
    {
        Storage::fake('local');
        $sourceUser = User::factory()->create();
        $sourceOrg = $sourceUser->personalOrganization();
        $class = $this->classWithEnrollment($sourceOrg, $sourceUser);
        $file = $this->backupUpload($sourceOrg, $sourceUser);
        $this->deletePedagogicalData($sourceOrg, $class);

        $import = $this->uploadInto($sourceOrg, $sourceUser, $file);

        $response = $this->actingAs($sourceUser)->withSession(['organization_id' => $sourceOrg->id])
            ->post("/data-imports/{$import->ulid}/confirm");

        $response->assertRedirect();
        $imported = $import->fresh();
        $this->assertSame('imported', $imported->status->value);
        $this->assertNull($imported->stored_path);
        $this->assertSame(1, $this->classCount($sourceOrg));
        $this->assertSame(1, $this->studentCount($sourceOrg));
        $this->assertSame(1, $this->enrollmentCount($sourceOrg));

        $restoredClass = $this->onlyClassIn($sourceOrg);
        $this->assertSame($class->ulid, $restoredClass->ulid);
        $this->assertTrue($restoredClass->teachers()->whereKey($sourceUser->id)->exists());

        $this->assertTrue(app(CurrentOrganization::class)->runFor(
            $sourceOrg,
            fn () => AuditEvent::where('event', 'data_import.completed')->exists(),
        ));
    }

    #[Test]
    public function the_teaching_history_never_travels_and_a_restore_opens_a_fresh_restored_period(): void
    {
        // O relógio fixa-se antes de criar dados.
        $this->travelTo(Carbon::parse('2027-01-11 10:00:00', 'Europe/Lisbon'));
        Storage::fake('local');
        $sourceUser = User::factory()->create();
        $sourceOrg = $sourceUser->personalOrganization();
        $class = $this->classWithEnrollment($sourceOrg, $sourceUser);
        $this->assertSame(1, ClassTeachingPeriod::query()->where('class_id', $class->id)->count());

        $file = $this->backupUpload($sourceOrg, $sourceUser);

        // O histórico da responsabilidade é registo da organização: não entra na cópia, e a
        // versão do esquema não mudou por causa dele.
        $json = $this->backupJson($file);
        $this->assertArrayNotHasKey('class_teaching_periods', $json);
        $this->assertStringNotContainsString('teaching_period', (string) json_encode($json));
        $this->assertStringNotContainsString('start_reason', (string) json_encode($json));

        $this->deletePedagogicalData($sourceOrg, $class);
        // Eliminada a turma, o histórico dela saiu com ela (cascata).
        $this->assertSame(0, ClassTeachingPeriod::query()->where('class_id', $class->id)->count());

        $this->travelTo(Carbon::parse('2027-01-20 15:00:00', 'Europe/Lisbon'));
        $import = $this->uploadInto($sourceOrg, $sourceUser, $file);
        $this->actingAs($sourceUser)->withSession(['organization_id' => $sourceOrg->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect();
        $this->assertSame('imported', $import->fresh()->status->value);

        $restoredClass = $this->onlyClassIn($sourceOrg);
        $periods = ClassTeachingPeriod::query()->where('class_id', $restoredClass->id)->get();

        $this->assertCount(1, $periods);
        $this->assertSame($sourceUser->id, $periods[0]->user_id);
        $this->assertSame('owner', $periods[0]->role);
        $this->assertSame(ClassTeachingStartReason::Restored, $periods[0]->start_reason);
        $this->assertSame($sourceUser->id, $periods[0]->started_by);
        // Conta a partir do restauro, não da turma original.
        $this->assertTrue($periods[0]->started_at->equalTo(now()));
        $this->assertTrue($periods[0]->isCurrent());
    }

    #[Test]
    public function an_institutional_restore_opens_no_period_until_the_class_is_assigned(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $class = $this->classWithEnrollment($sourceOrg, $sourceOwner);
        $file = $this->backupUpload($sourceOrg, $sourceOwner);
        $this->deletePedagogicalData($sourceOrg, $class);

        $import = $this->uploadInto($sourceOrg, $sourceOwner, $file);
        $this->actingAs($sourceOwner)->withSession(['organization_id' => $sourceOrg->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect();

        $restoredClass = $this->onlyClassIn($sourceOrg);
        $this->assertSame(0, ClassTeachingPeriod::query()->where('class_id', $restoredClass->id)->count());

        $this->actingAs($sourceOwner)->withSession(['organization_id' => $sourceOrg->id])
            ->post("/classes/reassignment/{$restoredClass->ulid}/assign", ['member' => $sourceOwner->id])
            ->assertRedirect();

        $period = ClassTeachingPeriod::query()->where('class_id', $restoredClass->id)->sole();
        $this->assertSame(ClassTeachingStartReason::Assigned, $period->start_reason);
        $this->assertSame($sourceOwner->id, $period->started_by);
    }

    #[Test]
    public function institutional_import_leaves_restored_classes_unassigned_for_reassignment(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $class = $this->classWithEnrollment($sourceOrg, $sourceOwner);
        $file = $this->backupUpload($sourceOrg, $sourceOwner);
        $this->deletePedagogicalData($sourceOrg, $class);

        $import = $this->uploadInto($sourceOrg, $sourceOwner, $file);

        $this->actingAs($sourceOwner)->withSession(['organization_id' => $sourceOrg->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect();

        $restoredClass = $this->onlyClassIn($sourceOrg);
        $this->assertFalse($restoredClass->teachers()->exists());
        $this->assertTrue(SchoolClass::withoutGlobalScope('organization')->needingReassignment()->whereKey($restoredClass->id)->exists());
        $this->assertSame(1, $import->fresh()->summary['classes_needing_reassignment']);
    }

    #[Test]
    public function importing_the_same_backup_twice_creates_no_duplicates(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $class = $this->classWithEnrollment($sourceOrg, $sourceOwner);
        $file = $this->backupUpload($sourceOrg, $sourceOwner);
        $this->deletePedagogicalData($sourceOrg, $class);

        $firstImport = $this->uploadInto($sourceOrg, $sourceOwner, $file);
        $this->actingAs($sourceOwner)->withSession(['organization_id' => $sourceOrg->id])
            ->post("/data-imports/{$firstImport->ulid}/confirm")->assertRedirect();

        // A turma restaurada fica sem professor; só quem a leciona escreve nela, por isso atribui-se.
        app(CurrentOrganization::class)->runFor($sourceOrg, fn () => $this->onlyClassIn($sourceOrg)->teachers()->attach($sourceOwner, ['role' => 'owner']));

        $this->assertSame(1, $this->classCount($sourceOrg));
        $this->assertSame(1, $this->studentCount($sourceOrg));
        $this->assertSame(1, $this->enrollmentCount($sourceOrg));

        // The very same file, uploaded and previewed again — nothing was
        // deleted this time, so every row now matches something that exists.
        $secondImport = $this->uploadInto($sourceOrg, $sourceOwner, $file);

        $this->actingAs($sourceOwner)->withSession(['organization_id' => $sourceOrg->id])
            ->get("/data-imports/{$secondImport->ulid}")
            ->assertInertia(fn ($page) => $page
                ->where('plan.counts.classes.new', 0)
                ->where('plan.counts.classes.existing', 1)
                ->where('plan.can_confirm', false));

        $this->assertSame(1, $this->classCount($sourceOrg));
        $this->assertSame(1, $this->studentCount($sourceOrg));
        $this->assertSame(1, $this->enrollmentCount($sourceOrg));
    }

    #[Test]
    public function a_class_edited_locally_after_a_first_import_is_a_conflict_on_reimport_and_is_never_overwritten(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $class = $this->classWithEnrollment($sourceOrg, $sourceOwner);
        $file = $this->backupUpload($sourceOrg, $sourceOwner);
        $this->deletePedagogicalData($sourceOrg, $class);

        $firstImport = $this->uploadInto($sourceOrg, $sourceOwner, $file);
        $this->actingAs($sourceOwner)->withSession(['organization_id' => $sourceOrg->id])
            ->post("/data-imports/{$firstImport->ulid}/confirm")->assertRedirect();

        // A turma restaurada fica sem professor; só quem a leciona escreve nela, por isso atribui-se.
        app(CurrentOrganization::class)->runFor($sourceOrg, fn () => $this->onlyClassIn($sourceOrg)->teachers()->attach($sourceOwner, ['role' => 'owner']));

        // Diverged locally after the restore.
        $this->onlyClassIn($sourceOrg)->update(['label' => 'Turma Diferente']);

        $secondImport = $this->uploadInto($sourceOrg, $sourceOwner, $file);

        $this->actingAs($sourceOwner)->withSession(['organization_id' => $sourceOrg->id])
            ->get("/data-imports/{$secondImport->ulid}")
            ->assertInertia(fn ($page) => $page->where('plan.counts.classes.conflict', 1)->where('plan.counts.classes.new', 0));

        $this->actingAs($sourceOwner)->withSession(['organization_id' => $sourceOrg->id])
            ->post("/data-imports/{$secondImport->ulid}/confirm")->assertRedirect();

        $this->assertSame('Turma Diferente', $this->onlyClassIn($sourceOrg)->label);
        $this->assertSame(1, $this->classCount($sourceOrg));
    }

    /**
     * Since Fatia 6.2, an academic year absent from the destination is no
     * longer a dead end on its own — `academic_years` is itself a
     * restorable collection (real `starts_on`/`ends_on`/`status`, never
     * invented), so a class referencing a year missing from the
     * destination now clones the year too. What still has to fail
     * gracefully is the genuinely unresolvable case: the year's own row
     * dropped out of the canonical snapshot (a legacy `schema_version` 4
     * backup predating this collection, or a row that failed its own
     * validation) while a class still references its label.
     */
    #[Test]
    public function a_class_referencing_an_academic_year_missing_from_the_snapshot_is_invalid_and_skipped(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $class = $this->classWithEnrollment($sourceOrg, $sourceOwner, yearLabel: '2030/2031');
        $file = $this->backupUpload($sourceOrg, $sourceOwner);
        $this->deletePedagogicalData($sourceOrg, $class);

        // A different, unrelated destination — never had 2030/2031 to begin
        // with, so this exercises "the year is genuinely missing" cleanly,
        // rather than "the year happened to survive the delete above".
        $otherUser = User::factory()->create();
        $otherOrg = $otherUser->personalOrganization();

        $import = $this->uploadInto($otherOrg, $otherUser, $file);

        // Simulates the year's own row never having made it into the
        // snapshot — the same shape a pre-Fatia-6.2 backup would have, or
        // a row `ValidateBackupPayload` itself rejected.
        $snapshot = $import->canonical_snapshot;
        $snapshot['academic_years'] = [];
        $import->forceFill(['canonical_snapshot' => $snapshot])->save();

        // The student itself has nothing to do with academic years, so it
        // classifies as `new` on its own — the class stays `invalid` and
        // blocks only itself, not the whole import. `can_confirm` is
        // therefore true: there is a real, independent new row to write.
        $this->actingAs($otherUser)->withSession(['organization_id' => $otherOrg->id])
            ->get("/data-imports/{$import->ulid}")
            ->assertInertia(fn ($page) => $page
                // Esquema ≥56: a turma aponta para o ano pelo ulid, e o ulid não existe no ficheiro — a linha da turma é
                // inválida (sem procurar por designação) e não nasce nenhuma linha de ano «fantasma».
                ->where('plan.counts.academic_years.new', 0)
                ->where('plan.counts.classes.invalid', 1)
                ->where('plan.counts.students.new', 1)
                ->where('plan.can_confirm', true));

        $this->actingAs($otherUser)->withSession(['organization_id' => $otherOrg->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame(0, $this->classCount($otherOrg));
        $this->assertSame(1, $this->studentCount($otherOrg));
    }

    /**
     * A class/student ulid that still belongs to a DIFFERENT organization
     * (the export was never followed by a delete) must never reach the
     * database as an insert attempt under the SOURCE ulid — `classes.ulid`
     * is globally unique, so that insert would fail as a raw constraint
     * violation. Fatia 6.1's cross-organization clone correction (see
     * docs/data-import.md) resolves this instead of blocking it: the class
     * is classified `new`, restored under a freshly generated ulid, and the
     * source organization is left completely untouched — a genuine clone,
     * not a move.
     */
    #[Test]
    public function a_backup_restored_into_a_different_organization_while_the_source_still_exists_clones_with_a_fresh_ulid(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $sourceClass = $this->classWithEnrollment($sourceOrg, $sourceOwner);
        $file = $this->backupUpload($sourceOrg, $sourceOwner);
        // Source data deliberately left in place.

        $otherUser = User::factory()->create();
        $otherOrg = $otherUser->personalOrganization();
        // Deliberately not pre-seeded: the academic year/subject clone
        // themselves now (Fatia 6.2), so this proves the class resolves
        // from nothing pre-existing in the destination, not just that it
        // can find a year someone happened to already set up.

        $import = $this->uploadInto($otherOrg, $otherUser, $file);

        $this->actingAs($otherUser)->withSession(['organization_id' => $otherOrg->id])
            ->get("/data-imports/{$import->ulid}")
            ->assertInertia(fn ($page) => $page
                ->where('plan.counts.classes.invalid', 0)
                ->where('plan.counts.classes.new', 1)
                ->where('plan.can_confirm', true));

        $this->actingAs($otherUser)->withSession(['organization_id' => $otherOrg->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame(1, $this->classCount($otherOrg));
        $this->assertSame(1, $this->classCount($sourceOrg));

        $clonedClass = $this->onlyClassIn($otherOrg);
        $this->assertNotSame($sourceClass->ulid, $clonedClass->ulid);
    }

    #[Test]
    public function a_corrupted_backup_that_slips_past_row_validation_rolls_back_completely(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $class = $this->classWithEnrollment($sourceOrg, $sourceOwner);
        $file = $this->backupUpload($sourceOrg, $sourceOwner);
        $this->deletePedagogicalData($sourceOrg, $class);

        $import = $this->uploadInto($sourceOrg, $sourceOwner, $file);

        // Duplicate the one student row under a different ulid but the SAME
        // pseudonym_code — both classify as "new" (neither ulid exists
        // anywhere), so the second INSERT collides with the destination's
        // own [organization_id, pseudonym_code] unique constraint
        // mid-transaction. This can never come out of GenerateDataExport
        // itself; it stands in for a corrupted/crafted file reaching the
        // write step.
        $snapshot = $import->canonical_snapshot;
        $duplicateStudent = $snapshot['students'][0];
        $duplicateStudent['ulid'] = (string) Str::ulid();
        $snapshot['students'][] = $duplicateStudent;
        // Numa instituição um aluno só se cria com inscrição: o duplicado leva a sua.
        $snapshot['enrollments'][] = [...$snapshot['enrollments'][0], 'ulid' => (string) Str::ulid(), 'student_ulid' => $duplicateStudent['ulid'], 'class_number' => 99];
        $import->forceFill(['canonical_snapshot' => $snapshot])->save();

        $this->actingAs($sourceOwner)->withSession(['organization_id' => $sourceOrg->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertSessionHasErrors('import');

        $this->assertSame('failed', $import->fresh()->status->value);
        $this->assertSame(0, $this->classCount($sourceOrg));
        $this->assertSame(0, $this->studentCount($sourceOrg));
        $this->assertSame(0, $this->enrollmentCount($sourceOrg));
    }

    #[Test]
    public function restoring_into_one_organization_does_not_affect_the_users_personal_organization_or_another_institution(): void
    {
        Storage::fake('local');
        [$throwawaySource, $throwawayOwner] = $this->institutionalOrganization();
        $class = $this->classWithEnrollment($throwawaySource, $throwawayOwner);
        $file = $this->backupUpload($throwawaySource, $throwawayOwner);
        $this->deletePedagogicalData($throwawaySource, $class);

        $owner = User::factory()->create();
        $personal = $owner->personalOrganization();
        [$institutionA] = $this->institutionalOrganization();
        $institutionA->members()->attach($owner, ['joined_at' => now()]);
        // Quem cria a estrutura numa instituição é o responsável.
        $institutionA->forceFill(['owner_id' => $owner->id])->save();

        $import = $this->uploadInto($institutionA, $owner, $file);

        $this->actingAs($owner)->withSession(['organization_id' => $institutionA->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame(1, $this->classCount($institutionA));
        $this->assertSame(0, $this->classCount($personal));
    }

    #[Test]
    public function cancelling_deletes_the_stored_file_and_marks_the_import_cancelled(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $class = $this->classWithEnrollment($sourceOrg, $sourceOwner);
        $file = $this->backupUpload($sourceOrg, $sourceOwner);
        $this->deletePedagogicalData($sourceOrg, $class);

        $import = $this->uploadInto($sourceOrg, $sourceOwner, $file);
        $this->assertTrue(Storage::disk('local')->exists((string) $import->stored_path));

        $this->actingAs($sourceOwner)->withSession(['organization_id' => $sourceOrg->id])
            ->delete("/data-imports/{$import->ulid}")->assertRedirect();

        $fresh = $import->fresh();
        $this->assertSame('cancelled', $fresh->status->value);
        $this->assertNull($fresh->stored_path);
    }

    /**
     * Builds a class whose active assessment profile version covers three
     * grade levels — the shape GenerateDataExport only includes a profile
     * for at all when a class (or classification, or self-assessment
     * template) actually references its version.
     */
    private function classWithMultiGradeProfile(Organization $organization, User $teacher): SchoolClass
    {
        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $teacher): SchoolClass {
            $year = AcademicYear::factory()->recycle($organization)->create();
            $subject = Subject::factory()->recycle($organization)->create();

            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil Multi-Ano', 'description' => null],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                [
                    ['name' => 'Oralidade', 'weight' => 50],
                    ['name' => 'Leitura', 'weight' => 50],
                ],
                ['7.º', '8.º', '9.º'],
            );
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $teacher);

            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
                'assessment_profile_version_id' => $version->id,
            ]);
            $class->teachers()->attach($teacher, ['role' => 'owner']);
            Enrollment::factory()->recycle($organization)->create(['class_id' => $class->id]);

            return $class->fresh();
        });
    }

    #[Test]
    public function a_multi_grade_profile_round_trips_every_grade_level_through_export_and_import(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $this->classWithMultiGradeProfile($sourceOrg, $sourceOwner);
        $file = $this->backupUpload($sourceOrg, $sourceOwner);

        // A different destination organization: the class/profile ulids are
        // therefore genuinely new there, no pre-delete needed to free them up.
        $destinationOwner = User::factory()->create();
        $destinationOrg = $destinationOwner->personalOrganization();

        $import = $this->uploadInto($destinationOrg, $destinationOwner, $file);

        $this->actingAs($destinationOwner)->withSession(['organization_id' => $destinationOrg->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect();

        $profile = app(CurrentOrganization::class)->runFor(
            $destinationOrg,
            fn () => AssessmentProfile::with('gradeLevels')->where('name', 'Perfil Multi-Ano')->sole(),
        );
        $this->assertSame(['7.º', '8.º', '9.º'], $profile->gradeLevels->pluck('grade_level')->all());
    }

    #[Test]
    public function a_legacy_backup_with_only_the_singular_grade_level_still_imports_correctly(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $this->classWithMultiGradeProfile($sourceOrg, $sourceOwner);
        $file = $this->backupUpload($sourceOrg, $sourceOwner);

        $destinationOwner = User::factory()->create();
        $destinationOrg = $destinationOwner->personalOrganization();

        $import = $this->uploadInto($destinationOrg, $destinationOwner, $file);

        // Simulates a backup written before this feature: no `grade_levels`
        // key at all, only the old singular `grade_level` — the shape every
        // schema_version <= 5 export produced.
        $snapshot = $import->canonical_snapshot;
        $this->assertNotEmpty($snapshot['assessment_profiles']);
        $snapshot['assessment_profiles'][0]['grade_levels'] = null;
        $snapshot['assessment_profiles'][0]['grade_level'] = '7.º';
        $import->forceFill(['canonical_snapshot' => $snapshot])->save();

        $this->actingAs($destinationOwner)->withSession(['organization_id' => $destinationOrg->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect();

        $profile = app(CurrentOrganization::class)->runFor(
            $destinationOrg,
            fn () => AssessmentProfile::with('gradeLevels')->where('name', 'Perfil Multi-Ano')->sole(),
        );
        $this->assertSame(['7.º'], $profile->gradeLevels->pluck('grade_level')->all());
    }

    // ------------------------------------------------ turmas de apoio (v8)

    /**
     * The backup's own JSON, read straight out of the generated ZIP — what a
     * future restore will actually see, not what the database says.
     *
     * @return array<string, mixed>
     */
    private function backupJson(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        return $json;
    }

    /**
     * Rewrites the backup JSON inside a copy of the ZIP — the only honest way
     * to produce a backup written BEFORE a field existed, because the
     * validator normalizes whatever it reads.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function rewriteBackup(UploadedFile $file, callable $mutate): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-backup-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = $mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true));
        $zip->addFromString('backup-lapis.json', (string) json_encode($json));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    /** @return array{SchoolClass, SchoolClass} [normal, support] */
    private function normalAndSupportClasses(Organization $organization, User $teacher): array
    {
        $normal = $this->classWithEnrollment($organization, $teacher, classLabel: '8.º F');
        $support = app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $teacher, $normal): SchoolClass {
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $normal->academic_year_id,
                'subject_id' => $normal->subject_id,
                'label' => 'Apoio 8.º',
                'is_support_class' => true,
            ]);
            $class->teachers()->attach($teacher, ['role' => 'owner']);

            return $class;
        });

        return [$normal, $support];
    }

    private function classIn(Organization $organization, string $label): SchoolClass
    {
        return SchoolClass::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->where('label', $label)
            ->sole();
    }

    #[Test]
    public function a_new_backup_carries_is_support_class_for_both_kinds_of_class(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $this->normalAndSupportClasses($sourceOrg, $sourceOwner);

        $json = $this->backupJson($this->backupUpload($sourceOrg, $sourceOwner));

        $this->assertSame(BackupSchemaCompatibility::CURRENT, $json['schema_version']);
        $flags = collect($json['classes'])->mapWithKeys(fn (array $row) => [$row['label'] => $row['is_support_class']])->all();
        $this->assertSame(false, $flags['8.º F']);
        $this->assertSame(true, $flags['Apoio 8.º']);
    }

    #[Test]
    public function a_support_class_round_trips_as_a_support_class_and_a_normal_class_as_normal(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $this->normalAndSupportClasses($sourceOrg, $sourceOwner);
        $file = $this->backupUpload($sourceOrg, $sourceOwner);

        $destinationOwner = User::factory()->create();
        $destinationOrg = $destinationOwner->personalOrganization();
        $import = $this->uploadInto($destinationOrg, $destinationOwner, $file);

        $this->actingAs($destinationOwner)->withSession(['organization_id' => $destinationOrg->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect();

        $this->assertTrue($this->classIn($destinationOrg, 'Apoio 8.º')->is_support_class);
        $this->assertFalse($this->classIn($destinationOrg, '8.º F')->is_support_class);
    }

    #[Test]
    public function a_legacy_backup_without_the_field_restores_every_class_as_normal(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        $this->normalAndSupportClasses($sourceOrg, $sourceOwner);

        // A schema_version 7 backup: written before `is_support_class`
        // existed, so the key is simply not there on any class.
        $file = $this->rewriteBackup($this->backupUpload($sourceOrg, $sourceOwner), function (array $json): array {
            $json['schema_version'] = 7;
            $json['classes'] = array_map(function (array $row): array {
                unset($row['is_support_class']);

                return $row;
            }, $json['classes']);

            return $json;
        });

        $destinationOwner = User::factory()->create();
        $destinationOrg = $destinationOwner->personalOrganization();
        $import = $this->uploadInto($destinationOrg, $destinationOwner, $file);

        $this->actingAs($destinationOwner)->withSession(['organization_id' => $destinationOrg->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect();

        $this->assertSame(2, $this->classCount($destinationOrg));
        $this->assertFalse($this->classIn($destinationOrg, 'Apoio 8.º')->is_support_class);
        $this->assertFalse($this->classIn($destinationOrg, '8.º F')->is_support_class);
    }

    #[Test]
    public function an_existing_class_whose_support_flag_differs_is_a_conflict_and_is_never_overwritten(): void
    {
        Storage::fake('local');
        [$sourceOrg, $sourceOwner] = $this->institutionalOrganization();
        [, $support] = $this->normalAndSupportClasses($sourceOrg, $sourceOwner);
        $file = $this->backupUpload($sourceOrg, $sourceOwner);

        // Switched off locally after the backup was taken.
        $support->forceFill(['is_support_class' => false])->save();

        $import = $this->uploadInto($sourceOrg, $sourceOwner, $file);

        $this->actingAs($sourceOwner)->withSession(['organization_id' => $sourceOrg->id])
            ->get("/data-imports/{$import->ulid}")
            ->assertInertia(fn ($page) => $page->where('plan.counts.classes.conflict', 1));

        $this->actingAs($sourceOwner)->withSession(['organization_id' => $sourceOrg->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect();

        $this->assertFalse($this->classIn($sourceOrg, 'Apoio 8.º')->is_support_class);
    }
}
