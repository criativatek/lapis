<?php

namespace Tests\Feature\DataImports;

use App\Actions\DataImports\ExecuteDataImport;
use App\Casts\ProtectedImportSnapshot;
use App\Models\AcademicYear;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\FailsToDeleteFiles;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * The parsed backup a restore works from (`data_imports.canonical_snapshot`) — B-3, 0.332.1.
 *
 * It carries every student's name and number and every free text the restore will write.
 * Until 0.332.1 it was plain JSON, and nothing ever erased it: the prune removed the upload
 * and left this copy behind for good. These tests pin the two promises that replace that:
 *
 *  - ENCRYPTED AT REST, in every state, with the old plain form still readable so a session
 *    validated before the upgrade can be confirmed within its window;
 *  - A BOUNDED LIFETIME: kept only while the session is open and inside its window; erased in
 *    the same write that makes the session final (imported, failed, cancelled); and erased by
 *    the prune for anything left over, whatever its age.
 */
class DataImportSnapshotLifecycleTest extends TestCase
{
    use FailsToDeleteFiles;
    use RefreshDatabase;
    use SubscribesOrganizations;

    /** @return array{Organization, User, SchoolClass, string} the organization, its owner, the class, and its student's name */
    private function personalAccountWithAClass(): array
    {
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'pro');

