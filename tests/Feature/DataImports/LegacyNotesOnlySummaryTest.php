<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicYear;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Lesson;
use App\Models\LessonReminder;
use App\Models\LessonStatus;
use App\Models\LessonSummary;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * Issue #183 — backups ≤v23 whose `lesson_summaries` carry an EMPTY `content`
 * and only a `private_notes`. Before the personal reminders (0.203.0), saving
 * just the private note created exactly that summary, so those files exist.
 * The note becomes a reminder of the account that imports; the empty summary is
 * never created. From v24 on the validator is exactly as strict as before.
 */
class LegacyNotesOnlySummaryTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    private const NOTE = 'NOTA-ANTIGA-SO-NOTA';

    private User $teacher;

    private Organization $organization;

    private Lesson $withSummary;

    private Lesson $notesOnlyLesson;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();

        $this->inOrganization($this->organization, function (): void {
            $year = AcademicYear::factory()->recycle($this->organization)->create([
                'label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31',
            ]);
            $subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Matemática']);
            $class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º Só notas',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            $this->withSummary = Lesson::create([
                'class_id' => $class->id, 'starts_at' => '2025-10-02 09:00:00', 'ends_at' => '2025-10-02 10:00:00',
                'lesson_number' => 1, 'status' => LessonStatus::Taught, 'created_by' => $this->teacher->id,
            ]);
            LessonSummary::create(['lesson_id' => $this->withSummary->id, 'content' => 'Introdução às frações.']);

            $this->notesOnlyLesson = Lesson::create([
                'class_id' => $class->id, 'starts_at' => '2025-10-09 09:00:00', 'ends_at' => '2025-10-09 10:00:00',
                'lesson_number' => 2, 'status' => LessonStatus::Preparation, 'created_by' => $this->teacher->id,
            ]);
        });
    }

    private function inOrganization(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    private function backupUpload(): UploadedFile
    {
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id])
            ->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function rewriteBackup(UploadedFile $file, callable $mutate): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-notes-only-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = $mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true));
        $zip->addFromString('backup-lapis.json', (string) json_encode($json));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    /**
     * The export as an older file would have it: schema version lowered, no
     * `lesson_reminders`, and one summary row with the given content and note
     * for the lesson that has no summary.
     */
    private function legacyBackup(int $schemaVersion, string $content, ?string $note, bool $keepReminders = false): UploadedFile
    {
        return $this->rewriteBackup($this->backupUpload(), function (array $json) use ($schemaVersion, $content, $note, $keepReminders): array {
            $json['schema_version'] = $schemaVersion;

            if (! $keepReminders) {
                unset($json['lesson_reminders']);
                $json['capabilities'] = array_values(array_diff($json['capabilities'] ?? [], ['lesson_reminders']));
            }

            $row = ['ulid' => (string) Str::ulid(), 'lesson_ulid' => $this->notesOnlyLesson->ulid, 'content' => $content];

            if ($note !== null) {
                $row['private_notes'] = $note;
            }

            $json['lesson_summaries'][] = $row;

            return $json;
        });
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

    /** @return list<array{lesson_number: int, user_id: int|null, body: string}> */
    private function remindersOf(Organization $organization): array
    {
        return $this->inOrganization($organization, fn (): array => LessonReminder::query()->orderBy('id')->get()->map(fn (LessonReminder $reminder): array => [
            'lesson_number' => (int) Lesson::findOrFail($reminder->lesson_id)->lesson_number,
            'user_id' => $reminder->user_id,
            'body' => $reminder->body,
        ])->all());
    }

    /** @return array{0: User, 1: Organization} */
    private function freshDestination(string $tag = 'unico'): array
    {
        $actor = User::factory()->create(['email' => "destino-so-notas-{$tag}@example.test"]);

        return [$actor, $actor->personalOrganization()];
    }

    /** @return array<string, array{int}> */
    public static function legacyVersions(): array
    {
        return ['v23' => [23], 'v22' => [22]];
    }

    #[Test]
    #[DataProvider('legacyVersions')]
    public function a_summary_with_only_a_private_note_becomes_one_reminder_and_never_a_summary(int $version): void
    {
        $file = $this->legacyBackup($version, '', self::NOTE);
        [$actor, $destination] = $this->freshDestination();

        $import = $this->uploadInto($destination, $actor, $file);

        $this->assertSame([], $import->canonical_snapshot['validation_issues'] ?? [], 'Nada a rever: a linha é aceite.');

        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(1, $plan['counts']['lesson_reminders']['new']);
        $this->assertSame(1, array_sum($plan['counts']['lesson_summaries']), 'Só o sumário com conteúdo conta nos sumários.');
        $this->assertSame(0, $plan['counts']['lesson_summaries']['invalid']);

        $this->confirm($destination, $actor, $import);

        $this->assertSame([['lesson_number' => 2, 'user_id' => $actor->id, 'body' => self::NOTE]], $this->remindersOf($destination));

        $this->inOrganization($destination, function (): void {
            $this->assertSame(1, LessonSummary::count(), 'Só o sumário com conteúdo; nunca um sumário vazio.');
            $this->assertSame(0, LessonSummary::where('content', '')->count());
            $this->assertSame(0, LessonSummary::whereNotNull('private_notes')->count(), 'A coluna obsoleta nunca é escrita.');

            $notesLesson = Lesson::where('lesson_number', 2)->sole();
            $this->assertNull(LessonSummary::where('lesson_id', $notesLesson->id)->first());
        });
    }

    #[Test]
    public function reimporting_the_same_notes_only_file_is_existing_and_duplicates_nothing(): void
    {
        $file = $this->legacyBackup(23, '', self::NOTE);
        [$actor, $destination] = $this->freshDestination();

        $first = $this->uploadInto($destination, $actor, $file);
        $this->confirm($destination, $actor, $first);

        $again = $this->uploadInto($destination, $actor, new UploadedFile($file->getPathname(), 'backup.zip', 'application/zip', null, true));
        $plan = $this->planFor($again, $actor, $destination);

        $this->assertSame(0, $plan['counts']['lesson_reminders']['new']);
        $this->assertSame(1, $plan['counts']['lesson_reminders']['existing']);
        $this->assertSame(0, $plan['counts']['lesson_summaries']['new']);

        $this->assertSame([['lesson_number' => 2, 'user_id' => $actor->id, 'body' => self::NOTE]], $this->remindersOf($destination));
    }

    #[Test]
    public function a_different_reminder_the_actor_already_has_on_that_lesson_is_a_conflict_that_is_never_replaced(): void
    {
        $file = $this->legacyBackup(23, '', self::NOTE);

        $this->inOrganization($this->organization, fn () => LessonReminder::create([
            'lesson_id' => $this->notesOnlyLesson->id, 'user_id' => $this->teacher->id, 'body' => 'LEMBRETE-ATUAL',
        ]));

        $import = $this->uploadInto($this->organization, $this->teacher, $file);
        $plan = $this->planFor($import, $this->teacher, $this->organization);
        $this->assertSame(1, $plan['counts']['lesson_reminders']['conflict']);

        $this->confirm($this->organization, $this->teacher, $import);

        $this->assertSame([['lesson_number' => 2, 'user_id' => $this->teacher->id, 'body' => 'LEMBRETE-ATUAL']], $this->remindersOf($this->organization));
        $this->assertNull($this->inOrganization($this->organization, fn () => LessonSummary::where('lesson_id', $this->notesOnlyLesson->id)->first()));
    }

    #[Test]
    public function a_v24_reminder_for_the_same_lesson_wins_over_the_legacy_note(): void
    {
        $file = $this->rewriteBackup($this->legacyBackup(23, '', self::NOTE, keepReminders: true), function (array $json): array {
            $json['lesson_reminders'] = [[
                'ulid' => (string) Str::ulid(), 'lesson_ulid' => $this->notesOnlyLesson->ulid, 'body' => 'LEMBRETE-V24',
                'owner_email' => $this->teacher->email, 'created_at' => null, 'updated_at' => null,
            ]];

            return $json;
        });
        [$actor, $destination] = $this->freshDestination();

        $import = $this->uploadInto($destination, $actor, $file);
        $this->confirm($destination, $actor, $import);

        $this->assertSame([['lesson_number' => 2, 'user_id' => $actor->id, 'body' => 'LEMBRETE-V24']], $this->remindersOf($destination));
    }

    #[Test]
    public function a_v23_summary_with_neither_content_nor_note_is_still_refused(): void
    {
        foreach ([null, '', '   '] as $index => $note) {
            [$actor, $destination] = $this->freshDestination((string) $index);
            $import = $this->uploadInto($destination, $actor, $this->legacyBackup(23, '', $note));

            $this->assertSame(['lesson_summaries'], array_values(array_unique(array_column($import->canonical_snapshot['validation_issues'] ?? [], 'domain'))), 'note: '.var_export($note, true));
            $this->assertCount(1, $import->canonical_snapshot['lesson_summaries'], 'Só o sumário com conteúdo.');
        }
    }

    #[Test]
    public function a_v24_summary_with_empty_content_is_still_refused_and_the_v24_round_trip_is_unchanged(): void
    {
        $file = $this->legacyBackup(24, '', self::NOTE, keepReminders: true);
        [$actor, $destination] = $this->freshDestination();

        $import = $this->uploadInto($destination, $actor, $file);

        $this->assertCount(1, $import->canonical_snapshot['validation_issues'] ?? []);
        $this->assertCount(1, $import->canonical_snapshot['lesson_summaries'], 'A linha vazia de um v24 é recusada.');
        $this->assertSame('Introdução às frações.', $import->canonical_snapshot['lesson_summaries'][0]['content']);
        $this->assertArrayNotHasKey('notes_only', $import->canonical_snapshot['lesson_summaries'][0]);

        $this->confirm($destination, $actor, $import);

        $this->inOrganization($destination, function (): void {
            $this->assertSame(['Introdução às frações.'], LessonSummary::pluck('content')->all());
            $this->assertSame(0, LessonSummary::where('content', '')->count());
        });
        $this->assertSame([], $this->remindersOf($destination), 'Não havia lembretes no ficheiro e a nota do v24 não é lida.');
    }

    #[Test]
    public function a_normal_v24_round_trip_restores_summaries_and_reminders_unchanged(): void
    {
        $this->inOrganization($this->organization, function (): void {
            LessonReminder::create(['lesson_id' => $this->withSummary->id, 'user_id' => $this->teacher->id, 'body' => 'LEMBRETE-NORMAL']);
        });
        $file = $this->backupUpload();
        [$actor, $destination] = $this->freshDestination();

        $import = $this->uploadInto($destination, $actor, $file);
        $this->assertSame([], $import->canonical_snapshot['validation_issues'] ?? []);
        $this->assertSame([], array_filter($import->canonical_snapshot['lesson_summaries'], fn (array $row): bool => array_key_exists('notes_only', $row)));

        $this->confirm($destination, $actor, $import);

        $this->inOrganization($destination, fn () => $this->assertSame(['Introdução às frações.'], LessonSummary::pluck('content')->all()));
        $this->assertSame([['lesson_number' => 1, 'user_id' => $actor->id, 'body' => 'LEMBRETE-NORMAL']], $this->remindersOf($destination));
    }
}
