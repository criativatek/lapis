<?php

namespace Tests\Feature\Accompaniment;

use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DiaryTag;
use App\Models\DiaryTagPreference;
use App\Models\Organization;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\TimetableActivity;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsDiaryTagFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * O DIÁRIO COM ETIQUETAS na exportação pessoal e no restauro (esquema v37). Viajam as
 * etiquetas pessoais do exportador (com favorita/escondida), as marcas dele nas do sistema
 * (pelo código), as etiquetas de cada sessão (as do sistema pelo código), a apreciação por
 * aluno e as sessões em que cada objetivo foi trabalhado. Restauro numa conta pessoal, para a
 * mesma conta; numa instituição as etiquetas pessoais não se restauram (com o motivo); um
 * ficheiro v36 restaura como antes. Exportação e importação REAIS.
 */
class DiaryTagPortabilityTest extends TestCase
{
    use BuildsDiaryTagFixtures;
    use BuildsGoalFixtures;
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private Student $student;

    private TimetableActivity $support;

    private DiaryTag $mine;

    private StudentGoal $goal;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $this->student = $this->unenrolled($this->personal, 'K. L.');
        $anchor = $this->accompany($this->personal, $this->student, $this->owner, $this->owner);
        $this->goal = $this->goalOn($this->personal, $anchor);

        $this->mine = $this->personalTag($this->personal, $this->owner, 'Leitura a pares', ['area' => 'reading', 'default_sentence' => 'Leu-se a pares.']);
        $this->personalTag($this->personal, $this->owner, 'Velha', ['archived_at' => now()]);

        $this->support = $this->support($this->owner, $this->personal);
        $this->join($this->personal, $this->support, $this->student);
        $this->saveSession($this->owner, $this->personal, $this->support, '2026-10-13', 'done', [
            'tags' => [$this->mine->ulid, $this->systemTag('reading_reeducation')->ulid],
            'participants' => [[
                'student' => $this->student->ulid, 'appraisal' => 'with_difficulty',
                'goals' => [$this->goal->ulid], 'record_goals' => [$this->goal->ulid],
            ]],
        ])->assertSessionHasNoErrors();

