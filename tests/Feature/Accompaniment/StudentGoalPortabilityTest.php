<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\StudentGoalReview;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Os objetivos individuais na exportação pessoal e no restauro (E13, EE10, esquema v36).
 * A exportação leva SÓ os objetivos que o exportador criou, com as observações e as
 * revisões que ele registou; o restauro numa conta pessoal devolve-os à mesma conta,
 * ancorados nos acompanhamentos restaurados; numa instituição NÃO se restauram; um
 * ficheiro v35 ou anterior restaura como antes. Exportação e importação REAIS.
 */
class StudentGoalPortabilityTest extends TestCase
{
    use BuildsGoalFixtures;
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private Student $student;

    private Accompaniment $accompaniment;

    private StudentGoal $goal;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $this->student = $this->unenrolled($this->personal, 'K. L.');
        $this->accompaniment = $this->accompany($this->personal, $this->student, $this->owner, $this->owner, ['purpose' => 'FINALIDADE-OBJ']);

        $support = $this->support($this->owner, $this->personal);
        $this->join($this->personal, $support, $this->student);
        $this->saveSession($this->owner, $this->personal, $support, '2026-10-13')->assertSessionHasNoErrors();
        $session = $this->sessionOf($this->personal, $support, '2026-10-13');

        $this->goal = $this->goalOn($this->personal, $this->accompaniment, attributes: [
            'indicator_type' => 'frequency', 'indicator_unit' => 'vezes por sessão', 'indicator_target' => 3,
            'due_on' => '2026-12-18', 'share_with_class_teachers' => true,
        ]);
        $this->inTenant($this->personal, fn () => $this->goal->responsibles()->attach($this->owner->id));
        $this->observationOn($this->personal, $this->goal, $this->owner, ['value' => 2, 'note' => 'NOTA-COM-SESSAO', 'timetable_activity_session_id' => $session?->id]);
        $this->observationOn($this->personal, $this->goal, $this->owner, ['value' => null, 'performance' => 'as_expected', 'note' => 'NOTA-SEM-SESSAO']);
        $this->reviewOn($this->personal, $this->goal, $this->owner, 'reformulate');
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
        $copy = tempnam(sys_get_temp_dir(), 'lapis-goals-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $zip->addFromString('backup-lapis.json', (string) json_encode($mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true))));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    /**
     * The file as if written by the account that restores it: the author is identified by email.
     */
    private function signedBy(UploadedFile $file, User $actor, ?callable $also = null): UploadedFile
    {
        return $this->rewriteBackup($file, function (array $json) use ($actor, $also): array {
            foreach ($json['accompaniments'] as &$row) {
                $row['professional_email'] = $actor->email;
            }
            unset($row);
            foreach ($json['timetable_activities'] as &$row) {
                $row['author_email'] = $actor->email;
            }
            unset($row);
            foreach ($json['timetable_activity_occurrences'] as &$row) {
                $row['author_email'] = $actor->email;
            }
            unset($row);
            foreach ($json['student_goals'] as &$row) {
                $row['author_email'] = $actor->email;
            }
            unset($row);

            return $also === null ? $json : $also($json);
        });
    }

    private function upload(Organization $organization, User $actor, UploadedFile $file): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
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
    private function freshPersonal(string $email = 'destino-objetivos@example.test'): array
    {
        $actor = User::factory()->create(['email' => $email]);
        $this->grantAccompaniment($actor->personalOrganization());

        return [$actor, $actor->personalOrganization()];
    }

    // ------------------------------------------------------------- exportação

    #[Test]
    public function the_export_is_schema_36_and_carries_the_exporters_goals_with_the_documented_shape(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));

