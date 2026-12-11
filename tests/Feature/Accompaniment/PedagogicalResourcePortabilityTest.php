<?php

namespace Tests\Feature\Accompaniment;

use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Organization;
use App\Models\PedagogicalResource;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\TimetableActivity;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsResourceFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * O BANCO DE RECURSOS E ESTRATÉGIAS na exportação pessoal e no restauro (esquema v43). Viajam os
 * recursos do exportador (com as etiquetas, o favorito, arquivado e partilhado) e as referências a
 * eles nos objetivos e nas sessões dele. Restauro numa conta pessoal, para a mesma conta, sem
 * duplicar; uma referência só volta quando o recurso E o alvo voltam; numa instituição os recursos
 * não se restauram (com o motivo); um ficheiro anterior restaura como antes. Exportação e
 * importação REAIS. SÓ DADOS FICTÍCIOS.
 */
class PedagogicalResourcePortabilityTest extends TestCase
{
    use BuildsGoalFixtures;
    use BuildsResourceFixtures;
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private Student $student;

    private TimetableActivity $support;

    private StudentGoal $goal;

    private PedagogicalResource $linked;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount();
        $this->student = $this->unenrolled($this->personal, 'R. S.');
        $anchor = $this->accompany($this->personal, $this->student, $this->owner, $this->owner);
        $this->goal = $this->goalOn($this->personal, $anchor);

        $this->linked = $this->resourceOf($this->personal, $this->owner, 'Pictogramas da rotina', [
            'kind' => 'material', 'description' => 'Cartões da rotina.', 'url' => 'https://exemplo.test/pictogramas',
            'source' => 'Exemplo Editora', 'licence_note' => 'CC BY-SA 4.0',
        ], [['area', 'autonomy'], ['need', 'Organização da rotina'], ['free', 'DUA']]);
        $this->resourceOf($this->personal, $this->owner, 'Velho jogo', ['kind' => 'activity', 'archived_at' => now()]);
        $this->actAs($this->owner, $this->personal)->put("/acompanhamento/biblioteca/{$this->linked->ulid}/favorito", ['favourite' => true]);

        $this->actAs($this->owner, $this->personal)->put("/acompanhamento/objetivos/{$this->goal->ulid}", [
            'description' => 'DESCRICAO-DO-OBJETIVO', 'resources' => [$this->linked->ulid],
        ])->assertSessionHasNoErrors();