        $this->actAs($this->owner, $this->personal)->put("/acompanhamento/etiquetas/{$this->mine->ulid}/preferencia", ['favourite' => true]);
        $this->actAs($this->owner, $this->personal)->put("/acompanhamento/etiquetas/{$this->systemTag('money_exercises')->ulid}/preferencia", ['favourite' => true]);
        $this->actAs($this->owner, $this->personal)->put("/acompanhamento/etiquetas/{$this->systemTag('self_knowledge')->ulid}/preferencia", ['hidden' => true]);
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
        $copy = tempnam(sys_get_temp_dir(), 'lapis-tags-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $zip->addFromString('backup-lapis.json', (string) json_encode($mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true))));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    private function signedBy(UploadedFile $file, User $actor, ?callable $also = null): UploadedFile
    {
        return $this->rewriteBackup($file, function (array $json) use ($actor, $also): array {
            foreach (['timetable_activities', 'timetable_activity_occurrences', 'student_goals', 'diary_tags'] as $collection) {
                foreach ($json[$collection] as &$row) {
                    $row['author_email'] = $actor->email;
                }
                unset($row);
            }
            foreach ($json['accompaniments'] as &$row) {
                $row['professional_email'] = $actor->email;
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
    private function freshPersonal(string $email = 'destino-etiquetas@example.test'): array
    {
        $actor = User::factory()->create(['email' => $email]);
        $this->grantAccompaniment($actor->personalOrganization());

        return [$actor, $actor->personalOrganization()];
    }

    // ------------------------------------------------------------------ exportação

    #[Test]
    public function the_export_is_schema_37_and_carries_the_tags_the_marks_the_appraisal_and_the_worked_goals(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));

        $this->assertSame(38, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(38, $backup['schema_version']);
        $this->assertContains('diary_tags', $backup['capabilities']);
        $this->assertContains('diary_tag_preferences', $backup['capabilities']);

        $this->assertCount(2, $backup['diary_tags']);
        $row = collect($backup['diary_tags'])->firstWhere('label', 'Leitura a pares');
        $this->assertSame(['ulid', 'author_email', 'label', 'area', 'default_sentence', 'archived', 'favourite', 'hidden'], array_keys($row));
        $this->assertSame([$this->mine->ulid, 'reading', 'Leu-se a pares.', false, true, false], [$row['ulid'], $row['area'], $row['default_sentence'], $row['archived'], $row['favourite'], $row['hidden']]);
        $this->assertTrue(collect($backup['diary_tags'])->firstWhere('label', 'Velha')['archived']);

        $this->assertSame([
            ['system_code' => 'money_exercises', 'favourite' => true, 'hidden' => false],
            ['system_code' => 'self_knowledge', 'favourite' => false, 'hidden' => true],
        ], $backup['diary_tag_preferences']);

        $session = $backup['timetable_activity_occurrences'][0];
        $this->assertSame(['reading_reeducation'], $session['system_tag_codes']);
        $this->assertSame([$this->mine->ulid], $session['tag_ulids']);
        $this->assertSame('with_difficulty', $session['participants'][0]['appraisal']);
        $this->assertSame([$session['ulid']], $backup['student_goals'][0]['worked_in_occurrence_ulids']);

        foreach ($backup['diary_tags'] as $tag) {
            foreach (['id', 'organization_id', 'user_id', 'code'] as $key) {
                $this->assertArrayNotHasKey($key, $tag);
            }
        }
    }

    #[Test]
    public function a_session_without_tags_nor_appraisal_keeps_the_v36_shape(): void
    {
        $this->saveSession($this->owner, $this->personal, $this->support, '2026-10-06')->assertSessionHasNoErrors();

        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));
        $plain = collect($backup['timetable_activity_occurrences'])->firstWhere('occurs_on', '2026-10-06');

        $this->assertArrayNotHasKey('system_tag_codes', $plain);
        $this->assertArrayNotHasKey('tag_ulids', $plain);
        $this->assertArrayNotHasKey('appraisal', $plain['participants'][0]);
    }

    #[Test]
    public function nobody_elses_tags_travel_in_the_file(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $exporter = $this->plainUser('Quem Exporta');
        $colleague = $this->plainUser('Colega Fictícia');
        $school = $this->institution($head, [$exporter, $colleague]);
        $this->personalTag($school, $exporter, 'A-MINHA-ETIQUETA');
        $this->personalTag($school, $colleague, 'ETIQUETA-DA-COLEGA');

        $backup = $this->backupJson($this->backupUpload($exporter, $school));

        $this->assertSame(['A-MINHA-ETIQUETA'], array_column($backup['diary_tags'], 'label'));
        $this->assertStringNotContainsString('ETIQUETA-DA-COLEGA', (string) json_encode($backup, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->backupJson($this->backupUpload($head, $school))['diary_tags']);
    }

    // -------------------------------------------------------------- restauro pessoal

    #[Test]
    public function the_same_account_gets_its_tags_marks_session_links_appraisal_and_worked_goals_back_and_twice_never_duplicates(): void
    {
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor);

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(2, $plan['counts']['diary_tags']['new']);
        $this->assertStringNotContainsString('Leitura a pares', (string) json_encode($plan['rows']['diary_tags'], JSON_UNESCAPED_UNICODE));

        $this->confirm($destination, $actor, $import);
        $this->assertSame(2, $import->fresh()->summary['diary_tags_created']);

        $this->inTenant($destination, function () use ($actor): void {
            $tags = DiaryTag::query()->where('user_id', $actor->id)->get()->keyBy('label');
            $this->assertSame(['Leitura a pares', 'Velha'], $tags->keys()->sort()->values()->all());
            $this->assertNotNull($tags['Velha']->archived_at);
            $this->assertSame('Leu-se a pares.', $tags['Leitura a pares']->default_sentence);

            $marks = DiaryTagPreference::query()->where('user_id', $actor->id)->with('tag')->get()
                ->mapWithKeys(fn (DiaryTagPreference $preference): array => [(string) ($preference->tag?->code ?? $preference->tag?->label) => [$preference->favourite, $preference->hidden]])
                ->sortKeys()->all();
            $this->assertSame(['Leitura a pares' => [true, false], 'money_exercises' => [true, false], 'self_knowledge' => [false, true]], $marks);

            $session = TimetableActivitySession::query()->where('user_id', $actor->id)->with('tags', 'workedGoals')->sole();
            $this->assertSame(['Leitura a pares', 'Reeducação da leitura'], $session->tags->pluck('label')->sort()->values()->all());
            $this->assertSame('with_difficulty', TimetableActivitySessionParticipant::query()->where('timetable_activity_session_id', $session->id)->sole()->appraisal?->value);
            $this->assertCount(1, $session->workedGoals);
            $this->assertSame(1, DB::table('student_goal_observations')->where('timetable_activity_session_id', $session->id)->count());
        });

        // Outra vez: nada se duplica.
        $again = $this->upload($destination, $actor, $file);
        $this->assertSame(2, $this->planFor($again, $actor, $destination)['counts']['diary_tags']['existing']);
        $this->confirm($destination, $actor, $again);
        $this->assertSame(2, DB::table('diary_tags')->where('user_id', $actor->id)->count());
    }

    #[Test]
    public function a_tag_signed_by_another_account_is_never_restored_and_an_unknown_system_code_is_dropped(): void
    {
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            $json['diary_tags'][0]['author_email'] = 'outra-pessoa@example.test';
            $json['timetable_activity_occurrences'][0]['system_tag_codes'][] = 'codigo_que_nao_existe';
            $json['diary_tag_preferences'][] = ['system_code' => 'codigo_que_nao_existe', 'favourite' => true, 'hidden' => false];

            return $json;
        });

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(1, $plan['counts']['diary_tags']['invalid']);

        $this->confirm($destination, $actor, $import);

        $this->assertSame(1, DB::table('diary_tags')->where('user_id', $actor->id)->count());
        $session = $this->inTenant($destination, fn () => TimetableActivitySession::query()->where('user_id', $actor->id)->sole());
        $this->assertSame(1, DB::table('timetable_activity_session_tags')->where('timetable_activity_session_id', $session->id)->count(), 'Só a do sistema que existe; a pessoal recusada não se liga.');
    }

