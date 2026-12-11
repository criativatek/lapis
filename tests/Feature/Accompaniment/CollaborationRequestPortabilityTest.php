<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AcademicPeriod;
use App\Models\Accompaniment;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\CollaborationRequestStatus;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Instrument;
use App\Models\Organization;
use App\Models\SchoolClass;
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
use Tests\Feature\Accompaniment\Concerns\BuildsCollaborationRequestFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Os pedidos de colaboração na exportação pessoal, no restauro e no encerramento de conta
 * (E14; esquema v42). Viajam só os pedidos EXTERNOS do exportador (conta pessoal), com os
 * eventos; restauram-se numa conta pessoal, para a mesma conta, com o contexto que o restauro
 * escreve ou encontra (o acompanhamento, ou a turma e o aluno) e ulids remapeados quando é
 * preciso; numa instituição não; duas vezes nunca duplica; um ficheiro antigo restaura como
 * antes. Encerrar uma conta pessoal apaga-lhes o texto; numa instituição ficam.
 * Exportação e importação REAIS. SÓ DADOS FICTÍCIOS.
 */
class CollaborationRequestPortabilityTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsCollaborationRequestFixtures;
    use RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private SchoolClass $class;

    private Student $enrolledStudent;

    private Student $accompaniedStudent;

    private Accompaniment $accompaniment;

    private CollaborationRequest $byClass;

    private CollaborationRequest $byAccompaniment;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->freezeToday();

        [$this->owner, $this->personal] = $this->personalAccount('Professora Pessoal Fictícia');
        $this->class = $this->makeClass($this->personal, '6.º D', [$this->owner->id => 'owner']);
        $this->enrolledStudent = $this->enrolled($this->personal, $this->class, 'Aluno Turma Fictício', number: 4);
        $this->accompaniedStudent = $this->unenrolled($this->personal, 'R. F.');
        $this->accompaniment = $this->accompany($this->personal, $this->accompaniedStudent, $this->owner, $this->owner);

        $this->byClass = $this->sendRequest($this->owner, $this->personal, $this->enrolledStudent, $this->requestPayload($this->class, [
            'recipient_type' => 'external', 'external_recipient' => 'PARA-QUEM-FICTICIO', 'due_on' => '2026-11-02',
        ]));
        $this->act($this->owner, $this->personal, $this->byClass, 'mark_sent', ['note' => 'NOTA-ENVIO-FICTICIA'])->assertRedirect();
        $this->act($this->owner, $this->personal, $this->byClass, 'follow_up', ['note' => 'NOTA-SEGUIMENTO-FICTICIA'])->assertRedirect();

        $this->byAccompaniment = $this->sendRequest($this->owner, $this->personal, $this->accompaniedStudent, $this->requestPayload('accompaniment:'.$this->accompaniment->ulid, [
            'recipient_type' => 'external', 'external_recipient' => 'OUTRA-PESSOA-FICTICIA', 'kind' => 'consultation',
        ]));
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
     * O ficheiro como se escrito pela conta que o restaura (o autor identifica-se pelo email).
     */
    private function signedBy(UploadedFile $file, User $actor, ?callable $also = null): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-pedidos-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);

        foreach (['accompaniments' => 'professional_email', 'collaboration_requests' => 'author_email'] as $collection => $field) {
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
        $actor = User::factory()->create(['email' => 'destino-pedidos@example.test']);
        $this->grantAccompaniment($actor->personalOrganization());

        return [$actor, $actor->personalOrganization()];
    }

    #[Test]
    public function the_export_carries_the_external_requests_with_their_events_and_no_internal_ids(): void
    {
        $backup = $this->backupJson($this->backupUpload($this->owner, $this->personal));

        $this->assertGreaterThanOrEqual(42, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(BackupSchemaCompatibility::CURRENT, $backup['schema_version']);
        $this->assertContains('collaboration_requests', $backup['capabilities']);
        $this->assertCount(2, $backup['collaboration_requests']);

        $row = collect($backup['collaboration_requests'])->firstWhere('ulid', $this->byClass->ulid);
        $this->assertSame([
            'ulid', 'author_email', 'accompaniment_ulid', 'class_ulid', 'student_ulid', 'kind', 'external_recipient', 'purpose',
            'observations', 'strategies_tried', 'due_on', 'status', 'status_changed_at', 'created_at', 'events',
        ], array_keys($row));
        $this->assertSame($this->class->ulid, $row['class_ulid']);
        $this->assertNull($row['accompaniment_ulid']);
        $this->assertSame('PARA-QUEM-FICTICIO', $row['external_recipient']);
        $this->assertSame('sent', $row['status']);
        $this->assertSame(['created', 'marked_sent', 'follow_up'], array_column($row['events'], 'type'));
        $this->assertSame('NOTA-SEGUIMENTO-FICTICIA', $row['events'][2]['note']);

        $other = collect($backup['collaboration_requests'])->firstWhere('ulid', $this->byAccompaniment->ulid);
        $this->assertSame($this->accompaniment->ulid, $other['accompaniment_ulid']);

        foreach (['id', 'organization_id', 'student_id', 'requester_id', 'actor_id'] as $internal) {
            $this->assertStringNotContainsString("\"{$internal}\"", (string) json_encode($backup['collaboration_requests']));
        }
    }

    #[Test]
    public function an_institutions_internal_requests_never_travel(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $colleague = $this->plainUser('Colega Fictícia');
        $school = $this->institution($head, [$this->owner, $colleague]);
        $class = $this->makeClass($school, '9.º A', [$this->owner->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluno Escola Fictício', number: 1);
        $this->sendRequest($this->owner, $school, $student, $this->requestPayload($class, ['recipient_id' => $colleague->id]));

        $backup = $this->backupJson($this->backupUpload($this->owner, $school));

        $this->assertSame([], $backup['collaboration_requests']);
    }

    #[Test]
    public function the_same_account_restores_them_with_their_context_and_twice_never_duplicates(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor);

        $import = $this->upload($destination, $actor, $file);
        $plan = $this->planFor($import, $actor, $destination);
        $this->assertSame(2, $plan['counts']['collaboration_requests']['new']);
        $this->assertStringNotContainsString('FINALIDADE', (string) json_encode($plan['rows']['collaboration_requests'], JSON_UNESCAPED_UNICODE));

        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $import->fresh()->summary['collaboration_requests_created']);

        $this->inTenant($destination, function () use ($actor): void {
            // The source account still holds the ulids: the restored requests got new ones.
            $byClass = CollaborationRequest::query()->whereNotNull('context_class_id')->sole();

            $this->assertSame((int) $actor->id, (int) $byClass->requester_id);
            $this->assertSame(CollaborationRequestStatus::Sent, $byClass->status);
            $this->assertSame('PARA-QUEM-FICTICIO', $byClass->external_recipient);
            $this->assertSame('FINALIDADE-DO-PEDIDO-FICTICIA', $byClass->purpose);
            $this->assertSame('2026-11-02', $byClass->due_on?->toDateString());
            // The context points at what this restore wrote: the class and the enrolled student.
            $this->assertNotNull($byClass->context_class_id);
            $this->assertTrue($byClass->contextClass->enrollments()->where('student_id', $byClass->student_id)->exists());
            $this->assertSame(['created', 'marked_sent', 'follow_up'], $byClass->events()->orderBy('id')->get()->map(fn (CollaborationRequestEvent $event) => $event->type->value)->all());
            $this->assertSame([(int) $actor->id], $byClass->events()->pluck('actor_id')->map(fn ($id) => (int) $id)->unique()->values()->all());

            $byAccompaniment = CollaborationRequest::query()->whereNotNull('context_accompaniment_id')->sole();
            $anchor = Accompaniment::query()->findOrFail($byAccompaniment->context_accompaniment_id);
            $this->assertSame((int) $actor->id, (int) $anchor->user_id);
            $this->assertSame((int) $anchor->student_id, (int) $byAccompaniment->student_id);

            // Restored, the texts are encrypted at rest again.
            $this->assertStringNotContainsString('FINALIDADE', (string) DB::table('collaboration_requests')->where('id', $byClass->id)->value('purpose'));
        });

        // The restored request opens for the account that restored it.
        $restored = $this->inTenant($destination, fn () => CollaborationRequest::query()->whereNotNull('context_class_id')->sole());
        $this->actAs($actor, $destination)->get("/acompanhamento/pedidos/{$restored->ulid}")->assertOk();

        $second = $this->upload($destination, $actor, $file);
        $this->assertSame(2, $this->planFor($second, $actor, $destination)['counts']['collaboration_requests']['existing']);
    }

    #[Test]
    public function a_ulid_taken_in_another_organization_is_remapped_and_nothing_points_nowhere(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $file = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor);

        // The source still holds both ulids: restoring elsewhere must give the requests new ones.
        $import = $this->upload($destination, $actor, $file);
        $rows = collect($this->planFor($import, $actor, $destination)['rows']['collaboration_requests']);
        $this->assertSame([false, false], $rows->pluck('preserve_ulid')->all());

        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect();

        $this->inTenant($destination, function (): void {
            $this->assertSame(2, CollaborationRequest::query()->count());
            $this->assertSame(0, CollaborationRequest::query()->whereIn('ulid', [$this->byClass->ulid, $this->byAccompaniment->ulid])->count());
        });
    }

    #[Test]
    public function another_accounts_requests_are_not_restored_and_an_institution_restores_none(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $unsigned = $this->backupUpload($this->owner, $this->personal);

        $plan = $this->planFor($this->upload($destination, $actor, $unsigned), $actor, $destination);
        $this->assertSame(2, $plan['counts']['collaboration_requests']['invalid']);

        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->owner]);
        $plan = $this->planFor($this->upload($school, $head, $unsigned), $head, $school);

        $this->assertSame(2, $plan['counts']['collaboration_requests']['unsupported']);
        $this->assertStringContainsString('instituição', (string) $plan['rows']['collaboration_requests'][0]['reason']);
    }

    #[Test]
    public function a_due_date_change_travels_as_an_event_and_restores_and_the_link_to_an_element_never_travels(): void
    {
        // Schema v44: um valor novo num campo que já existia (`events[].type = due_changed`).
        $this->act($this->owner, $this->personal, $this->byClass, 'change_due', ['due_on' => '2026-11-09'])->assertRedirect();
        // Uma ligação a um elemento de avaliação, posta à mão: não pode sair no ficheiro.
        $element = $this->inTenant($this->personal, fn (): Instrument => Instrument::factory()->recycle($this->personal)->create([
            'class_id' => $this->class->id,
            'academic_period_id' => AcademicPeriod::factory()->recycle($this->personal)->create(['academic_year_id' => $this->class->academic_year_id])->id,
            'title' => 'ELEMENTO-QUE-NAO-VIAJA',
        ]));
        DB::table('collaboration_requests')->where('id', $this->byClass->id)->update(['instrument_id' => $element->id]);

        $upload = $this->backupUpload($this->owner, $this->personal);
        $backup = $this->backupJson($upload);

        $this->assertGreaterThanOrEqual(44, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(BackupSchemaCompatibility::CURRENT, $backup['schema_version']);

        $row = collect($backup['collaboration_requests'])->firstWhere('ulid', $this->byClass->ulid);
        $this->assertSame('2026-11-09', $row['due_on']);
        $this->assertSame(['created', 'marked_sent', 'follow_up', 'due_changed'], array_column($row['events'], 'type'));
        $this->assertSame('Prazo alterado de 02/11/2026 para 09/11/2026.', $row['events'][3]['note']);
        $this->assertNull($row['events'][3]['to_status']);
        $this->assertArrayNotHasKey('instrument_ulid', $row);
        $this->assertStringNotContainsString('instrument', (string) json_encode($backup['collaboration_requests']));

        [$actor, $destination] = $this->freshPersonal();
        $import = $this->upload($destination, $actor, $this->signedBy($upload, $actor));
        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        $this->inTenant($destination, function (): void {
            $restored = CollaborationRequest::query()->whereNotNull('context_class_id')->sole();

            $this->assertSame('2026-11-09', $restored->due_on?->toDateString());
            $this->assertNull($restored->instrument_id);
            $events = $restored->events()->orderBy('id')->get();
            $this->assertSame(['created', 'marked_sent', 'follow_up', 'due_changed'], $events->map(fn (CollaborationRequestEvent $event) => $event->type->value)->all());
            $this->assertSame('Prazo alterado de 02/11/2026 para 09/11/2026.', $events[3]->note);
        });
    }

    #[Test]
    public function a_file_of_the_previous_version_restores_as_before(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $previous = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            $json['schema_version'] = 43;

            return $json;
        });

        $import = $this->upload($destination, $actor, $previous);
        $this->assertSame(2, $this->planFor($import, $actor, $destination)['counts']['collaboration_requests']['new']);
        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(2, $this->inTenant($destination, fn () => CollaborationRequest::query()->count()));
    }

    #[Test]
    public function an_older_file_without_the_collection_restores_as_before(): void
    {
        [$actor, $destination] = $this->freshPersonal();
        $older = $this->signedBy($this->backupUpload($this->owner, $this->personal), $actor, function (array $json): array {
            unset($json['collaboration_requests']);
            $json['schema_version'] = 38;
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['collaboration_requests']));

            return $json;
        });

        $plan = $this->planFor($this->upload($destination, $actor, $older), $actor, $destination);

        $this->assertSame([], $plan['rows']['collaboration_requests']);
        $this->assertTrue($plan['can_confirm']);
    }

    #[Test]
    public function closing_a_personal_account_erases_the_request_texts_and_keeps_the_skeleton(): void
    {
        $removed = app(AnonymiseClosedAccount::class)->execute($this->owner);

        $this->assertSame(2, $removed['collaboration_request_texts']);

        $requests = DB::table('collaboration_requests')->get();
        $this->assertCount(2, $requests);
        foreach ($requests as $row) {
            foreach (['external_recipient', 'purpose', 'observations', 'strategies_tried'] as $column) {
                $this->assertNull($row->{$column}, $column);
            }
        }
        $this->assertSame(0, DB::table('collaboration_request_events')->whereNotNull('note')->count());
        $this->assertSame(4, DB::table('collaboration_request_events')->count(), 'The sequence of events stays.');
    }

    #[Test]
    public function in_an_institution_the_requests_stay_as_school_history(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $leaving = User::factory()->create(['name' => 'Professora Que Sai']);
        $colleague = $this->plainUser('Colega Fictícia');
        $school = $this->institution($head, [$leaving, $colleague]);
        $class = $this->makeClass($school, '9.º B', [$leaving->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluno Escola Fictício', number: 2);
        $request = $this->sendRequest($leaving, $school, $student, $this->requestPayload($class, ['recipient_id' => $colleague->id]));

        app(AnonymiseClosedAccount::class)->execute($leaving);

        $this->assertSame('FINALIDADE-DO-PEDIDO-FICTICIA', $this->inTenant($school, fn () => CollaborationRequest::query()->findOrFail($request->id)->purpose));
    }
}