        $this->support = $this->support($this->owner, $this->personal);
        $this->join($this->personal, $this->support, $this->student);
        $this->saveSession($this->owner, $this->personal, $this->support, '2026-10-13', 'done', [
            'resources' => [$this->linked->ulid],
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
        $copy = tempnam(sys_get_temp_dir(), 'lapis-resources-').'.zip';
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
            foreach (['timetable_activities', 'timetable_activity_occurrences', 'student_goals', 'diary_tags', 'pedagogical_resources'] as $collection) {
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
    private function freshPersonal(string $email = 'destino-recursos@example.test'): array
    {
        $actor = User::factory()->create(['email' => $email]);
        $this->grantAccompaniment($actor->personalOrganization());

        return [$actor, $actor->personalOrganization()];
    }

    // ------------------------------------------------------------------- exportação

    #[Test]
    public function the_export_is_schema_43_and_carries_the_resources_their_tags_and_the_references(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));

        $this->assertSame(44, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(44, $backup['schema_version']);
        $this->assertContains('pedagogical_resources', $backup['capabilities']);
        $this->assertContains('pedagogical_resource_links', $backup['capabilities']);

        $this->assertCount(2, $backup['pedagogical_resources']);
        $row = collect($backup['pedagogical_resources'])->firstWhere('title', 'Pictogramas da rotina');
        $this->assertSame(['ulid', 'author_email', 'kind', 'title', 'description', 'url', 'source', 'licence_note', 'tags', 'shared', 'archived', 'favourite'], array_keys($row));
        $this->assertSame([$this->linked->ulid, 'material', 'https://exemplo.test/pictogramas', 'Exemplo Editora', 'CC BY-SA 4.0', false, false, true], [
            $row['ulid'], $row['kind'], $row['url'], $row['source'], $row['licence_note'], $row['shared'], $row['archived'], $row['favourite'],
        ]);
        $this->assertSame([['facet' => 'area', 'value' => 'autonomy'], ['facet' => 'need', 'value' => 'Organização da rotina'], ['facet' => 'free', 'value' => 'DUA']], $row['tags']);
        $this->assertTrue(collect($backup['pedagogical_resources'])->firstWhere('title', 'Velho jogo')['archived']);

        $session = $backup['timetable_activity_occurrences'][0];
        $this->assertEqualsCanonicalizing([
            ['resource_ulid' => $this->linked->ulid, 'target' => 'student_goal', 'target_ulid' => $this->goal->ulid],
            ['resource_ulid' => $this->linked->ulid, 'target' => 'occurrence', 'target_ulid' => $session['ulid']],
        ], $backup['pedagogical_resource_links']);

        foreach ($backup['pedagogical_resources'] as $resource) {
            $this->assertArrayNotHasKey('id', $resource);
            $this->assertArrayNotHasKey('user_id', $resource);
            $this->assertArrayNotHasKey('organization_id', $resource);
        }
    }

    #[Test]
    public function a_colleagues_shared_resource_never_travels_in_the_exporters_file(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $member = User::factory()->create(['name' => 'Membro Exportador']);
        $colleague = $this->plainUser('Colega Fictícia');
        $school = $this->institution($head, [$member, $colleague]);
        $student = $this->unenrolled($school, 'T. U.');
        $goal = $this->goalOn($school, $this->accompany($school, $student, $member, $head));
        $shared = $this->resourceOf($school, $colleague, 'PARTILHADO-PELA-COLEGA', ['shared_at' => now()]);
        $own = $this->resourceOf($school, $member, 'Do próprio membro', ['shared_at' => now()]);
        $this->actAs($member, $school)->put("/acompanhamento/objetivos/{$goal->ulid}", [
            'description' => 'DESCRICAO-DO-OBJETIVO', 'resources' => [$shared->ulid, $own->ulid],
        ])->assertSessionHasNoErrors();
        $this->actAs($member, $school)->put("/acompanhamento/biblioteca/{$shared->ulid}/favorito", ['favourite' => true]);

        $backup = $this->backupJson($this->backupUpload($member, $school));

        $this->assertSame(['Do próprio membro'], array_column($backup['pedagogical_resources'], 'title'));
        $this->assertTrue($backup['pedagogical_resources'][0]['shared']);
        $this->assertSame([['resource_ulid' => $own->ulid, 'target' => 'student_goal', 'target_ulid' => $goal->ulid]], $backup['pedagogical_resource_links']);
        $this->assertStringNotContainsString('PARTILHADO-PELA-COLEGA', (string) json_encode($backup, JSON_UNESCAPED_UNICODE));
    }

    // --------------------------------------------------------------------- restauro

    #[Test]
    public function the_restore_brings_back_the_resources_the_favourite_and_the_references_and_never_duplicates(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        [$actor, $destination] = $this->freshPersonal();
        $signed = $this->signedBy($file, $actor);

        $import = $this->upload($destination, $actor, $signed);
        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(['new', 'new'], array_column($plan['rows']['pedagogical_resources'], 'classification'));
        $this->confirm($destination, $actor, $import);

        $this->inTenant($destination, function () use ($actor): void {
            $resources = PedagogicalResource::query()->with('tags')->orderBy('id')->get();
            $this->assertSame(['Pictogramas da rotina', 'Velho jogo'], $resources->pluck('title')->all());
            $this->assertTrue($resources->every(fn (PedagogicalResource $resource) => (int) $resource->user_id === (int) $actor->id && $resource->shared_at === null));
            $this->assertNotNull($resources[1]->archived_at);
            $this->assertSame(3, $resources[0]->tags->count());
            $this->assertSame(1, DB::table('pedagogical_resource_favourites')->where('user_id', $actor->id)->count());

            $goal = StudentGoal::query()->sole();
            $this->assertSame([$resources[0]->id], $goal->resources()->pluck('pedagogical_resources.id')->map(fn ($id) => (int) $id)->all());
            $this->assertSame(1, DB::table('timetable_activity_session_resources')->where('pedagogical_resource_id', $resources[0]->id)->count());
        });

        $summary = DataImport::withoutGlobalScope('organization')->whereKey($import->id)->value('summary');
        $summary = is_string($summary) ? json_decode($summary, true) : $summary;
        $this->assertSame(2, $summary['pedagogical_resources_created'] ?? null);
        $this->assertSame(2, $summary['pedagogical_resource_links_created'] ?? null);

        // O mesmo ficheiro outra vez: nada se duplica.
        $again = $this->upload($destination, $actor, $signed);
        $this->assertSame(['existing', 'existing'], array_column($this->planFor($again, $actor, $destination)['rows']['pedagogical_resources'], 'classification'));
        $this->confirm($destination, $actor, $again);

        $this->assertSame(2, DB::table('pedagogical_resources')->where('user_id', $actor->id)->count());
        $this->assertSame(3, DB::table('pedagogical_resource_tags')->whereIn('pedagogical_resource_id', DB::table('pedagogical_resources')->where('user_id', $actor->id)->pluck('id'))->count());
        $this->assertSame(1, DB::table('pedagogical_resource_favourites')->where('user_id', $actor->id)->count());
        $this->assertSame(1, DB::table('student_goal_resources')->whereIn('student_goal_id', DB::table('student_goals')->where('created_by', $actor->id)->pluck('id'))->count());
    }

    #[Test]
    public function a_reference_whose_target_is_not_restored_is_dropped_never_invalid(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        [$actor, $destination] = $this->freshPersonal();

        // O ficheiro sem o objetivo, e com uma referência a um alvo que não existe.
        $signed = $this->signedBy($file, $actor, function (array $json): array {
            $json['student_goals'] = [];
            $json['pedagogical_resource_links'][] = ['resource_ulid' => $json['pedagogical_resources'][0]['ulid'], 'target' => 'occurrence', 'target_ulid' => '01JZZZZZZZZZZZZZZZZZZZZZZZ'];
            $json['pedagogical_resource_links'][] = ['resource_ulid' => '01JYYYYYYYYYYYYYYYYYYYYYYY', 'target' => 'student_goal', 'target_ulid' => $json['pedagogical_resource_links'][0]['target_ulid']];

            return $json;
        });

        $this->confirm($destination, $actor, $this->upload($destination, $actor, $signed));

        $this->assertSame(0, DB::table('student_goals')->where('created_by', $actor->id)->count());
        $this->assertSame(1, DB::table('student_goal_resources')->count(), 'Só a referência da origem; nenhuma no destino.');
        $this->assertSame(2, DB::table('pedagogical_resources')->where('user_id', $actor->id)->count());
        $this->assertSame(1, DB::table('timetable_activity_session_resources')->whereIn('pedagogical_resource_id', DB::table('pedagogical_resources')->where('user_id', $actor->id)->pluck('id'))->count());
    }

    #[Test]
    public function an_unsafe_link_in_a_hand_edited_file_refuses_the_resource(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        [$actor, $destination] = $this->freshPersonal();
        $signed = $this->signedBy($file, $actor, function (array $json): array {
            $json['pedagogical_resources'][0]['url'] = 'javascript:alert(1)';
            $json['pedagogical_resources'][1]['id'] = 999;

            return $json;
        });

        $import = $this->upload($destination, $actor, $signed);
        $rows = $this->planFor($import, $actor, $destination)['rows']['pedagogical_resources'];
        $this->assertSame(['new'], array_column($rows, 'classification'));
        $this->confirm($destination, $actor, $import);

        $this->assertSame(['Velho jogo'], DB::table('pedagogical_resources')->where('user_id', $actor->id)->pluck('title')->all());
        $this->assertSame(0, DB::table('pedagogical_resources')->where('url', 'like', 'javascript%')->count());
    }

    #[Test]
    public function in_an_institution_the_resources_are_not_restored_with_the_reason(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        $head = User::factory()->create(['email' => 'responsavel-recursos@example.test']);
        $school = $this->institution($head);
        $signed = $this->signedBy($file, $head);

        $import = $this->upload($school, $head, $signed);
        $rows = $this->planFor($import, $head, $school)['rows']['pedagogical_resources'];

        $this->assertSame(['unsupported', 'unsupported'], array_column($rows, 'classification'));
        $this->assertStringContainsString('instituição', (string) $rows[0]['reason']);
        $this->assertStringNotContainsString('Pictogramas', (string) json_encode($rows, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function a_file_from_before_the_bank_restores_as_before(): void
    {
        $file = $this->backupUpload($this->owner, $this->personal);
        [$actor, $destination] = $this->freshPersonal();
        $signed = $this->signedBy($file, $actor, function (array $json): array {
            $json['schema_version'] = 38;
            unset($json['pedagogical_resources'], $json['pedagogical_resource_links']);
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['pedagogical_resources', 'pedagogical_resource_links']));

            return $json;
        });

        $import = $this->upload($destination, $actor, $signed);
        $this->assertSame([], $this->planFor($import, $actor, $destination)['rows']['pedagogical_resources']);
        $this->confirm($destination, $actor, $import);

        $this->assertSame(0, DB::table('pedagogical_resources')->where('user_id', $actor->id)->count());
        $this->assertSame(1, DB::table('student_goals')->where('created_by', $actor->id)->count());
    }
}
