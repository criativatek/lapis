<?php

namespace Tests\Feature\Collaboration;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\CollaborationInvitation;
use App\Models\CollaborationRelationship;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DirectCollaborationRequest;
use App\Models\User;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\Feature\Collaboration\Concerns\BuildsPersonalCollaborationFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * A CHAVE, O FIM DE VIDA E A PORTABILIDADE da colaboração direta entre contas pessoais
 * (docs/colaboracao-entre-contas-pessoais.md, secções 7 e 9):
 *
 *  - desligada (o estado de produção), todas as rotas respondem 404 e nada aparece na
 *    navegação, na lista «Colaboração» nem nos dados partilhados;
 *  - o encerramento de uma conta termina as relações e apaga o texto que ela escreveu;
 *  - a exportação pessoal (esquema v47) leva os pedidos em que participou, e o restauro não
 *    recria nada;
 *  - a migração é idempotente e a reversão recusa-se com dados.
 *
 * O relógio fixa-se ANTES de criar dados. SÓ DADOS FICTÍCIOS.
 */
class PersonalCollaborationLifecycleTest extends TestCase
{
    use BuildsPersonalCollaborationFixtures;
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $pro;

    private User $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableCollaboration();
        $this->withoutVite();
        Mail::fake();
        Storage::fake('local');

