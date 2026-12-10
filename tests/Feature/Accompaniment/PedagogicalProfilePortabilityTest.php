<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentExternalActivity;
use App\Models\StudentPedagogicalProfile;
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
 * O perfil pedagógico na exportação pessoal, no restauro e no encerramento de conta (§10.20;
 * esquema v39). Viajam só as partes que o exportador escreveu por último; restauram-se numa
 * conta pessoal, para a mesma conta, sem nunca escrever por cima de um perfil que lá esteja;
 * numa instituição não; um ficheiro anterior restaura como antes. Encerrar uma conta pessoal
 * apaga os perfis dela. Exportação e importação REAIS.
 */
class PedagogicalProfilePortabilityTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private SchoolClass $class;

    private Student $pupil;

    private Student $accompanied;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $this->class = $this->makeClass($this->personal, '8.º B', [$this->owner->id => 'owner']);
        $this->pupil = $this->enrolled($this->personal, $this->class, 'Aluna Fictícia Turma', number: 2);
        $this->accompanied = $this->unenrolled($this->personal, 'Aluno Fictício Acompanhado');
        $this->accompany($this->personal, $this->accompanied, $this->owner, $this->owner);

        $this->saveProfile($this->owner, $this->personal, $this->pupil, [
            'interests' => 'INTERESSES-DA-TURMA',
            'activities' => [['label' => 'ATIVIDADE-DA-TURMA', 'weekday' => 2, 'starts_at' => '17:00', 'ends_at' => '18:00', 'note' => 'NOTA-DA-TURMA']],
        ]);
        $this->saveProfile($this->owner, $this->personal, $this->accompanied, ['strengths' => 'POTENCIALIDADES-DO-ACOMPANHADO']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveProfile(User $actor, Organization $organization, Student $student, array $data): void
    {
        $version = (int) (StudentPedagogicalProfile::withoutGlobalScope('organization')->where('student_id', $student->id)->value('lock_version') ?? 0);

        $this->actAs($actor, $organization)->put("/acompanhamento/alunos/{$student->ulid}/perfil", $data + ['lock_version' => $version])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function backupUpload(User $user, Organization $organization): UploadedFile
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_export')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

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
     * O ficheiro como se escrito pela conta que o restaura (o autor identifica-se pelo email).
     */
    private function signedBy(UploadedFile $file, User $actor, ?callable $also = null): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-perfil-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);

        foreach (['accompaniments' => 'professional_email', 'student_pedagogical_profiles' => 'author_email'] as $collection => $field) {
            foreach ($json[$collection] as &$row) {
                $row[$field] = $actor->email;
            }
            unset($row);
        }

        $zip->addFromString('backup-lapis.json', (string) json_encode($also === null ? $json : $also($json)));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function upload(Organization $organization, User $actor, UploadedFile $file): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actAs($actor, $organization)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function planFor(DataImport $import, User $actor, Organization $organization): array
    {
        return $this->inTenant($organization, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor, []));
    }

    /** @return array{User, Organization} */
    private function freshPersonal(): array
    {
        $actor = User::factory()->create(['email' => 'destino-perfil@example.test']);
        $this->grantAccompaniment($actor->personalOrganization());

        return [$actor, $actor->personalOrganization()];
    }

    #[Test]
    public function the_export_carries_the_profiles_of_the_class_and_of_the_accompanied_student(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));

        $this->assertGreaterThanOrEqual(39, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(BackupSchemaCompatibility::CURRENT, $backup['schema_version']);
        $this->assertContains('student_pedagogical_profiles', $backup['capabilities']);
        $this->assertCount(2, $backup['student_pedagogical_profiles']);

        $rows = collect($backup['student_pedagogical_profiles'])->keyBy('student_ulid');
        $row = $rows[$this->pupil->ulid];
        $this->assertSame([
            'ulid', 'student_ulid', 'author_email', 'interests', 'interests_updated_at', 'strengths', 'strengths_updated_at', 'activities_updated_at', 'activities',
        ], array_keys($row));
        $this->assertSame('INTERESSES-DA-TURMA', $row['interests']);
        $this->assertNull($row['strengths']);
        $this->assertSame([['ulid', 'kind', 'label', 'weekday', 'starts_at', 'ends_at', 'note']], [array_keys($row['activities'][0])]);
        $this->assertSame('extracurricular', $row['activities'][0]['kind']);
        $this->assertSame('17:00', $row['activities'][0]['starts_at']);
        $this->assertSame('POTENCIALIDADES-DO-ACOMPANHADO', $rows[$this->accompanied->ulid]['strengths']);
    }

    #[Test]
    public function an_institution_export_carries_only_the_parts_the_exporter_wrote_last(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $teacher = $this->plainUser('Professora Fictícia');
        $colleague = $this->plainUser('Colega Fictício');
        $school = $this->institution($head, [$teacher, $colleague]);
        $class = $this->makeClass($school, '9.º C', [$teacher->id => 'owner', $colleague->id => 'co_teacher']);
        $student = $this->enrolled($school, $class, 'Aluno Fictício Escola', number: 1);

        $this->saveProfile($teacher, $school, $student, ['interests' => 'INTERESSES-DA-PROFESSORA', 'activities' => [['label' => 'ATIVIDADE-DA-PROFESSORA']]]);
        $activity = StudentExternalActivity::withoutGlobalScope('organization')->where('organization_id', $school->id)->sole();
        $this->saveProfile($colleague, $school, $student, ['interests' => 'INTERESSES-DA-PROFESSORA', 'strengths' => 'POTENCIALIDADES-DO-COLEGA', 'activities' => [['ulid' => $activity->ulid, 'label' => 'ATIVIDADE-DA-PROFESSORA']]]);

        $rows = $this->backupJson($this->backupUpload($colleague, $school))['student_pedagogical_profiles'];
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['interests']);
        $this->assertSame('POTENCIALIDADES-DO-COLEGA', $rows[0]['strengths']);
        $this->assertSame([], $rows[0]['activities']);
    }

    #[Test]
    public function the_same_account_restores_them_and_twice_never_duplicates(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor);

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(2, $plan['counts']['student_pedagogical_profiles']['new']);
        $this->assertStringNotContainsString('INTERESSES-DA-TURMA', (string) json_encode($plan['rows']['student_pedagogical_profiles'], JSON_UNESCAPED_UNICODE));

        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $import->fresh()->summary['student_pedagogical_profiles_created']);

        $this->inTenant($destination, function () use ($actor): void {
            $profiles = StudentPedagogicalProfile::query()->with(['activities', 'student'])->get();
            $this->assertCount(2, $profiles);

            $class = $profiles->firstWhere('interests', 'INTERESSES-DA-TURMA');
            $this->assertNotNull($class);
            $this->assertSame((int) $actor->id, (int) $class->interests_updated_by);
            $this->assertNull($class->strengths_updated_by);
            $this->assertSame('ATIVIDADE-DA-TURMA', $class->activities->sole()->label);
            $this->assertSame('NOTA-DA-TURMA', $class->activities->sole()->note);
            $this->assertSame(2, $class->activities->sole()->weekday);

            $accompanied = $profiles->firstWhere('strengths', 'POTENCIALIDADES-DO-ACOMPANHADO');
            $this->assertNotNull($accompanied);
            $this->assertSame(0, (int) $accompanied->lock_version);

            // Cada perfil no seu aluno, e os alunos são os do destino.
            $this->assertSame(2, $profiles->pluck('student_id')->unique()->count());
            $this->assertTrue($profiles->every(fn (StudentPedagogicalProfile $profile): bool => (int) $profile->student->organization_id === (int) $profile->organization_id));

            // No destino, cifrado como na origem.
            $raw = (string) json_encode([DB::table('student_pedagogical_profiles')->get()->all(), DB::table('student_external_activities')->get()->all()]);
            $this->assertStringNotContainsString('INTERESSES-DA-TURMA', $raw);
            $this->assertStringNotContainsString('NOTA-DA-TURMA', $raw);
        });

        $second = $this->upload($destination, $actor, $file);
        $counts = $this->planFor($second, $actor, $destination)['counts']['student_pedagogical_profiles'];
        $this->assertSame(0, $counts['new'] ?? 0);
        $this->assertSame(2, $counts['existing']);
    }

    #[Test]
    public function into_the_same_organization_the_existing_profile_stays_as_it_is(): void
    {
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $this->owner);
        $this->saveProfile($this->owner, $this->personal, $this->pupil, ['interests' => 'INTERESSES-MUDADOS']);

        $import = $this->upload($this->personal, $this->owner, $file);
        $this->assertSame(2, $this->planFor($import, $this->owner, $this->personal)['counts']['student_pedagogical_profiles']['existing']);

        $this->actAs($this->owner, $this->personal)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(2, StudentPedagogicalProfile::withoutGlobalScope('organization')->count());
        $this->assertSame('INTERESSES-MUDADOS', $this->inTenant($this->personal, fn () => StudentPedagogicalProfile::query()->where('student_id', $this->pupil->id)->value('interests')));
        // A gravação acima tirou a atividade; o restauro não a devolve por cima do perfil que lá está.
        $this->assertSame(0, StudentExternalActivity::withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function a_profile_written_by_another_account_is_not_restored(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            $json['student_pedagogical_profiles'][0]['author_email'] = 'outra-conta@example.test';

            return $json;
        });

        $counts = $this->planFor($this->upload($destination, $actor, $file), $actor, $destination)['counts']['student_pedagogical_profiles'];

        $this->assertSame(1, $counts['invalid']);
        $this->assertSame(1, $counts['new']);
    }

    #[Test]
    public function an_activity_of_another_kind_in_the_file_is_dropped_with_an_issue(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            foreach ($json['student_pedagogical_profiles'] as &$row) {
                foreach ($row['activities'] as &$activity) {
                    $activity['kind'] = 'technical_intervention';
                }
                unset($activity);
            }
            unset($row);

            return $json;
        });

        $import = $this->upload($destination, $actor, $file);
        $issues = collect($import->canonical_snapshot['validation_issues'] ?? [])->where('domain', 'student_pedagogical_profiles');
        $this->assertCount(1, $issues);

        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, StudentExternalActivity::withoutGlobalScope('organization')->where('organization_id', $destination->id)->count());
    }

    #[Test]
    public function into_an_institution_none_is_restored(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->owner]);

        $plan = $this->planFor($this->upload($school, $head, $file), $head, $school);

        $this->assertSame(2, $plan['counts']['student_pedagogical_profiles']['unsupported']);
        $this->assertStringContainsString('instituição', (string) $plan['rows']['student_pedagogical_profiles'][0]['reason']);
    }

    #[Test]
    public function an_older_file_without_the_collection_restores_as_before(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $older = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            unset($json['student_pedagogical_profiles']);
            $json['schema_version'] = 38;
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['student_pedagogical_profiles']));

            return $json;
        });

        $import = $this->upload($destination, $actor, $older);
        $plan = $this->planFor($import, $actor, $destination);

        $this->assertSame([], $plan['rows']['student_pedagogical_profiles']);
        $this->assertTrue($plan['can_confirm']);

        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, $import->fresh()->summary['student_pedagogical_profiles_created']);
    }

    #[Test]
    public function closing_a_personal_account_removes_its_profiles_and_an_institution_keeps_them(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $leaving = User::factory()->create(['name' => 'Professora Que Sai']);
        $school = $this->institution($head, [$leaving]);
        $class = $this->makeClass($school, '9.º C', [$leaving->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluno Fictício Escola', number: 1);
        $this->saveProfile($leaving, $school, $student, ['interests' => 'INTERESSES-DA-ESCOLA', 'activities' => [['label' => 'Coro']]]);

        $removed = app(AnonymiseClosedAccount::class)->execute($this->owner);
        $this->assertSame(2, $removed['pedagogical_profiles']);
        $this->assertSame(0, StudentPedagogicalProfile::withoutGlobalScope('organization')->where('organization_id', $this->personal->id)->count());
        $this->assertSame(0, StudentExternalActivity::withoutGlobalScope('organization')->where('organization_id', $this->personal->id)->count());

        $removed = app(AnonymiseClosedAccount::class)->execute($leaving);
        $this->assertSame(0, $removed['pedagogical_profiles']);
        $this->assertSame('INTERESSES-DA-ESCOLA', $this->inTenant($school, fn () => StudentPedagogicalProfile::query()->sole()->interests));
        $this->assertSame(1, StudentExternalActivity::withoutGlobalScope('organization')->where('organization_id', $school->id)->count());
    }
}
