<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Os acompanhamentos na exportação pessoal e no restauro (E13, esquema v33).
 * A exportação de um profissional leva SÓ os seus; o restauro numa conta pessoal
 * devolve-os à mesma conta (incluindo alunos sem inscrição); numa instituição NÃO
 * se restauram — as atribuições são o estado do destino. Exportação e importação
 * REAIS, como nos outros testes de portabilidade.
 */
class AccompanimentPortabilityTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private Student $ofClass;

    private Student $initialsOnly;

    private Student $ended;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $class = $this->makeClass($this->personal, '7.º A', [$this->owner->id => 'owner']);

        $this->ofClass = $this->enrolled($this->personal, $class, 'Aluno Fictício da Turma', number: 1);
        $this->initialsOnly = $this->unenrolled($this->personal, 'X. Y.');
        $this->ended = $this->unenrolled($this->personal, 'Nome Fictício Que Sai');

        $this->accompany($this->personal, $this->ofClass, $this->owner, $this->owner, [
            'purpose' => 'FINALIDADE-A', 'shared_note' => 'NOTA-A',
        ]);
        $this->accompany($this->personal, $this->initialsOnly, $this->owner, $this->owner, [
            'purpose' => 'FINALIDADE-B', 'shared_note' => null, 'responsibility' => AccompanimentResponsibility::Tutoring,
        ]);
        $this->accompany($this->personal, $this->ended, $this->owner, $this->owner, [
            'purpose' => 'FINALIDADE-C', 'ended_at' => now(), 'ends_on' => '2026-10-01',
        ]);
    }

    private function backupUpload(User $user, Organization $organization): UploadedFile
    {
        $this->actAs($user, $organization)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $user->id)->latest('id')->firstOrFail();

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
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function rewriteBackup(UploadedFile $file, callable $mutate): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-accompaniments-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $zip->addFromString('backup-lapis.json', (string) json_encode($mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true))));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function upload(Organization $organization, User $actor, UploadedFile $file, bool $expectOk = true): ?DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $response = $this->actAs($actor, $organization)->post('/data-imports', ['file' => $file]);

        if (! $expectOk) {
            return null;
        }

        $response->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();
    }

    private function confirm(Organization $organization, User $actor, DataImport $import): void
    {
        $this->actAs($actor, $organization)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
    }

    /** @return array<string, mixed> */
    private function planFor(DataImport $import, User $actor, Organization $organization): array
    {
        return $this->inTenant($organization, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor, []));
    }

    /** @return array{User, Organization} */
    private function freshPersonal(string $email = 'destino-acompanhamento@example.test'): array
    {
        $actor = User::factory()->create(['email' => $email]);
        $this->grantAccompaniment($actor->personalOrganization());

        return [$actor, $actor->personalOrganization()];
    }

    // ------------------------------------------------------------- exportação

    #[Test]
    public function the_export_is_the_current_schema_and_carries_only_the_exporters_accompaniments_with_the_documented_shape(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));

        $this->assertSame(44, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(44, $backup['schema_version']);
        $this->assertContains('accompaniments', $backup['capabilities']);
        $this->assertCount(3, $backup['accompaniments']);

        $row = collect($backup['accompaniments'])->firstWhere('purpose', 'FINALIDADE-A');
        $this->assertSame(
            ['ulid', 'professional_email', 'student', 'responsibility', 'starts_on', 'ends_on', 'ended_at', 'purpose', 'shared_note', 'measures'],
            array_keys($row),
        );
        $this->assertSame($this->owner->email, $row['professional_email']);
        $this->assertSame($this->ofClass->ulid, $row['student']['ulid']);
        $this->assertSame('Aluno Fictício da Turma', $row['student']['display_name']);
        $this->assertSame('NOTA-A', $row['shared_note']);
        $this->assertArrayNotHasKey('id', $row);
        $this->assertArrayNotHasKey('user_id', $row);
        $this->assertArrayNotHasKey('assigned_by', $row);
    }

    #[Test]
    public function a_student_reached_only_through_an_accompaniment_travels_with_the_chosen_identification(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));

        $row = collect($backup['accompaniments'])->firstWhere('purpose', 'FINALIDADE-B');
        $this->assertSame('X. Y.', $row['student']['display_name']);
        $this->assertSame($this->initialsOnly->pseudonym_code, $row['student']['pseudonym_code']);

        // And that student is NOT in `students`/`enrollments`: it has no class.
        $this->assertNotContains($this->initialsOnly->ulid, array_column($backup['students'], 'ulid'));
    }

    #[Test]
    public function a_finished_accompaniment_of_a_student_the_exporter_no_longer_reaches_carries_the_pseudonym_alone(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));

        $row = collect($backup['accompaniments'])->firstWhere('purpose', 'FINALIDADE-C');

        $this->assertNull($row['student']['display_name']);
        $this->assertNotNull($row['ended_at']);
        $this->assertStringNotContainsString('Nome Fictício Que Sai', (string) json_encode($backup));
    }

    #[Test]
    public function nobody_elses_accompaniments_travel_in_the_file(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $mine = $this->plainUser('Profissional Que Exporta');
        $colleague = $this->plainUser('Colega Fictícia');
        $school = $this->institution($head, [$mine, $colleague]);
        $class = $this->makeClass($school, '9.º C', [$mine->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluno da Escola', number: 1);
        $other = $this->enrolled($school, $class, 'Outro Aluno da Escola', number: 2);

        $this->accompany($school, $student, $mine, $head, ['purpose' => 'MINHA-FINALIDADE-NA-ESCOLA']);
        $this->accompany($school, $other, $colleague, $head, ['purpose' => 'FINALIDADE-DA-COLEGA', 'shared_note' => 'NOTA-DA-COLEGA']);

        $backup = $this->backupJson($this->backupUpload($mine, $school));
        $all = (string) json_encode($backup);

        $this->assertSame(['MINHA-FINALIDADE-NA-ESCOLA'], array_column($backup['accompaniments'], 'purpose'));
        $this->assertStringNotContainsString('FINALIDADE-DA-COLEGA', $all);
        $this->assertStringNotContainsString('NOTA-DA-COLEGA', $all);

        // The head who assigned them exports nothing of the kind: the assignment is not theirs.
        $headBackup = $this->backupJson($this->backupUpload($head, $school));
        $this->assertSame([], $headBackup['accompaniments']);
    }

    // -------------------------------------------------------- restauro pessoal

    #[Test]
    public function the_same_account_restores_them_with_students_that_have_no_class(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);

        // Same account, a second (empty) personal organization is not possible: restore into a new
        // account that carries the SAME email — the file's author is identified by email.
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $file = $this->rewriteBackup($file, function (array $json) use ($actor): array {
            foreach ($json['accompaniments'] as &$row) {
                $row['professional_email'] = $actor->email;
            }

            return $json;
        });

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);

        $this->assertSame(3, $plan['counts']['accompaniments']['new']);

        // The preview payload never carries the text or the identification.
        $preview = (string) json_encode($plan['rows']['accompaniments']);
        foreach (['FINALIDADE-A', 'NOTA-A', 'FINALIDADE-B', 'X. Y.', 'Aluno Fictício da Turma'] as $secret) {
            $this->assertStringNotContainsString($secret, $preview);
        }

        $this->confirm($destination, $actor, $import);

        $this->inTenant($destination, function () use ($actor): void {
            $rows = Accompaniment::query()->with('student.identity')->get()->keyBy('purpose');

            $this->assertCount(3, $rows);
            $this->assertSame([$actor->id], $rows->pluck('user_id')->unique()->values()->all());
            $this->assertSame([$actor->id], $rows->pluck('assigned_by')->unique()->values()->all());
            $this->assertSame('NOTA-A', $rows['FINALIDADE-A']->shared_note);

            // The student of the class came back WITH its enrolment (the file's own student)…
            $this->assertSame(1, $rows['FINALIDADE-A']->student->enrollments()->count());
            $this->assertSame('Aluno Fictício da Turma', $rows['FINALIDADE-A']->student->identity->display_name);

            // …the others were created with NONE.
            $this->assertSame(0, $rows['FINALIDADE-B']->student->enrollments()->count());
            $this->assertSame('X. Y.', $rows['FINALIDADE-B']->student->identity->display_name);
            $this->assertSame(0, $rows['FINALIDADE-C']->student->enrollments()->count());
            $this->assertNull($rows['FINALIDADE-C']->student->identity, 'Only the pseudonym travelled.');

            // The finished one is still finished, with its end.
            $this->assertNotNull($rows['FINALIDADE-C']->ended_at);
            $this->assertSame('2026-10-01', $rows['FINALIDADE-C']->ends_on->toDateString());
            // Encrypted at rest in the destination too.
            $this->assertStringNotContainsString('FINALIDADE-A', (string) DB::table('accompaniments')->where('id', $rows['FINALIDADE-A']->id)->value('purpose'));
        });

        $this->assertSame(3, $import->fresh()->summary['accompaniments_created']);
    }

    #[Test]
    public function restoring_twice_never_duplicates(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $file = $this->rewriteBackup($file, function (array $json) use ($actor): array {
            foreach ($json['accompaniments'] as &$row) {
                $row['professional_email'] = $actor->email;
            }

            return $json;
        });

        $this->confirm($destination, $actor, $this->upload($destination, $actor, $file));

        $second = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($second, $actor, $destination);

        $this->assertSame(3, $plan['counts']['accompaniments']['existing']);
        $this->assertSame(0, $plan['counts']['accompaniments']['new']);
        $this->assertSame(3, $this->inTenant($destination, fn () => Accompaniment::count()));
    }

    #[Test]
    public function a_row_signed_by_another_account_is_never_restored_into_this_one(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        [$actor, $destination] = $this->freshPersonal('quem-importa@example.test');

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);

        $this->assertSame(0, $plan['counts']['accompaniments']['new']);
        $this->assertSame(3, $plan['counts']['accompaniments']['invalid']);
    }

    #[Test]
    public function an_older_schema_file_without_the_collection_restores_as_before(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        [$actor, $destination] = $this->freshPersonal();

        $older = $this->rewriteBackup($file, function (array $json): array {
            unset($json['accompaniments']);
            $json['schema_version'] = 32;
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['accompaniments']));

            return $json;
        });

        $import = $this->upload($destination, $actor, $older);
        $plan = $this->planFor($import, $actor, $destination);

        $this->assertSame(0, $plan['counts']['accompaniments']['new'] ?? 0);
        $this->assertTrue($plan['can_confirm'], 'The class and its students still restore.');

        $this->confirm($destination, $actor, $import);

        $this->assertSame(0, $this->inTenant($destination, fn () => Accompaniment::count()));
        $this->assertSame(1, $this->inTenant($destination, fn () => Enrollment::count()));
    }

    #[Test]
    public function a_newer_schema_is_refused_whole(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        [$actor, $destination] = $this->freshPersonal();

        $newer = $this->rewriteBackup($file, function (array $json): array {
            $json['schema_version'] = BackupSchemaCompatibility::CURRENT + 1;

            return $json;
        });

        $this->upload($destination, $actor, $newer, expectOk: false)?->id;

        $this->assertSame(0, DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->count());
    }

    #[Test]
    public function malformed_rows_are_refused_with_a_fixed_sentence_and_never_the_text(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');

        $tampered = $this->rewriteBackup($file, function (array $json) use ($actor): array {
            foreach ($json['accompaniments'] as &$row) {
                $row['professional_email'] = $actor->email;
            }
            $json['accompaniments'][0]['starts_on'] = '2026-13-45';
            $json['accompaniments'][1]['responsibility'] = 'dono_do_universo';

            return $json;
        });

        $import = $this->upload($destination, $actor, $tampered);
        $plan = $this->planFor($import, $actor, $destination);

        $this->assertSame(1, $plan['counts']['accompaniments']['new']);
        $reasons = (string) json_encode(collect($plan['rows']['accompaniments'])->pluck('reason'));
        $this->assertStringNotContainsString('FINALIDADE', $reasons);
    }

    // ------------------------------------------------------ restauro institucional

    #[Test]
    public function into_an_institution_none_of_them_is_restored_and_the_preview_says_so(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);

        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->owner]);

        $import = $this->upload($school, $head, $file);
        $plan = $this->planFor($import, $head, $school);

        $this->assertSame(3, $plan['counts']['accompaniments']['unsupported']);
        $this->assertSame(0, $plan['counts']['accompaniments']['new']);
        $this->assertStringContainsString('instituição', (string) $plan['rows']['accompaniments'][0]['reason']);

        $this->confirm($school, $head, $import);

        $this->inTenant($school, function (): void {
            $this->assertSame(0, Accompaniment::count());
            // Nor were the students that existed only through them.
            $this->assertSame(0, Student::query()->whereDoesntHave('enrollments')->count());
        });
    }
}
