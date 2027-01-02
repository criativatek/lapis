<?php

namespace Tests\Feature\Accompaniment;

use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Organization;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Services\Import\Backup\SupportParticipantsVerdict;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Os apoios e o diário na exportação pessoal e no restauro (E13, incremento D,
 * esquema v34). A exportação leva SÓ o que o autor escreveu; o restauro numa
 * conta pessoal devolve-o à mesma conta (com os alunos sem turma que o apoio
 * levava); numa instituição, as linhas com alunos NÃO se restauram. Exportação
 * e importação REAIS. Um ficheiro v33 (sem nada disto) restaura-se como antes.
 */
class SupportPortabilityTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private Student $ofClass;

    private Student $alone;

    private TimetableActivity $support;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $class = $this->makeClass($this->personal, '7.º A', [$this->owner->id => 'owner']);
        $this->ofClass = $this->enrolled($this->personal, $class, 'Aluno Fictício da Turma', number: 1);
        $this->alone = $this->unenrolled($this->personal, 'X. Y.');
        $this->accompany($this->personal, $this->alone, $this->owner, $this->owner);

        $this->support = $this->support($this->owner, $this->personal, ['location' => 'Sala 12', 'title' => 'Apoio exportado']);
        $this->join($this->personal, $this->support, $this->ofClass);
        $this->join($this->personal, $this->support, $this->alone, '2026-10-01', '2026-12-18');

        $this->saveSession($this->owner, $this->personal, $this->support, '2026-10-13', 'done', [
            'summary' => 'SUMARIO-EXPORTADO', 'next_steps' => 'PASSOS-EXPORTADOS', 'duration_minutes' => 30,
            'participants' => [
                ['student' => $this->ofClass->ulid, 'observation' => 'OBS-EXPORTADA', 'share' => true],
                ['student' => $this->alone->ulid, 'presence' => 'partial'],
            ],
        ])->assertSessionHasNoErrors();

        $this->saveSession($this->owner, $this->personal, $this->support, '2026-10-06', 'not_held', [
            'not_held_reason' => 'teacher_absent',
            'reschedule' => ['date' => '2026-10-07', 'starts_at' => '14:00', 'ends_at' => '14:45'],
        ])->assertSessionHasNoErrors();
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
        $copy = tempnam(sys_get_temp_dir(), 'lapis-supports-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $zip->addFromString('backup-lapis.json', (string) json_encode($mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true))));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function upload(Organization $organization, User $actor, UploadedFile $file): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_history')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actAs($actor, $organization)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();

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
    private function freshPersonal(string $email = 'destino-apoios@example.test'): array
    {
        $actor = User::factory()->create(['email' => $email]);
        $this->grantAccompaniment($actor->personalOrganization());

        return [$actor, $actor->personalOrganization()];
    }

    /**
     * O ficheiro, com o exportador trocado pela conta de destino (o autor identifica-se pelo email).
     */
    private function fileFor(User $actor): UploadedFile
    {
        return $this->rewriteBackup($this->backupUpload($this->owner, $this->personal), function (array $json) use ($actor): array {
            foreach (['timetable_activities', 'timetable_activity_occurrences'] as $key) {
                foreach ($json[$key] as &$row) {
                    $row['author_email'] = $actor->email;
                }
            }

            foreach ($json['accompaniments'] as &$row) {
                $row['professional_email'] = $actor->email;
            }

            return $json;
        });
    }

    // ------------------------------------------------------------- exportação

    #[Test]
    public function the_export_is_schema_35_and_carries_the_supports_and_the_diary_of_the_exporter_only(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));

        $this->assertSame(63, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(63, $backup['schema_version']);

        $activity = $backup['timetable_activities'][0];
        $this->assertSame('group_support', $activity['modality']);
        $this->assertSame('Sala 12', $activity['location']);
        $this->assertCount(2, $activity['participants']);
        $this->assertSame(['student', 'starts_on', 'ends_on'], array_keys($activity['participants'][0]));
        $this->assertSame(['ulid', 'pseudonym_code', 'display_name', 'birth_date'], array_keys($activity['participants'][0]['student']));

        $done = collect($backup['timetable_activity_occurrences'])->firstWhere('occurs_on', '2026-10-13');
        $this->assertSame(30, $done['duration_minutes']);
        $this->assertSame('PASSOS-EXPORTADOS', $done['next_steps']);
        $this->assertSame(['student', 'presence', 'observation', 'share'], array_keys($done['participants'][0]));
        $this->assertSame('OBS-EXPORTADA', collect($done['participants'])->firstWhere('presence', 'present')['observation']);

        $moved = collect($backup['timetable_activity_occurrences'])->firstWhere('occurs_on', '2026-10-07');
        $this->assertNotNull($moved['rescheduled_from_ulid']);

        foreach (['id', 'organization_id', 'user_id', 'student_id', 'timetable_activity_id'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $done);
            $this->assertArrayNotHasKey($forbidden, $done['participants'][0]);
        }

        // Um colega que escreveu outra coisa nunca viaja neste ficheiro.
        $colleague = User::factory()->create();
        $this->assertSame([], $this->backupJson($this->backupUpload($colleague, $colleague->personalOrganization()))['timetable_activities']);
    }

    // --------------------------------------------------------- restauro pessoal

    #[Test]
    public function a_personal_account_gets_the_supports_the_diary_and_the_students_with_no_class_back(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $import = $this->upload($destination, $actor, $this->fileFor($actor));
        $plan = $this->planFor($import, $actor, $destination);

        // A pré-visualização nunca vê o texto nem a identificação.
        $preview = (string) json_encode([$plan['rows']['timetable_activities'], $plan['rows']['timetable_activity_occurrences']], JSON_UNESCAPED_UNICODE);
        foreach (['SUMARIO-EXPORTADO', 'PASSOS-EXPORTADOS', 'OBS-EXPORTADA', 'Aluno Fictício da Turma', 'X. Y.'] as $secret) {
            $this->assertStringNotContainsString($secret, $preview);
        }

        $this->confirm($destination, $actor, $import);

        $this->inTenant($destination, function () use ($actor): void {
            $activity = TimetableActivity::query()->with('participants.student.identity')->firstOrFail();
            $this->assertSame($actor->id, $activity->user_id);
            $this->assertSame('group_support', $activity->modality->value);
            $this->assertSame('Sala 12', $activity->location);
            $this->assertCount(2, $activity->participants);

            $alone = $activity->participants->first(fn ($participant) => $participant->student->identity?->display_name === 'X. Y.');
            $this->assertNotNull($alone, 'O aluno sem turma voltou com a identificação.');
            $this->assertSame(0, $alone->student->enrollments()->count());
            $this->assertSame('2026-12-18', $alone->ends_on->toDateString());

            $done = TimetableActivitySession::query()->with('participants.student')->whereDate('occurs_on', '2026-10-13')->firstOrFail();
            $this->assertTrue($done->has_participants);
            $this->assertSame('SUMARIO-EXPORTADO', $done->summary);
            $this->assertSame('PASSOS-EXPORTADOS', $done->next_steps);
            $this->assertSame(30, $done->duration_minutes);
            $this->assertSame(['partial', 'present'], $done->participants->pluck('presence')->map->value->sort()->values()->all());
            $this->assertSame('OBS-EXPORTADA', $done->participants->firstWhere('presence.value', 'present')->observation);

            // Cifrado em repouso também no destino.
            $raw = DB::table('timetable_activity_sessions')->where('id', $done->id)->first();
            $this->assertStringNotContainsString('EXPORTADO', (string) $raw->summary);
            $this->assertStringNotContainsString('EXPORTADOS', (string) $raw->next_steps);

            // O reagendamento voltou ligado à original.
            $moved = TimetableActivitySession::query()->whereDate('occurs_on', '2026-10-07')->firstOrFail();
            $original = TimetableActivitySession::query()->whereDate('occurs_on', '2026-10-06')->firstOrFail();
            $this->assertSame($original->id, $moved->rescheduled_from_id);
            $this->assertSame('teacher_absent', $original->not_held_reason->value);
        });

        $this->assertSame(1, $import->fresh()->summary['timetable_activities_created']);
        $this->assertSame(3, $import->fresh()->summary['timetable_activity_occurrences_created']);
    }

    #[Test]
    public function restoring_twice_never_duplicates_and_never_creates_the_students_again(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $file = $this->fileFor($actor);

        $this->confirm($destination, $actor, $this->upload($destination, $actor, $file));
        $students = $this->inTenant($destination, fn () => Student::query()->count());

        $second = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($second, $actor, $destination);
        $this->assertSame(1, $plan['counts']['timetable_activities']['existing']);
        $this->assertSame(0, $plan['counts']['timetable_activities']['new']);
        $this->assertSame(3, $plan['counts']['timetable_activity_occurrences']['existing']);

        $this->confirm($destination, $actor, $second);

        $this->assertSame(1, $this->inTenant($destination, fn () => TimetableActivity::query()->count()));
        $this->assertSame(3, $this->inTenant($destination, fn () => TimetableActivitySession::query()->count()));
        $this->assertSame($students, $this->inTenant($destination, fn () => Student::query()->count()));
    }

    #[Test]
    public function a_v33_file_without_any_of_this_restores_as_before_with_empty_collections(): void
    {
        [$actor, $destination] = $this->freshPersonal();

        $file = $this->rewriteBackup($this->fileFor($actor), function (array $json): array {
            $json['schema_version'] = 33;

            foreach ($json['timetable_activities'] as &$row) {
                unset($row['modality'], $row['location'], $row['participants']);
            }
            unset($row);

            $kept = [];

            foreach ($json['timetable_activity_occurrences'] as $row) {
                if ($row['status'] === 'done') {
                    foreach (['duration_minutes', 'next_steps', 'share_next_steps', 'not_held_reason', 'rescheduled_from_ulid', 'intervention_ulids', 'participants'] as $key) {
                        unset($row[$key]);
                    }

                    $kept[] = $row;
                }
            }

            $json['timetable_activity_occurrences'] = $kept;

            return $json;
        });

        $this->confirm($destination, $actor, $this->upload($destination, $actor, $file));

        $this->inTenant($destination, function (): void {
            $activity = TimetableActivity::query()->withCount('participants')->firstOrFail();
            $this->assertSame(0, $activity->participants_count);
            $this->assertNull($activity->modality);

            $session = TimetableActivitySession::query()->firstOrFail();
            $this->assertFalse($session->has_participants);
            $this->assertSame(0, $session->participants()->count());
        });
    }

    #[Test]
    public function a_malformed_participant_refuses_that_line_and_never_the_file(): void
    {
        [$actor, $destination] = $this->freshPersonal();

        $file = $this->rewriteBackup($this->fileFor($actor), function (array $json): array {
            foreach ($json['timetable_activity_occurrences'] as &$row) {
                if ($row['occurs_on'] === '2026-10-13') {
                    $row['participants'][0]['presence'] = 'inventada';
                }
            }

            return $json;
        });

        $import = $this->upload($destination, $actor, $file);
        $this->confirm($destination, $actor, $import);

        $this->inTenant($destination, function (): void {
            $this->assertSame(1, TimetableActivity::query()->count());
            $this->assertNull(TimetableActivitySession::query()->whereDate('occurs_on', '2026-10-13')->first());
            $this->assertNotNull(TimetableActivitySession::query()->whereDate('occurs_on', '2026-10-06')->first());
        });
    }

    // -------------------------------------------------------------- instituição

    #[Test]
    public function an_institution_does_not_restore_the_lines_that_carry_students(): void
    {
        $head = $this->plainUser('Responsável');
        $school = $this->institution($head);
        $this->subscribeOrganizationTo($school, 'institutional');

        $file = $this->rewriteBackup($this->backupUpload($this->owner, $this->personal), function (array $json) use ($head): array {
            foreach (['timetable_activities', 'timetable_activity_occurrences'] as $key) {
                foreach ($json[$key] as &$row) {
                    $row['author_email'] = $head->email;
                }
            }

            // Uma reunião sem alunos viaja no mesmo ficheiro.
            $json['timetable_activities'][] = [
                'ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FA1', 'author_email' => $head->email, 'kind' => 'meeting', 'title' => 'Reunião',
                'class_ulid' => null, 'day_of_week' => 3, 'starts_at' => '10:00', 'ends_at' => '11:00', 'starts_on' => null, 'ends_on' => null,
                'numbering_enabled' => false, 'numbering_start' => 1, 'modality' => null, 'location' => null, 'participants' => [],
            ];

            return $json;
        });

        $import = $this->upload($school, $head, $file);
        $plan = $this->planFor($import, $head, $school);

        $this->assertSame(1, $plan['counts']['timetable_activities']['unsupported']);
        $this->assertSame(1, $plan['counts']['timetable_activities']['new']);
        $this->assertSame(1, $plan['counts']['timetable_activity_occurrences']['unsupported']);
        $this->assertSame(2, $plan['counts']['timetable_activity_occurrences']['new']);

        $reason = collect($plan['rows']['timetable_activities'])->firstWhere('classification', 'unsupported')['reason'];
        $this->assertStringContainsString('instituição', $reason);

        $this->confirm($school, $head, $import);

        $this->inTenant($school, function (): void {
            // Só a reunião foi escrita; o aluno sem turma do apoio não foi criado (o da turma voltou como sempre).
            $this->assertSame(['Reunião'], TimetableActivity::query()->pluck('title')->all());
            $this->assertSame(1, Student::query()->count());
            $this->assertSame(0, StudentIdentity::query()->where('display_name', 'X. Y.')->count());
            $this->assertSame(0, TimetableActivityParticipant::query()->count());
        });
    }

    #[Test]
    public function a_student_the_restore_cannot_bring_back_refuses_the_line(): void
    {
        $personal = $this->personal;
        $participants = [['student' => ['ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'pseudonym_code' => 'ALU-X', 'display_name' => null], 'starts_on' => '2026-09-14', 'ends_on' => null]];

        $invalid = SupportParticipantsVerdict::check($participants, $personal, collect(['01ARZ3NDEKTSV4RRFFQ69G5FAV' => ['classification' => 'invalid']]));
        $this->assertSame('invalid', $invalid['classification']);

        $this->assertNull(SupportParticipantsVerdict::check($participants, $personal, collect(['01ARZ3NDEKTSV4RRFFQ69G5FAV' => ['classification' => 'new']])));
        $this->assertNull(SupportParticipantsVerdict::check($participants, $personal, collect()));
        $this->assertNull(SupportParticipantsVerdict::check([], $personal, collect()));
    }
}