        [$class, $name] = app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $owner): array {
            $year = AcademicYear::factory()->recycle($organization)->create(['label' => '2026/2027']);
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Matemática']);
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
                'label' => '7.º A',
            ]);
            $class->teachers()->attach($owner, ['role' => 'owner']);
            $enrollment = Enrollment::factory()->recycle($organization)->create(['class_id' => $class->id]);
            $student = Student::query()->findOrFail($enrollment->student_id);
            $student->identity()->create(['organization_id' => $organization->id, 'display_name' => 'Beatriz Quintela Sarmento']);

            return [$class->fresh(), 'Beatriz Quintela Sarmento'];
        });

        return [$organization, $owner, $class, $name];
    }

    /** A real export of the account, then the class removed — restore-after-loss, as in DataImportTest. */
    private function backupThenLoseTheClass(Organization $organization, User $owner, SchoolClass $class): UploadedFile
    {
        $this->actingAs($owner)->withSession(['organization_id' => $organization->id])
            ->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $owner->id)->latest('id')->firstOrFail();
        $file = new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);

        app(CurrentOrganization::class)->runFor($organization, function () use ($class) {
            $enrollments = Enrollment::where('class_id', $class->id)->get();
            Enrollment::where('class_id', $class->id)->delete();

            foreach (Student::whereIn('id', $enrollments->pluck('student_id'))->get() as $student) {
                $student->identity?->delete();
                $student->delete();
            }

            $class->teachers()->detach();
            $class->delete();
        });

        return $file;
    }

    private function upload(Organization $organization, User $owner, UploadedFile $file): DataImport
    {
        $this->actingAs($owner)->withSession(['organization_id' => $organization->id])
            ->post('/data-imports', ['file' => $file])
            ->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();
    }

    private function rawSnapshot(DataImport $import): ?string
    {
        $raw = DB::table('data_imports')->where('id', $import->id)->value('canonical_snapshot');

        return $raw === null ? null : (string) $raw;
    }

    /**
     * The column holds what was written, compared as JSON: MySQL normalises a JSON
     * column on the way in (key order, spacing), so the raw text is not comparable.
     */
    private function assertStoredSnapshot(string $expected, DataImport $import, string $message = ''): void
    {
        $this->assertEquals(json_decode($expected, true), json_decode((string) $this->rawSnapshot($import), true), $message);
    }

    /** A bare import row, written as the given state, holding the given raw column value. */
    private function rowWithRawSnapshot(Organization $organization, User $requester, DataImportStatus $status, ?string $raw, ?string $storedPath, ?string $expiresAt): DataImport
    {
        $import = new DataImport;
        $import->forceFill([
            'organization_id' => $organization->id,
            'status' => $status->value,
            'stored_path' => $storedPath,
            'requested_by' => $requester->id,
            'expires_at' => $expiresAt,
        ])->save();

        DB::table('data_imports')->where('id', $import->id)->update(['canonical_snapshot' => $raw]);

        return $import;
    }

    /**
     * The stored form the cast writes for this snapshot.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function sealed(array $snapshot): string
    {
        return (string) (new ProtectedImportSnapshot)->set(new DataImport, 'canonical_snapshot', $snapshot, []);
    }

    #[Test]
    public function the_snapshot_is_encrypted_at_rest_and_reads_back_whole(): void
    {
        Storage::fake('local');
        [$organization, $owner, $class, $name] = $this->personalAccountWithAClass();
        $import = $this->upload($organization, $owner, $this->backupThenLoseTheClass($organization, $owner, $class));

        $raw = (string) $this->rawSnapshot($import);
        $this->assertTrue(ProtectedImportSnapshot::isSealed(json_decode($raw, true)), 'The column holds the sealed form, as a JSON string.');
        $this->assertStringNotContainsString($name, $raw, 'No student name in the stored bytes.');
        $this->assertStringNotContainsString('Beatriz', $raw);
        $this->assertStringNotContainsString($class->ulid, $raw, 'Nor any other value of the backup.');

        $snapshot = $import->fresh()->canonical_snapshot;
        $this->assertIsArray($snapshot);
        $this->assertStringContainsString($name, (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE), 'The model reads the backup back unchanged.');
    }

    #[Test]
    public function a_validated_session_within_its_window_survives_the_prune_and_still_restores(): void
    {
        Storage::fake('local');
        [$organization, $owner, $class] = $this->personalAccountWithAClass();
        $import = $this->upload($organization, $owner, $this->backupThenLoseTheClass($organization, $owner, $class));
        $sealed = $this->rawSnapshot($import);

        $this->artisan('data-imports:prune')->assertSuccessful();

        $this->assertSame('validated', $import->fresh()->status->value);
        $this->assertStoredSnapshot($sealed, $import, 'Inside the window the prune leaves the snapshot alone.');

        $this->actingAs($owner)->withSession(['organization_id' => $organization->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $imported = $import->fresh();
        $this->assertSame('imported', $imported->status->value);
        $this->assertSame(1, SchoolClass::withoutGlobalScope('organization')->where('organization_id', $organization->id)->count());
        $this->assertNull($this->rawSnapshot($import), 'The restore erases the snapshot in the same write that makes it final.');
        $this->assertArrayHasKey('evaluation_sheets_omitted', $imported->summary ?? [], 'What the done page still needs is kept in the summary.');

        $this->withoutVite()->actingAs($owner)->withSession(['organization_id' => $organization->id])
            ->get("/data-imports/{$import->ulid}")
            ->assertOk();
    }

    #[Test]
    public function a_session_validated_before_the_upgrade_in_plain_json_still_restores_within_its_window(): void
    {
        Storage::fake('local');
        [$organization, $owner, $class] = $this->personalAccountWithAClass();
        $import = $this->upload($organization, $owner, $this->backupThenLoseTheClass($organization, $owner, $class));

        // The pre-0.332.1 form: the same snapshot, as a plain JSON object.
        $plain = (string) json_encode($import->fresh()->canonical_snapshot);
        DB::table('data_imports')->where('id', $import->id)->update(['canonical_snapshot' => $plain]);
        $this->assertStoredSnapshot($plain, $import);

        $this->actingAs($owner)->withSession(['organization_id' => $organization->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('imported', $import->fresh()->status->value);
        $this->assertSame(1, SchoolClass::withoutGlobalScope('organization')->where('organization_id', $organization->id)->count());
        $this->assertNull($this->rawSnapshot($import));
    }

    #[Test]
    public function a_failed_restore_erases_the_snapshot_even_when_the_file_will_not_delete(): void
    {
        Storage::fake('local');
        [$organization, $owner, $class] = $this->personalAccountWithAClass();
        $import = $this->upload($organization, $owner, $this->backupThenLoseTheClass($organization, $owner, $class));
        $this->failDeleteOf((string) $import->stored_path);

        $this->mock(ExecuteDataImport::class)
            ->shouldReceive('execute')
            ->andThrow(new RuntimeException('a escrita rebentou'));

        $this->actingAs($owner)->withSession(['organization_id' => $organization->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect();

        $fresh = $import->fresh();
        $this->assertSame('failed', $fresh->status->value);
        $this->assertNotNull($fresh->stored_path, 'The file rule is unchanged: an unproven delete keeps the pointer.');
        $this->assertNull($this->rawSnapshot($import), 'The snapshot does not wait on the file.');
    }

    #[Test]
    public function cancelling_erases_the_snapshot_even_when_the_file_will_not_delete(): void
    {
        Storage::fake('local');
        [$organization, $owner, $class] = $this->personalAccountWithAClass();
        $import = $this->upload($organization, $owner, $this->backupThenLoseTheClass($organization, $owner, $class));
        $this->failDeleteOf((string) $import->stored_path);

        $this->actingAs($owner)->withSession(['organization_id' => $organization->id])
            ->delete("/data-imports/{$import->ulid}")
            ->assertRedirect();

        $fresh = $import->fresh();
        $this->assertSame('cancelled', $fresh->status->value);
        $this->assertNotNull($fresh->stored_path);
        $this->assertNull($this->rawSnapshot($import));
    }

    #[Test]
    public function a_restore_that_finds_no_readable_snapshot_is_refused_never_recorded_as_done(): void
    {
        Storage::fake('local');
        [$organization, $owner, $class] = $this->personalAccountWithAClass();
        $import = $this->upload($organization, $owner, $this->backupThenLoseTheClass($organization, $owner, $class));

        // Sealed with a key this installation does not have.
        DB::table('data_imports')->where('id', $import->id)
            ->update(['canonical_snapshot' => (string) json_encode(ProtectedImportSnapshot::PREFIX.'eyJub3QiOiJhIGNpcGhlciJ9')]);
        $this->assertNull($import->fresh()->canonical_snapshot, 'Unreadable reads as nothing, not as an error page.');

        $this->actingAs($owner)->withSession(['organization_id' => $organization->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect()
            ->assertSessionHasErrors('import');

        $this->assertSame('failed', $import->fresh()->status->value);
        $this->assertSame(0, SchoolClass::withoutGlobalScope('organization')->where('organization_id', $organization->id)->count());
    }

    #[Test]
    public function the_prune_erases_every_snapshot_a_session_may_no_longer_hold(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('data-imports/abandoned.zip', 'bytes');
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();
        $legacy = $this->sealed(['students' => [['ulid' => (string) Str::ulid(), 'display_name' => 'Nome Cifrado']]]);
        $past = now()->subDays(40)->toDateTimeString();
        $future = now()->addHours(5)->toDateTimeString();

        // Terminal rows that kept a snapshot (a write that did not finish the job), file gone, any age.
        $imported = $this->rowWithRawSnapshot($organization, $owner, DataImportStatus::Imported, $legacy, null, $past);
        $failed = $this->rowWithRawSnapshot($organization, $owner, DataImportStatus::Failed, $legacy, null, $future);
        $cancelled = $this->rowWithRawSnapshot($organization, $owner, DataImportStatus::Cancelled, $legacy, null, null);
        // Open, past the window, file already gone — passes 1–2 never see it.
        $interrupted = $this->rowWithRawSnapshot($organization, $owner, DataImportStatus::Validated, $legacy, null, $past);
        // Open, past the window, file still there — pass 1.
        $abandoned = $this->rowWithRawSnapshot($organization, $owner, DataImportStatus::Validated, $legacy, 'data-imports/abandoned.zip', $past);
        // Open and inside the window — untouched.
        $live = $this->rowWithRawSnapshot($organization, $owner, DataImportStatus::Validated, $legacy, null, $future);

        $this->artisan('data-imports:prune')->assertSuccessful();

        foreach ([$imported, $failed, $cancelled, $interrupted, $abandoned] as $row) {
            $this->assertNull($this->rawSnapshot($row), "Row {$row->id} ({$row->status->value}) keeps no snapshot.");
        }

        $this->assertSame('imported', $imported->fresh()->status->value, 'Terminal history is not rewritten.');
        $this->assertSame('failed', $failed->fresh()->status->value);
        $this->assertSame('cancelled', $interrupted->fresh()->status->value, 'An open session past its window is closed with it.');
        $this->assertSame('cancelled', $abandoned->fresh()->status->value);
        Storage::disk('local')->assertMissing('data-imports/abandoned.zip');

        $this->assertStoredSnapshot($legacy, $live, 'Inside the window nothing is erased.');
        $this->assertSame('validated', $live->fresh()->status->value);
    }

    #[Test]
    public function a_terminal_row_whose_file_will_not_delete_keeps_its_pointer_but_not_its_snapshot(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('data-imports/stuck.zip', 'bytes');
        $this->failDeleteOf('data-imports/stuck.zip');
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();

        $row = $this->rowWithRawSnapshot($organization, $owner, DataImportStatus::Failed, $this->sealed(['students' => []]), 'data-imports/stuck.zip', now()->subDay()->toDateTimeString());

        $this->artisan('data-imports:prune')->assertFailed();

        $this->assertSame('data-imports/stuck.zip', $row->fresh()->stored_path, 'The file rule is unchanged.');
        $this->assertNull($this->rawSnapshot($row));
    }

    #[Test]
    public function an_abandoned_session_whose_file_will_not_delete_loses_its_snapshot_and_keeps_its_pointer(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('data-imports/stuck-open.zip', 'bytes');
        $this->failDeleteOf('data-imports/stuck-open.zip');
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();

        $row = $this->rowWithRawSnapshot($organization, $owner, DataImportStatus::Validated, $this->sealed(['students' => []]), 'data-imports/stuck-open.zip', now()->subDay()->toDateTimeString());

        $this->artisan('data-imports:prune')->assertFailed();

        $fresh = $row->fresh();
        $this->assertSame('validated', $fresh->status->value, 'Closed only once the file is proven gone.');
        $this->assertSame('data-imports/stuck-open.zip', $fresh->stored_path);
        $this->assertNull($this->rawSnapshot($row), 'A stuck file is no reason to keep the second copy.');
    }

    #[Test]
    public function snapshots_written_before_the_upgrade_are_historical_data_and_only_go_with_retroactive(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('data-imports/old-abandoned.zip', 'bytes');
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();
        $plain = (string) json_encode(['students' => [['ulid' => (string) Str::ulid(), 'display_name' => 'Nome Antigo']]]);
        $past = now()->subDays(40)->toDateTimeString();

        $imported = $this->rowWithRawSnapshot($organization, $owner, DataImportStatus::Imported, $plain, null, $past);
        $interrupted = $this->rowWithRawSnapshot($organization, $owner, DataImportStatus::Validated, $plain, null, $past);
        $abandoned = $this->rowWithRawSnapshot($organization, $owner, DataImportStatus::Validated, $plain, 'data-imports/old-abandoned.zip', $past);

        // The scheduled run: deleting historical data needs an express decision (CLAUDE.md §31).
        $this->artisan('data-imports:prune')->assertSuccessful();

        $this->assertStoredSnapshot($plain, $imported, 'A pre-0.332.1 snapshot is left exactly as it was.');
        $this->assertStoredSnapshot($plain, $interrupted);
        $this->assertSame('validated', $interrupted->fresh()->status->value, 'Nothing about the row changes.');
        $this->assertStoredSnapshot($plain, $abandoned, 'Pass 1 removes the file, never the historical snapshot.');
        $this->assertSame('cancelled', $abandoned->fresh()->status->value);
        Storage::disk('local')->assertMissing('data-imports/old-abandoned.zip');

        // By hand, once, with the authorisation.
        $this->artisan('data-imports:prune', ['--retroactive' => true])->assertSuccessful();

        $this->assertNull($this->rawSnapshot($imported));
        $this->assertNull($this->rawSnapshot($interrupted));
        $this->assertSame('cancelled', $interrupted->fresh()->status->value);
        $this->assertNull($this->rawSnapshot($abandoned));
        $this->assertSame('imported', $imported->fresh()->status->value, 'Terminal history is not rewritten.');
    }

    #[Test]
    public function a_payload_that_decrypts_but_does_not_inflate_reads_as_nothing(): void
    {
        $owner = User::factory()->create();
        $row = $this->rowWithRawSnapshot($owner->personalOrganization(), $owner, DataImportStatus::Validated,
            (string) json_encode(ProtectedImportSnapshot::PREFIX.Crypt::encryptString('não é deflate')), null, now()->addHour()->toDateTimeString());

        $this->assertNull($row->fresh()->canonical_snapshot, 'Unreadable, not an exception.');
    }
}