        $this->assertSame(50, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(50, $backup['schema_version']);
        $this->assertContains('student_goals', $backup['capabilities']);
        $this->assertCount(1, $backup['student_goals']);

        $row = $backup['student_goals'][0];
        $this->assertSame([
            'ulid', 'accompaniment_ulid', 'author_email', 'area', 'description', 'initial_situation', 'expected_outcome',
            'starts_on', 'due_on', 'strategies', 'monitoring_criteria', 'indicator_type', 'indicator_unit', 'indicator_target',
            'status', 'status_changed_on', 'share_with_class_teachers', 'exporter_responsible', 'observations',
            'worked_in_occurrence_ulids', 'measure_ulids', 'continued_from_goal_ulid', 'reviews',
        ], array_keys($row));
        $this->assertSame($this->accompaniment->ulid, $row['accompaniment_ulid']);
        $this->assertSame('DESCRICAO-DO-OBJETIVO', $row['description']);
        $this->assertTrue($row['share_with_class_teachers']);
        $this->assertTrue($row['exporter_responsible']);
        $this->assertCount(2, $row['observations']);
        $this->assertCount(1, $row['reviews']);
        $this->assertSame('reformulate', $row['reviews'][0]['decision']);

        $withSession = collect($row['observations'])->firstWhere('note', 'NOTA-COM-SESSAO');
        $this->assertNotNull($withSession['occurrence_ulid']);
        $this->assertContains($withSession['occurrence_ulid'], array_column($backup['timetable_activity_occurrences'], 'ulid'));

        foreach (['id', 'student_id', 'created_by', 'organization_id'] as $key) {
            $this->assertArrayNotHasKey($key, $row);
        }
    }

    #[Test]
    public function nobody_elses_goals_observations_or_reviews_travel_in_the_file(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $mine = $this->plainUser('Profissional Que Exporta');
        $colleague = $this->plainUser('Colega Fictícia');
        $school = $this->institution($head, [$mine, $colleague]);
        $student = $this->unenrolled($school, 'Aluno da Escola');
        $myAccompaniment = $this->accompany($school, $student, $mine, $head);
        $theirs = $this->accompany($school, $student, $colleague, $head);

        $myGoal = $this->goalOn($school, $myAccompaniment, attributes: ['description' => 'O-MEU-OBJETIVO']);
        $this->observationOn($school, $myGoal, $colleague, ['note' => 'NOTA-DA-COLEGA-NO-MEU']);
        $this->reviewOn($school, $myGoal, $colleague);
        $this->goalOn($school, $theirs, attributes: ['description' => 'OBJETIVO-DA-COLEGA']);

        $backup = $this->backupJson($this->backupUpload($mine, $school));
        $all = (string) json_encode($backup, JSON_UNESCAPED_UNICODE);

        $this->assertSame(['O-MEU-OBJETIVO'], array_column($backup['student_goals'], 'description'));
        $this->assertSame([], $backup['student_goals'][0]['observations']);
        $this->assertSame([], $backup['student_goals'][0]['reviews']);
        foreach (['OBJETIVO-DA-COLEGA', 'NOTA-DA-COLEGA-NO-MEU', 'FUNDAMENTO-DA-REVISAO'] as $marker) {
            $this->assertStringNotContainsString($marker, $all, $marker);
        }

        // The head exports none.
        $this->assertSame([], $this->backupJson($this->backupUpload($head, $school))['student_goals']);
    }

    // -------------------------------------------------------- restauro pessoal