    #[Test]
    public function a_malformed_tag_is_refused_with_a_fixed_sentence_and_never_its_text(): void
    {
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            $json['diary_tags'][0]['label'] = str_repeat('TEXTO-LONGO-', 20);
            $json['diary_tags'][1]['area'] = 'diagnostico';

            return $json;
        });

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);
        $issues = collect($import->canonical_snapshot['validation_issues'] ?? [])->where('domain', 'diary_tags');
        $reasons = (string) json_encode($issues->pluck('reason')->values(), JSON_UNESCAPED_UNICODE);

        $this->assertCount(2, $issues);
        $this->assertStringContainsString('Etiqueta do diário com campos em falta ou inválidos.', $reasons);
        $this->assertStringNotContainsString('TEXTO-LONGO', $reasons);
        $this->assertSame([], $plan['rows']['diary_tags']);
        $this->assertTrue($plan['can_confirm']);
    }

    // ------------------------------------------------------------ ficheiros anteriores

    #[Test]
    public function a_v36_file_without_any_of_this_restores_as_before(): void
    {
        [$actor, $destination] = $this->freshPersonal('conta-dona@example.test');
        $older = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            unset($json['diary_tags'], $json['diary_tag_preferences']);
            foreach ($json['timetable_activity_occurrences'] as &$session) {
                unset($session['system_tag_codes'], $session['tag_ulids']);
                foreach ($session['participants'] as &$participant) {
                    unset($participant['appraisal']);
                }
                unset($participant);
            }
            unset($session);
            foreach ($json['student_goals'] as &$goal) {
                unset($goal['worked_in_occurrence_ulids']);
            }
            unset($goal);
            $json['schema_version'] = 36;
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['diary_tags', 'diary_tag_preferences']));

            return $json;
        });

        $import = $this->upload($destination, $actor, $older);
        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame([], $plan['rows']['diary_tags']);
        $this->assertTrue($plan['can_confirm']);

        $this->confirm($destination, $actor, $import);

        $this->assertSame(0, DB::table('diary_tags')->where('user_id', $actor->id)->count());
        $session = $this->inTenant($destination, fn () => TimetableActivitySession::query()->where('user_id', $actor->id)->sole());
        $this->assertSame(0, DB::table('timetable_activity_session_tags')->where('timetable_activity_session_id', $session->id)->count());
        $this->assertSame(0, DB::table('timetable_activity_session_goals')->where('timetable_activity_session_id', $session->id)->count());
        $line = DB::table('timetable_activity_session_participants')->where('timetable_activity_session_id', $session->id)->sole();
        $this->assertNull($line->appraisal);
        $this->assertSame(1, $this->inTenant($destination, fn (): int => StudentGoal::query()->count()));
    }

    // --------------------------------------------------------- restauro institucional

    #[Test]
    public function into_an_institution_the_personal_tags_are_not_restored_and_the_preview_says_why(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->owner]);

        $import = $this->upload($school, $head, $file);
        $plan = $this->planFor($import, $head, $school);

        $this->assertSame(2, $plan['counts']['diary_tags']['unsupported']);
        $this->assertStringContainsString('instituição', (string) $plan['rows']['diary_tags'][0]['reason']);

        $this->confirm($school, $head, $import);

        $this->assertSame(0, DB::table('diary_tags')->where('organization_id', $school->id)->count());
        $this->assertSame(0, DB::table('diary_tag_preferences')->where('organization_id', $school->id)->count());
    }
}