        $this->pro = $this->proAccount('Professora Pro Fictícia', 'pro-ficticia@example.test');
        $this->base = $this->baseAccount('Professora Base Fictícia', 'base-ficticia@example.test');
    }

    /**
     * @return array<string, mixed>
     */
    private function props(User $user, string $uri): array
    {
        Inertia::flushShared();

        return AssertableInertia::fromTestResponse($this->asPersonal($user)->get($uri)->assertOk())->toArray()['props'];
    }

    // ------------------------------------------------------------ a chave

    #[Test]
    public function switched_off_every_route_is_404_and_nothing_shows_in_the_menu_the_list_or_the_shared_data(): void
    {
        $relationship = $this->relate($this->pro, $this->base);
        $request = $this->directRequest($this->pro, $relationship);
        $invitation = CollaborationInvitation::query()->sole();

        $withKey = $this->props($this->base, '/dashboard');
        $this->assertArrayHasKey('personalCollaborationAwaiting', $withKey);

        config(['lapis.personal_collaboration_enabled' => false]);
        Mail::fake();

        $names = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), 'personal-collaboration.')) {
                $names[] = (string) $route->getName();
                $this->assertContains('personal-collaboration', $route->gatherMiddleware());
            }
        }
        // 14 na 0.254.0, mais as duas da denúncia (0.259.0).
        $this->assertCount(19, $names);

        $this->asPersonal($this->pro)->get('/colaboracao/colegas')->assertNotFound();
        $this->asPersonal($this->pro)->get('/colaboracao/diretos/novo')->assertNotFound();
        $this->asPersonal($this->pro)->get("/colaboracao/diretos/{$request->ulid}")->assertNotFound();
        $this->asPersonal($this->pro)->post('/colaboracao/diretos', ['relationship' => $relationship->ulid, 'kind' => 'reflection_advice', 'purpose' => 'X'])->assertNotFound();
        $this->asPersonal($this->base)->post("/colaboracao/diretos/{$request->ulid}/eventos", ['action' => 'accept'])->assertNotFound();
        $this->asPersonal($this->pro)->post('/colaboracao/colegas/convites', ['email' => 'alguem@example.test'])->assertNotFound();
        $this->asPersonal($this->pro)->post('/colaboracao/colegas/convites/codigo')->assertNotFound();
        $this->asPersonal($this->base)->post('/colaboracao/colegas/convites/resgatar', ['code' => 'AAAA-BBBB-CCCC'])->assertNotFound();
        $this->asPersonal($this->base)->post("/colaboracao/colegas/convites/{$invitation->ulid}/resposta", ['response' => 'accept'])->assertNotFound();
        $this->asPersonal($this->pro)->post("/colaboracao/colegas/convites/{$invitation->ulid}/revogar")->assertNotFound();
        $this->asPersonal($this->pro)->post("/colaboracao/colegas/{$relationship->ulid}/terminar")->assertNotFound();
        $this->asPersonal($this->pro)->post("/colaboracao/colegas/{$relationship->ulid}/bloquear")->assertNotFound();
        $this->asPersonal($this->pro)->post('/colaboracao/colegas/preferencias', ['email_notices' => true, 'accepts_invitations' => true])->assertNotFound();
        $this->assertSame(1, DirectCollaborationRequest::query()->count(), 'Nada mudou.');
        Mail::assertNothingSent();

        $dashboard = $this->props($this->base, '/dashboard');
        $this->assertArrayNotHasKey('personalCollaborationAwaiting', $dashboard);
        $this->assertStringNotContainsString('/colaboracao/colegas', json_encode($dashboard['nav']));

        // A lista «Colaboração» de uma conta pessoal fica exatamente como era: os pedidos
        // externos, sem separadores nem pedidos diretos.
        $list = $this->props($this->base, '/colaboracao/pedidos');
        $this->assertArrayNotHasKey('direct', $list);
        $this->assertSame('sent', $list['tab']);
        $this->assertSame([], $list['requests']);
        $this->assertSame(0, $list['awaiting']);
    }

    #[Test]
    public function switched_off_the_shared_props_and_the_list_are_byte_for_byte_as_before(): void
    {
        config(['lapis.personal_collaboration_enabled' => false]);

        $props = $this->props($this->pro, '/colaboracao/pedidos');
        $this->assertSame(['tab', 'personal', 'requests', 'awaiting', 'canCreate', 'area'], array_values(array_diff(array_keys($props), array_keys($this->props($this->pro, '/dashboard')))));
    }

    // ------------------------------------------------------------ encerramento

    #[Test]
    public function closing_an_account_ends_its_relationships_and_erases_only_what_it_wrote(): void
    {
        $relationship = $this->relate($this->pro, $this->base);
        $request = $this->directRequest($this->pro, $relationship, ['student_label' => 'A. B.', 'observations' => 'OBS-FICTICIA']);
        $this->gesture($this->base, $request, 'accept', ['note' => 'NOTA-DA-BASE'])->assertRedirect();
        $this->gesture($this->pro, $request, 'follow_up', ['note' => 'NOTA-DA-PRO'])->assertRedirect();

        $removed = app(AnonymiseClosedAccount::class)->execute($this->pro);

        $this->assertSame(1, $removed['personal_collaboration_relationships_ended']);
        $this->assertSame(1, $removed['personal_collaboration_request_texts_erased']);
        $this->assertFalse($relationship->fresh()->isActive());
        $this->assertSame(0, CollaborationInvitation::query()->count());

        $row = DB::table('direct_collaboration_requests')->first();
        foreach (['student_label', 'purpose', 'observations', 'strategies_tried'] as $column) {
            $this->assertNull($row->{$column}, $column);
        }

        $notes = $request->events()->orderBy('id')->get();
        $this->assertCount(3, $notes, 'O esqueleto fica: a sequência dos eventos.');
        $this->assertSame([null, 'NOTA-DA-BASE', null], $notes->pluck('note')->all(), 'A outra parte fica com o que escreveu.');

        // Quem ficou lê «Conta encerrada» e só pode cancelar o compromisso.
        $detail = $this->props($this->base, "/colaboracao/diretos/{$request->ulid}")['request'];
        $this->assertSame('Conta encerrada', $detail['requester']);
        $this->assertSame(['cancel_commitment'], $detail['actions']);
        $this->assertTrue($detail['relationship_ended']);
    }

    // ------------------------------------------------------------ exportação e restauro

    private function backup(User $user): UploadedFile
    {
        $this->asPersonal($user)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $user->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function backupJson(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        return $json;
    }

    #[Test]
    public function the_personal_export_carries_the_requests_each_party_took_part_in_and_a_restore_recreates_nothing(): void
    {
        $relationship = $this->relate($this->pro, $this->base);
        $request = $this->directRequest($this->pro, $relationship, ['student_label' => 'A. B.', 'kind' => 'other', 'kind_other' => 'Transição de ciclo']);
        $this->gesture($this->base, $request, 'propose_alternative', ['note' => 'ALTERNATIVA-DA-BASE'])->assertRedirect();

        $fromPro = $this->backupJson($this->backup($this->pro));
        $this->assertSame(56, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(56, $fromPro['schema_version']);
        $this->assertContains('direct_collaboration_requests', $fromPro['capabilities']);
        $row = $fromPro['direct_collaboration_requests'][0];
        $this->assertSame('requester', $row['role']);
        $this->assertSame('Professora Base Fictícia', $row['counterpart_name']);
        $this->assertSame('A. B.', $row['student_label']);
        $this->assertSame('other', $row['kind']);
        $this->assertSame('Transição de ciclo', $row['kind_other']);
        $this->assertSame([['created', 'self'], ['alternative_proposed', 'counterpart']], array_map(fn (array $event): array => [$event['type'], $event['by']], $row['events']));
        $this->assertSame('ALTERNATIVA-DA-BASE', $row['events'][1]['note']);
        foreach (['"id"', 'requester_id', 'recipient_id', 'relationship_id', 'actor_id', 'base-ficticia@example.test'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, (string) json_encode($fromPro['direct_collaboration_requests']));
        }

        $fromBase = $this->backupJson($this->backup($this->base));
        $this->assertSame('recipient', $fromBase['direct_collaboration_requests'][0]['role']);
        $this->assertSame([['created', 'counterpart'], ['alternative_proposed', 'self']], array_map(fn (array $event): array => [$event['type'], $event['by']], $fromBase['direct_collaboration_requests'][0]['events']));

        // O restauro, noutra conta, não recria relações nem pedidos.
        $actor = User::factory()->create(['email' => 'destino-direto@example.test']);
        $destination = $actor->personalOrganization();
        $this->subscribeOrganizationTo($destination, 'pro');
        $file = $this->backup($this->pro);
        $this->asPersonal($actor)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();
        $this->asPersonal($actor)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('imported', $import->fresh()->status->value);

        $this->assertSame(1, DirectCollaborationRequest::query()->count());
        $this->assertSame(1, CollaborationRelationship::query()->count());
    }

    // ------------------------------------------------------------ migração

    #[Test]
    public function the_migration_is_idempotent_writes_nothing_and_refuses_to_reverse_with_data(): void
    {
        $migration = require base_path('database/migrations/2027_01_20_000100_create_personal_collaboration_tables.php');
        // A migração posterior com chaves para estas tabelas (0.260.0) sai primeiro e volta depois,
        // como num rollback real: o SQLite não recusa o DROP; o MySQL recusa.
        $later = require base_path('database/migrations/2027_01_30_000100_link_direct_collaboration_requests_to_contexts.php');

        $latest = require base_path('database/migrations/2027_02_01_000100_allow_moment_changed_on_direct_collaboration_events.php');

        $migration->up();
        $this->assertTrue(Schema::hasTable('direct_collaboration_requests'));

        $latest->down();
        $later->down();
        $migration->down();
        $this->assertFalse(Schema::hasTable('collaboration_invitations'));
        $migration->up();
        $migration->up();
        $later->up();
        $latest->up();
        $this->assertTrue(Schema::hasTable('collaboration_invitations'));
        $this->assertTrue(Schema::hasTable('direct_collaboration_request_links'));
        foreach (['personal_collaboration_settings', 'collaboration_invitations', 'collaboration_relationships', 'collaboration_blocks', 'direct_collaboration_requests', 'direct_collaboration_request_events'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }

        $this->relate($this->pro, $this->base);

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }
}