    #[Test]
    public function the_same_account_restores_the_goals_with_their_observations_and_reviews(): void
    {
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor);

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);

        $this->assertSame(1, $plan['counts']['student_goals']['new']);
        $this->assertNull($plan['rows']['student_goals'][0]['reason'], 'The session the observation points at comes in the same file.');

        // The preview never carries the texts.
        $preview = (string) json_encode($plan['rows']['student_goals'], JSON_UNESCAPED_UNICODE);
        foreach (['DESCRICAO-DO-OBJETIVO', 'NOTA-COM-SESSAO', 'FUNDAMENTO-DA-REVISAO', 'ESTRATEGIAS-DO-OBJETIVO', 'K. L.'] as $secret) {
            $this->assertStringNotContainsString($secret, $preview, $secret);
        }

        $this->confirm($destination, $actor, $import);

        $this->inTenant($destination, function () use ($actor): void {
            $goal = StudentGoal::query()->with(['accompaniment', 'responsibles', 'observations.session', 'reviews'])->sole();

            $this->assertSame('DESCRICAO-DO-OBJETIVO', $goal->description);
            $this->assertSame('frequency', $goal->indicator_type->value);
            $this->assertSame('vezes por sessão', $goal->indicator_unit);
            $this->assertSame('3.00', $goal->indicator_target);
            $this->assertSame('2026-12-18', $goal->due_on?->toDateString());
            $this->assertTrue($goal->share_with_class_teachers);
            $this->assertSame((int) $actor->id, (int) $goal->created_by);
            $this->assertSame((int) $actor->id, (int) $goal->accompaniment->user_id);
            $this->assertSame((int) $goal->accompaniment->student_id, (int) $goal->student_id);
            $this->assertSame([(int) $actor->id], $goal->responsibles->pluck('id')->map(fn ($id): int => (int) $id)->all());

            $observations = $goal->observations->keyBy('note');
            $this->assertCount(2, $observations);
            $this->assertNotNull($observations['NOTA-COM-SESSAO']->session, 'The diary session came back and the link with it.');
            $this->assertSame('2026-10-13', $observations['NOTA-COM-SESSAO']->session?->occurs_on->toDateString());
            $this->assertNull($observations['NOTA-SEM-SESSAO']->timetable_activity_session_id);
            $this->assertSame([(int) $actor->id], $goal->observations->pluck('created_by')->map(fn ($id): int => (int) $id)->unique()->values()->all());

            $this->assertSame('reformulate', $goal->reviews->sole()->decision->value);
            $this->assertSame('FUNDAMENTO-DA-REVISAO', $goal->reviews->sole()->grounds);

            // Encrypted at rest in the destination too.
            $this->assertStringNotContainsString('DESCRICAO-DO-OBJETIVO', (string) DB::table('student_goals')->where('id', $goal->id)->value('description'));
            $this->assertStringNotContainsString('NOTA-COM-SESSAO', (string) DB::table('student_goal_observations')->value('note'));
        });

        $this->assertSame(1, $import->fresh()->summary['student_goals_created']);
    }

    #[Test]
    public function a_session_the_destination_does_not_have_is_restored_as_no_link_and_the_preview_says_so(): void
    {
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            foreach ($json['student_goals'][0]['observations'] as &$observation) {
                if ($observation['occurrence_ulid'] !== null) {
                    $observation['occurrence_ulid'] = (string) Str::ulid();
                }
            }

            return $json;
        });

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);

        $this->assertSame(1, $plan['counts']['student_goals']['new']);
        $this->assertSame(1, $plan['rows']['student_goals'][0]['occurrences_unlinked']);
        $this->assertStringContainsString('sem essa ligação', (string) $plan['rows']['student_goals'][0]['reason']);

        $this->confirm($destination, $actor, $import);

        $this->assertSame(0, $this->inTenant($destination, fn (): int => StudentGoalObservation::query()->whereNotNull('timetable_activity_session_id')->count()));
        $this->assertSame(2, $this->inTenant($destination, fn (): int => StudentGoalObservation::query()->count()));
    }

    #[Test]
    public function restoring_twice_never_duplicates(): void
    {
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor);

        $this->confirm($destination, $actor, $this->upload($destination, $actor, $file));

        $second = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($second, $actor, $destination);

        $this->assertSame(1, $plan['counts']['student_goals']['existing']);
        $this->assertSame(0, $plan['counts']['student_goals']['new']);
        $this->assertSame(1, $this->inTenant($destination, fn (): int => StudentGoal::query()->count()));
    }

    // ------------------------------------------------ continuação (schema v40)

    /** Um objetivo que continua o do setUp, no mesmo acompanhamento (como «Continuar», §10.19). */
    private function continuation(): StudentGoal
    {
        return $this->goalOn($this->personal, $this->accompaniment, attributes: [
            'description' => 'CONTINUACAO-DO-OBJETIVO', 'starts_on' => '2026-11-02', 'continued_from_goal_id' => $this->goal->id,
        ]);
    }

    #[Test]
    public function a_continued_goal_carries_its_origin_and_is_linked_again_on_restore_without_duplicates(): void
    {
        $continued = $this->continuation();
        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));

        $rows = collect($backup['student_goals'])->keyBy('ulid');
        $this->assertNull($rows[$this->goal->ulid]['continued_from_goal_ulid']);
        $this->assertSame($this->goal->ulid, $rows[$continued->ulid]['continued_from_goal_ulid']);

        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor);
        $this->confirm($destination, $actor, $this->upload($destination, $actor, $file));

        $this->inTenant($destination, function (): void {
            $original = StudentGoal::query()->whereDate('starts_on', '2026-09-20')->sole();
            $copy = StudentGoal::query()->whereDate('starts_on', '2026-11-02')->sole();

            $this->assertSame('CONTINUACAO-DO-OBJETIVO', $copy->description);
            $this->assertSame((int) $original->id, (int) $copy->continued_from_goal_id);
            $this->assertNull($original->continued_from_goal_id);
        });

        // Um segundo restauro não duplica nem mexe na ligação.
        $second = $this->upload($destination, $actor, $file);
        $this->assertSame(2, $this->planFor($second, $actor, $destination)['counts']['student_goals']['existing']);
        $this->confirm($destination, $actor, $second);
        $this->assertSame(2, $this->inTenant($destination, fn (): int => StudentGoal::query()->count()));
        $this->assertSame(1, $this->inTenant($destination, fn (): int => StudentGoal::query()->whereNotNull('continued_from_goal_id')->count()));
    }

    #[Test]
    public function an_origin_that_is_not_in_the_file_is_restored_as_no_link(): void
    {
        $continued = $this->continuation();
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json) use ($continued): array {
            // Só a continuação viaja; a origem ficou de fora do ficheiro.
            $json['student_goals'] = array_values(array_filter($json['student_goals'], fn (array $row): bool => $row['ulid'] === $continued->ulid));

            return $json;
        });

        $import = $this->upload($destination, $actor, $file);
        $this->assertSame(1, $this->planFor($import, $actor, $destination)['counts']['student_goals']['new']);
        $this->confirm($destination, $actor, $import);

        $this->inTenant($destination, function (): void {
            $copy = StudentGoal::query()->sole();
            $this->assertSame('CONTINUACAO-DO-OBJETIVO', $copy->description);
            $this->assertNull($copy->continued_from_goal_id);
        });
    }

    #[Test]
    public function a_malformed_or_circular_continuation_never_becomes_an_invalid_reference(): void
    {
        $continued = $this->continuation();
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $original = $this->goal;
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json) use ($continued, $original): array {
            foreach ($json['student_goals'] as &$row) {
                // Um ficheiro editado à mão: cada um diz que continua o outro.
                $row['continued_from_goal_ulid'] = $row['ulid'] === $continued->ulid ? $original->ulid : $continued->ulid;
            }
            unset($row);

            return $json;
        });

        $this->confirm($destination, $actor, $this->upload($destination, $actor, $file));

        $links = $this->inTenant($destination, fn () => StudentGoal::query()->whereNotNull('continued_from_goal_id')->get(['id', 'continued_from_goal_id']));
        $this->assertCount(1, $links, 'Um ciclo nunca se fecha: uma das duas ligações fica de fora.');
        $this->assertNotSame((int) $links->sole()->id, (int) $links->sole()->continued_from_goal_id);

        // Uma referência malformada, ou a si próprio, lê-se como nenhuma.
        [$other, $elsewhere] = $this->freshPersonal('outra-conta@example.test');
        $broken = $this->signedBy($this->backupUpload($this->owner, $this->personal), $other, function (array $json): array {
            $json['student_goals'][0]['continued_from_goal_ulid'] = 'nao-e-um-ulid';
            $json['student_goals'][1]['continued_from_goal_ulid'] = $json['student_goals'][1]['ulid'];

            return $json;
        });
        $this->confirm($elsewhere, $other, $this->upload($elsewhere, $other, $broken));
        $this->assertSame(2, $this->inTenant($elsewhere, fn (): int => StudentGoal::query()->count()));
        $this->assertSame(0, $this->inTenant($elsewhere, fn (): int => StudentGoal::query()->whereNotNull('continued_from_goal_id')->count()));
    }

    #[Test]
    public function a_goal_signed_by_another_account_is_never_restored_into_this_one(): void
    {
        [$actor, $destination] = $this->freshPersonal('quem-importa@example.test');
        $file = $this->rewriteBackup($this->backupUpload($this->owner, $this->personal), function (array $json) use ($actor): array {
            // Even with the accompaniment re-signed, the goal keeps the original author.
            foreach ($json['accompaniments'] as &$row) {
                $row['professional_email'] = $actor->email;
            }

            return $json;
        });

        $plan = $this->planFor($this->upload($destination, $actor, $file), $actor, $destination);

        $this->assertSame(0, $plan['counts']['student_goals']['new']);
        $this->assertSame(1, $plan['counts']['student_goals']['invalid']);
    }

    #[Test]
    public function malformed_goals_and_observations_are_refused_with_a_fixed_sentence_and_never_the_text(): void
    {
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            $bad = $json['student_goals'][0];
            $bad['ulid'] = (string) Str::ulid();
            $bad['indicator_type'] = 'pontuacao_global';
            $json['student_goals'][] = $bad;
            // A percentage-like number on a frequency goal is out of bounds for the type.
            $json['student_goals'][0]['observations'][0]['value'] = 2.5;

            return $json;
        });

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);

        $this->assertSame(1, $plan['counts']['student_goals']['new']);
        $issues = collect($import->canonical_snapshot['validation_issues'] ?? [])->where('domain', 'student_goals');
        $reasons = (string) json_encode($issues->pluck('reason')->values(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Objetivo individual com campos em falta ou inválidos.', $reasons);
        $this->assertStringContainsString('Uma observação de um objetivo individual tinha campos inválidos e ficou de fora.', $reasons);
        $this->assertStringNotContainsString('DESCRICAO-DO-OBJETIVO', $reasons);

        $this->confirm($destination, $actor, $import);
        $this->assertSame(1, $this->inTenant($destination, fn (): int => StudentGoalObservation::query()->count()));
    }

    // ------------------------------------------------------ ficheiros anteriores

    /**
     * @return array<string, array{int}>
     */
    public static function olderSchemas(): array
    {
        return ['v35 (the parallel increment)' => [35], 'v34' => [34], 'v33' => [33]];
    }

    #[Test]
    #[DataProvider('olderSchemas')]
    public function an_older_file_without_the_collection_restores_as_before(int $version): void
    {
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $older = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json) use ($version): array {
            unset($json['student_goals']);
            $json['schema_version'] = $version;
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['student_goals']));

            return $json;
        });

        $import = $this->upload($destination, $actor, $older);
        $plan = $this->planFor($import, $actor, $destination);

        $this->assertSame([], $plan['rows']['student_goals']);
        $this->assertTrue($plan['can_confirm']);

        $this->confirm($destination, $actor, $import);

        $this->assertSame(0, $this->inTenant($destination, fn (): int => StudentGoal::query()->count()));
        $this->assertSame(1, $this->inTenant($destination, fn (): int => Accompaniment::query()->count()));
    }

    #[Test]
    public function a_newer_schema_is_refused_whole(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $newer = $this->rewriteBackup($this->backupUpload($this->owner, $this->personal), function (array $json): array {
            $json['schema_version'] = BackupSchemaCompatibility::CURRENT + 1;

            return $json;
        });

        if (! app(Entitlements::class)->allowsFor($destination, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($destination, 'pro');
        }
        $this->actAs($actor, $destination)->post('/data-imports', ['file' => $newer]);

        $this->assertSame(0, DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->count());
    }

    // ------------------------------------------------------ restauro institucional

    #[Test]
    public function into_an_institution_none_is_restored_and_the_preview_says_why(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->owner]);

        $import = $this->upload($school, $head, $file);
        $plan = $this->planFor($import, $head, $school);

        $this->assertSame(1, $plan['counts']['student_goals']['unsupported']);
        $this->assertStringContainsString('instituição', (string) $plan['rows']['student_goals'][0]['reason']);

        $this->confirm($school, $head, $import);

        $this->inTenant($school, function (): void {
            $this->assertSame(0, StudentGoal::query()->count());
            $this->assertSame(0, StudentGoalReview::query()->count());
            $this->assertSame(0, Enrollment::query()->count());
        });
    }
}
