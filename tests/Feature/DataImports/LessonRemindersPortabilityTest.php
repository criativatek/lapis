<?php

namespace Tests\Feature\DataImports;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AcademicYear;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Lesson;
use App\Models\LessonPlan;
use App\Models\LessonReminder;
use App\Models\LessonStatus;
use App\Models\LessonSummary;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * Issue #76, parte 2 — schema v24: os lembretes pessoais das aulas na
 * exportação pessoal e no restauro. A exportação de um professor leva SÓ os seus
 * lembretes (nunca os de um colega da turma nem os legados sem titular), e no
 * restauro o titular é sempre a conta que importa. Exportação e importação
 * REAIS, como nos outros testes de portabilidade.
 */
class LessonRemindersPortabilityTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    private const MINE_WITH_SUMMARY = 'SENTINELA-MEU-COM-SUMARIO-A1';

    private const MINE_WITHOUT_SUMMARY = 'SENTINELA-MEU-SEM-SUMARIO-A2';

    private const COLLEAGUE = 'SENTINELA-COLEGA-B2';

    private const LEGACY = 'SENTINELA-LEGADO-SEM-TITULAR-C3';

    private User $teacher;

    private User $colleague;

    private Organization $organization;

    private SchoolClass $class;

    private Lesson $withSummary;

    private Lesson $withoutSummary;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->teacher = User::factory()->create();
        $this->colleague = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->scenario();
    }

    private function inOrganization(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    private function scenario(): void
    {
        $this->inOrganization($this->organization, function (): void {
            $this->organization->members()->attach($this->colleague, ['joined_at' => now()]);

            $year = AcademicYear::factory()->recycle($this->organization)->create([
                'label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31',
            ]);
            $subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Matemática']);
            $this->class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º Lembretes',
            ]);
            $this->class->teachers()->attach($this->teacher, ['role' => 'owner']);
            $this->class->teachers()->attach($this->colleague, ['role' => 'co_teacher']);

            $this->withSummary = Lesson::create([
                'class_id' => $this->class->id, 'starts_at' => '2025-10-02 09:00:00', 'ends_at' => '2025-10-02 10:00:00',
                'lesson_number' => 1, 'status' => LessonStatus::Taught, 'created_by' => $this->teacher->id,
            ]);
            LessonSummary::create(['lesson_id' => $this->withSummary->id, 'content' => 'Introdução às frações.']);

            $this->withoutSummary = Lesson::create([
                'class_id' => $this->class->id, 'starts_at' => '2025-10-09 09:00:00', 'ends_at' => '2025-10-09 10:00:00',
                'lesson_number' => 2, 'status' => LessonStatus::Preparation, 'created_by' => $this->teacher->id,
            ]);

            $this->remind($this->withSummary, $this->teacher, self::MINE_WITH_SUMMARY, '2025-10-03 11:22:33', '2025-10-04 12:00:00');
            $this->remind($this->withoutSummary, $this->teacher, self::MINE_WITHOUT_SUMMARY, '2025-10-05 08:00:00', '2025-10-05 08:30:00');
            $this->remind($this->withSummary, $this->colleague, self::COLLEAGUE);
            $this->remind($this->withoutSummary, null, self::LEGACY);
        });
    }

    private function remind(Lesson $lesson, ?User $user, string $body, ?string $createdAt = null, ?string $updatedAt = null): LessonReminder
    {
        $reminder = LessonReminder::create(['lesson_id' => $lesson->id, 'user_id' => $user?->id, 'body' => $body]);

        if ($createdAt !== null) {
            $reminder->timestamps = false;
            $reminder->forceFill(['created_at' => $createdAt, 'updated_at' => $updatedAt ?? $createdAt])->save();
        }

        return $reminder->fresh();
    }

    private function backupUpload(User $user, ?Organization $organization = null): UploadedFile
    {
        $organization ??= $this->organization;
        $this->actingAs($user)->withSession(['organization_id' => $organization->id])
            ->post('/data-exports')->assertRedirect();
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
        $copy = tempnam(sys_get_temp_dir(), 'lapis-reminders-backup-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = $mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true));
        $zip->addFromString('backup-lapis.json', (string) json_encode($json));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function uploadInto(Organization $organization, User $actor, UploadedFile $file): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])
            ->post('/data-imports', ['file' => $file])
            ->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->where('requested_by', $actor->id)
            ->latest('id')
            ->firstOrFail();
    }

    private function confirm(Organization $organization, User $actor, DataImport $import): void
    {
        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }

    /**
     * @return array{rows: array<string, array<int, array<string, mixed>>>, counts: array<string, array<string, int>>, can_confirm: bool}
     */
    private function planFor(DataImport $import, User $actor, Organization $organization): array
    {
        return $this->inOrganization($organization, fn (): array => app(BuildImportPlan::class)
            ->build($import->canonical_snapshot ?? [], $organization, $actor, []));
    }

    /** @return list<array<string, mixed>> */
    private function remindersOf(Organization $organization): array
    {
        return $this->inOrganization($organization, fn (): array => LessonReminder::query()->orderBy('id')->get()->map(fn (LessonReminder $reminder): array => [
            'ulid' => $reminder->ulid, 'user_id' => $reminder->user_id, 'body' => $reminder->body,
            'lesson_number' => Lesson::findOrFail($reminder->lesson_id)->lesson_number,
            'created_at' => $reminder->created_at?->toIso8601String(), 'updated_at' => $reminder->updated_at?->toIso8601String(),
        ])->all());
    }

    private function freshDestination(string $email = 'destino-lembretes@example.test'): array
    {
        $actor = User::factory()->create(['email' => $email]);

        return [$actor, $actor->personalOrganization()];
    }

    // ------------------------------------------------------------- exportação

    #[Test]
    public function the_export_carries_only_the_exporters_own_reminders_with_the_documented_shape(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->teacher));

        $this->assertSame(BackupSchemaCompatibility::CURRENT, $backup['schema_version']);
        $this->assertContains('lesson_reminders', $backup['capabilities']);

        $rows = collect($backup['lesson_reminders'])->keyBy('body');
        $this->assertEqualsCanonicalizing([self::MINE_WITH_SUMMARY, self::MINE_WITHOUT_SUMMARY], $rows->keys()->all());

        $row = $rows[self::MINE_WITH_SUMMARY];
        $this->assertSame(['ulid', 'lesson_ulid', 'body', 'owner_email', 'created_at', 'updated_at'], array_keys($row));
        $this->assertSame($this->teacher->email, $row['owner_email']);
        $this->assertSame($this->withSummary->ulid, $row['lesson_ulid']);
        $this->assertSame($this->withoutSummary->ulid, $rows[self::MINE_WITHOUT_SUMMARY]['lesson_ulid']);

        // O sumário já não leva a coluna obsoleta.
        $this->assertNotEmpty($backup['lesson_summaries']);
        foreach ($backup['lesson_summaries'] as $summary) {
            $this->assertArrayNotHasKey('private_notes', $summary);
        }
    }

    #[Test]
    public function no_file_of_the_export_contains_a_colleagues_reminder_or_a_legacy_one(): void
    {
        $file = $this->backupUpload($this->teacher);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $scanned = 0;
        $blobs = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            $bytes = (string) $zip->getFromIndex($index);
            $blobs[] = $bytes;
            $scanned++;

            // O XLSX é outro zip: abre-se e varre-se também.
            if (str_ends_with($name, '.xlsx')) {
                $inner = tempnam(sys_get_temp_dir(), 'lapis-reminders-xlsx-');
                file_put_contents($inner, $bytes);
                $xlsx = new ZipArchive;
                $this->assertTrue($xlsx->open($inner));
                for ($i = 0; $i < $xlsx->numFiles; $i++) {
                    $blobs[] = (string) $xlsx->getFromIndex($i);
                    $scanned++;
                }
                $xlsx->close();
                @unlink($inner);
            }
        }
        $zip->close();

        $this->assertGreaterThan(5, $scanned);
        $all = implode("\n", $blobs);
        $this->assertStringContainsString(self::MINE_WITH_SUMMARY, $all, 'O próprio lembrete viaja no backup técnico.');
        $this->assertStringNotContainsString(self::COLLEAGUE, $all);
        $this->assertStringNotContainsString(self::LEGACY, $all);
    }

    #[Test]
    public function a_colleagues_export_carries_the_colleagues_reminder_and_not_the_teachers(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->colleague));

        $this->assertSame([self::COLLEAGUE], collect($backup['lesson_reminders'])->pluck('body')->all());
        $this->assertSame($this->colleague->email, $backup['lesson_reminders'][0]['owner_email']);
        $this->assertStringNotContainsString(self::MINE_WITH_SUMMARY, (string) json_encode($backup));
    }

    // -------------------------------------------------------------- restauro

    #[Test]
    public function the_reminders_round_trip_into_a_fresh_organization_owned_by_the_account_that_imports(): void
    {
        $backup = $this->backupUpload($this->teacher);
        [$actor, $destination] = $this->freshDestination();

        $import = $this->uploadInto($destination, $actor, $backup);
        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(2, $plan['counts']['lesson_reminders']['new']);

        $this->confirm($destination, $actor, $import);

        $restored = collect($this->remindersOf($destination));
        $this->assertCount(2, $restored);
        $this->assertSame([$actor->id], $restored->pluck('user_id')->unique()->all());
        $this->assertEqualsCanonicalizing(
            [self::MINE_WITH_SUMMARY, self::MINE_WITHOUT_SUMMARY],
            $restored->pluck('body')->all(),
        );

        $first = $restored->firstWhere('body', self::MINE_WITH_SUMMARY);
        $this->assertSame(1, $first['lesson_number']);
        $this->assertSame('2025-10-03', substr((string) $first['created_at'], 0, 10));
        $this->assertSame(
            $this->remindersOf($this->organization)[0]['created_at'],
            $first['created_at'],
            'As datas são preservadas.',
        );
        $this->assertSame(
            $this->remindersOf($this->organization)[0]['updated_at'],
            $first['updated_at'],
        );

        // O que é de um colega ou do legado nunca existiu no destino.
        $this->assertSame(0, $this->inOrganization($destination, fn (): int => LessonReminder::where('body', self::COLLEAGUE)->count()));
        $this->assertSame(2, $import->fresh()->summary['lesson_reminders_created']);
    }

    #[Test]
    public function an_owner_email_inside_the_file_never_selects_another_account(): void
    {
        $backup = $this->backupUpload($this->teacher);
        [$actor, $destination] = $this->freshDestination();
        $member = User::factory()->create(['email' => 'membro-destino@example.test']);
        $destination->members()->attach($member, ['joined_at' => now()]);

        $tampered = $this->rewriteBackup($backup, function (array $json) use ($member): array {
            foreach ($json['lesson_reminders'] as $index => $row) {
                $json['lesson_reminders'][$index]['owner_email'] = $member->email;
                $json['lesson_reminders'][$index]['user_id'] = $member->id;
            }

            return $json;
        });

        $import = $this->uploadInto($destination, $actor, $tampered);
        $this->confirm($destination, $actor, $import);

        $owners = collect($this->remindersOf($destination))->pluck('user_id')->unique()->all();
        $this->assertSame([$actor->id], $owners);
        $this->assertNotContains(null, $owners);
    }

    #[Test]
    public function reimporting_the_same_backup_is_existing_and_a_different_text_is_a_conflict_that_never_replaces(): void
    {
        $backup = $this->backupUpload($this->teacher);

        $import = $this->uploadInto($this->organization, $this->teacher, $backup);
        $plan = $this->planFor($import, $this->teacher, $this->organization);
        $this->assertSame(2, $plan['counts']['lesson_reminders']['existing']);
        $this->assertSame(0, $plan['counts']['lesson_reminders']['new']);

        $before = $this->remindersOf($this->organization);
        $this->confirm($this->organization, $this->teacher, $import);
        $this->assertSame($before, $this->remindersOf($this->organization), 'Nada duplicado nem alterado.');

        // O mesmo lembrete (mesmo ulid) com outro texto no ficheiro: conflito.
        $diverging = $this->rewriteBackup($backup, function (array $json): array {
            foreach ($json['lesson_reminders'] as $index => $row) {
                if ($row['body'] === self::MINE_WITH_SUMMARY) {
                    $json['lesson_reminders'][$index]['body'] = 'TEXTO-DIVERGENTE';
                }
            }

            return $json;
        });

        $second = $this->uploadInto($this->organization, $this->teacher, $diverging);
        $plan = $this->planFor($second, $this->teacher, $this->organization);
        $this->assertSame(1, $plan['counts']['lesson_reminders']['conflict']);
        $this->assertSame(1, $plan['counts']['lesson_reminders']['existing']);
        $this->assertStringNotContainsString('TEXTO-DIVERGENTE', (string) json_encode(
            collect($plan['rows']['lesson_reminders'])->where('classification', 'conflict')->all(),
        ), 'O motivo é fixo e não repete o texto.');

        $this->confirm($this->organization, $this->teacher, $second);
        $this->assertSame($before, $this->remindersOf($this->organization));
        $this->assertSame(0, $this->inOrganization($this->organization, fn (): int => LessonReminder::where('body', 'TEXTO-DIVERGENTE')->count()));

        // Os do colega e o legado continuam exatamente onde estavam.
        $this->assertSame(1, $this->inOrganization($this->organization, fn (): int => LessonReminder::where('body', self::COLLEAGUE)->where('user_id', $this->colleague->id)->count()));
        $this->assertSame(1, $this->inOrganization($this->organization, fn (): int => LessonReminder::where('body', self::LEGACY)->whereNull('user_id')->count()));
    }

    #[Test]
    public function a_reminder_whose_ulid_the_destination_holds_for_another_owner_is_a_conflict_with_no_text(): void
    {
        $backup = $this->backupUpload($this->teacher);
        $colleagueReminderUlid = $this->inOrganization($this->organization, fn (): string => LessonReminder::where('body', self::COLLEAGUE)->firstOrFail()->ulid);

        $tampered = $this->rewriteBackup($backup, function (array $json) use ($colleagueReminderUlid): array {
            $json['lesson_reminders'][0]['ulid'] = $colleagueReminderUlid;

            return $json;
        });

        $import = $this->uploadInto($this->organization, $this->teacher, $tampered);
        $plan = $this->planFor($import, $this->teacher, $this->organization);

        $this->assertSame(1, $plan['counts']['lesson_reminders']['conflict']);
        $this->assertStringNotContainsString(self::COLLEAGUE, (string) json_encode($plan['rows']['lesson_reminders']));
    }

    #[Test]
    public function a_file_never_leaves_a_reminder_on_a_lesson_of_a_class_the_actor_does_not_teach(): void
    {
        // Ficheiro forjado: lembretes com identidade NOVA, apontados às aulas
        // (reais) de uma turma alheia.
        $backup = $this->rewriteBackup($this->backupUpload($this->teacher), function (array $json): array {
            foreach ($json['lesson_reminders'] as $index => $row) {
                $json['lesson_reminders'][$index]['ulid'] = strtolower((string) Str::ulid());
            }

            return $json;
        });

        // Membro da mesma organização, que NÃO leciona a turma: as aulas
        // existem (o ulid resolve), mas não são dele.
        $outsider = User::factory()->create();
        $this->organization->members()->attach($outsider, ['joined_at' => now()]);

        $import = $this->uploadInto($this->organization, $outsider, $backup);
        $plan = $this->planFor($import, $outsider, $this->organization);

        $this->assertSame(0, $plan['counts']['lesson_reminders']['new']);
        $this->assertSame(2, $plan['counts']['lesson_reminders']['invalid']);

        if ($plan['can_confirm']) {
            $this->confirm($this->organization, $outsider, $import);
        }

        $this->assertSame(0, $this->inOrganization($this->organization, fn (): int => LessonReminder::where('user_id', $outsider->id)->count()));
        $this->assertSame(4, $this->inOrganization($this->organization, fn (): int => LessonReminder::count()), 'Os lembretes que lá estavam não mudam.');
    }

    #[Test]
    public function a_legacy_private_paragraph_inside_a_pending_plan_never_travels_in_the_export(): void
    {
        $this->inOrganization($this->organization, function (): void {
            LessonPlan::create([
                'lesson_id' => $this->withoutSummary->id, 'created_by' => $this->colleague->id,
                'planned_summary' => 'Plano partilhado da aula.

Notas privadas: SENTINELA-PLANO-LEGADO',
            ]);
            // Um plano que era SÓ notas privadas: não sobra nada para exportar.
            LessonPlan::create([
                'lesson_id' => $this->withSummary->id, 'created_by' => $this->colleague->id,
                'planned_summary' => 'Notas privadas: SENTINELA-PLANO-SO-NOTAS',
            ]);
        });

        $upload = $this->backupUpload($this->teacher);
        $json = $this->backupJson($upload);

        $this->assertSame(['Plano partilhado da aula.'], array_column($json['lesson_plans'], 'planned_summary'));
        $this->assertStringNotContainsString('SENTINELA-PLANO', (string) file_get_contents($upload->getPathname()));
        $this->assertStringNotContainsString('SENTINELA-PLANO', (string) json_encode($json));
    }

    #[Test]
    public function closing_an_account_removes_that_accounts_reminders_and_nobody_elses(): void
    {
        $removed = app(AnonymiseClosedAccount::class)->execute($this->colleague);

        $this->assertSame(1, $removed['lesson_reminders']);
        $this->assertDatabaseMissing('lesson_reminders', ['body' => self::COLLEAGUE]);
        $this->assertDatabaseHas('lesson_reminders', ['body' => self::MINE_WITH_SUMMARY, 'user_id' => $this->teacher->id]);
        $this->assertDatabaseHas('lesson_reminders', ['body' => self::LEGACY, 'user_id' => null]);
    }

    // ------------------------------------------------------ backups antigos

    #[Test]
    public function a_v23_backup_converts_the_summary_private_notes_into_a_reminder_of_the_actor(): void
    {
        $backup = $this->backupUpload($this->teacher);
        [$actor, $destination] = $this->freshDestination();

        $legacy = $this->rewriteBackup($backup, function (array $json): array {
            $json['schema_version'] = 23;
            unset($json['lesson_reminders']);
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['lesson_reminders']));
            $json['lesson_summaries'][0]['private_notes'] = 'NOTA-ANTIGA-DO-SUMARIO';

            return $json;
        });

        $import = $this->uploadInto($destination, $actor, $legacy);
        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(1, $plan['counts']['lesson_reminders']['new']);

        $this->confirm($destination, $actor, $import);

        $restored = $this->remindersOf($destination);
        $this->assertCount(1, $restored);
        $this->assertSame([$actor->id, 'NOTA-ANTIGA-DO-SUMARIO', 1], [$restored[0]['user_id'], $restored[0]['body'], $restored[0]['lesson_number']]);

        $this->inOrganization($destination, function (): void {
            $this->assertSame(1, LessonSummary::count());
            $this->assertSame(0, LessonSummary::whereNotNull('private_notes')->count(), 'A coluna obsoleta nunca é escrita.');
        });
    }

    #[Test]
    public function a_legacy_note_never_replaces_a_different_reminder_the_actor_already_has_and_reports_a_conflict(): void
    {
        // O destino é esta mesma organização: a aula existe e o sumário foi
        // apagado, portanto o do ficheiro é `new` sobre uma aula `existing`.
        $backup = $this->backupUpload($this->teacher);
        $this->inOrganization($this->organization, fn () => LessonSummary::where('lesson_id', $this->withSummary->id)->delete());

        $legacy = $this->rewriteBackup($backup, function (array $json): array {
            $json['schema_version'] = 23;
            unset($json['lesson_reminders']);
            $json['lesson_summaries'][0]['private_notes'] = 'NOTA-ANTIGA-DIFERENTE';

            return $json;
        });

        $import = $this->uploadInto($this->organization, $this->teacher, $legacy);
        $plan = $this->planFor($import, $this->teacher, $this->organization);
        $this->assertSame(1, $plan['counts']['lesson_reminders']['conflict']);

        $before = $this->remindersOf($this->organization);
        $this->confirm($this->organization, $this->teacher, $import);

        $this->assertSame($before, $this->remindersOf($this->organization));
        $this->assertSame(1, $this->inOrganization($this->organization, fn (): int => LessonSummary::where('lesson_id', $this->withSummary->id)->count()), 'O sumário é restaurado.');
    }

    #[Test]
    public function an_old_backup_without_any_private_notes_creates_no_reminders(): void
    {
        $backup = $this->backupUpload($this->teacher);
        [$actor, $destination] = $this->freshDestination();

        $legacy = $this->rewriteBackup($backup, function (array $json): array {
            $json['schema_version'] = 22;
            unset($json['lesson_reminders']);

            return $json;
        });

        $import = $this->uploadInto($destination, $actor, $legacy);
        $this->confirm($destination, $actor, $import);

        $this->assertSame([], $this->remindersOf($destination));
    }

    // -------------------------------------------------------------- validador

    #[Test]
    public function malformed_rows_become_issues_unknown_keys_are_dropped_and_the_rest_still_imports(): void
    {
        $backup = $this->backupUpload($this->teacher);
        [$actor, $destination] = $this->freshDestination();

        $tampered = $this->rewriteBackup($backup, function (array $json): array {
            $good = collect($json['lesson_reminders'])->firstWhere('body', self::MINE_WITH_SUMMARY);

            $badUlid = $good;
            $badUlid['ulid'] = 'not-a-ulid';

            $noLesson = $good;
            $noLesson['ulid'] = (string) Str::ulid();
            unset($noLesson['lesson_ulid']);

            $emptyBody = $good;
            $emptyBody['ulid'] = (string) Str::ulid();
            $emptyBody['body'] = '   ';

            $tooLong = $good;
            $tooLong['ulid'] = (string) Str::ulid();
            $tooLong['body'] = str_repeat('x', 16001);

            $tooManyBytes = $good;
            $tooManyBytes['ulid'] = (string) Str::ulid();
            $tooManyBytes['body'] = str_repeat('é', 16000);
            $tooManyBytes['lesson_ulid'] = $this->withoutSummary->ulid;

            $badDate = $good;
            $badDate['ulid'] = (string) Str::ulid();
            $badDate['created_at'] = 12345;

            $duplicateLesson = $good;
            $duplicateLesson['ulid'] = (string) Str::ulid();

            $outsideBackup = $good;
            $outsideBackup['ulid'] = (string) Str::ulid();
            $outsideBackup['lesson_ulid'] = (string) Str::ulid();

            $extra = $good;
            $extra['user_id'] = 999;
            $extra['organization_id'] = 999;
            $extra['id'] = 1;

            $json['lesson_reminders'] = [$extra, $badUlid, $noLesson, $emptyBody, $tooLong, $tooManyBytes, $badDate, $duplicateLesson, $outsideBackup];

            return $json;
        });

        $import = $this->uploadInto($destination, $actor, $tampered);

        $snapshotRows = $import->canonical_snapshot['lesson_reminders'];
        // `tooManyBytes` tem 16 000 carateres mas 32 000 bytes: cabe em TEXT. Só o excesso de
        // carateres, a falta de campos, o texto vazio e a data inválida são recusados.
        // O JSON do MySQL reordena as chaves: compara-se o conjunto, não a ordem.
        $this->assertEqualsCanonicalizing(['ulid', 'lesson_ulid', 'body', 'owner_email', 'created_at', 'updated_at'], array_keys($snapshotRows[0]));
        $this->assertCount(3, $snapshotRows, 'a linha boa, a de 16 000 carateres acentuados e a que aponta para uma aula fora do ficheiro');

        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(2, $plan['counts']['lesson_reminders']['new']);
        $this->assertSame(1, $plan['counts']['lesson_reminders']['invalid']);
        // Mais as linhas recusadas pelo validador, em «Pontos a rever» (quando as há).
        $reasons = (string) json_encode($import->fresh()->canonical_snapshot);
        $this->assertStringNotContainsString('user_id', $reasons);

        $this->confirm($destination, $actor, $import);
        $this->assertCount(2, $this->remindersOf($destination));
        $this->assertSame([$actor->id], collect($this->remindersOf($destination))->pluck('user_id')->unique()->all());
    }

    #[Test]
    public function a_backup_older_than_v24_without_the_collection_is_read_as_an_empty_list(): void
    {
        $this->assertSame(BackupSchemaCompatibility::LegacyCompatible, BackupSchemaCompatibility::for(23));
        $this->assertSame(BackupSchemaCompatibility::UnsupportedNewer, BackupSchemaCompatibility::for(BackupSchemaCompatibility::CURRENT + 1));
    }
}
