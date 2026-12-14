<?php

namespace Tests\Feature\Collaboration;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\CollaborationBlock;
use App\Models\CollaborationInvitation;
use App\Models\CollaborationInvitationStatus;
use App\Models\CollaborationRelationship;
use App\Models\DataExport;
use App\Models\DirectCollaborationRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\Feature\Collaboration\Concerns\BuildsPersonalCollaborationFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * O ENSAIO DE FIM DE VIDA da colaboração entre contas pessoais, como teste (0.259.0;
 * docs/colaboracao-entre-contas-pessoais.md, secções 7 e 9). Um cenário inteiro, com dados
 * sintéticos: quatro contas, convites em todos os estados, um bloqueio, pedidos diretos com
 * eventos; depois a exportação de cada parte, a rotina dos convites com o relógio adiantado, o
 * encerramento e a anonimização de uma das contas, e o que fica.
 *
 * Corre também em MySQL 8.0 (a versão de produção) — foi assim que o ensaio se fez a 2026-12-13.
 * O relógio fixa-se ANTES de criar dados. SÓ DADOS FICTÍCIOS.
 */
class PersonalCollaborationEndOfLifeTest extends TestCase
{
    use BuildsPersonalCollaborationFixtures;
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $ana;

    private User $beatriz;

    private User $carla;

    private User $diana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableCollaboration();
        $this->withoutVite();
        Mail::fake();
        Storage::fake('local');

        $this->ana = $this->proAccount('Ana Fictícia', 'ana-ficticia@example.test');
        $this->beatriz = $this->baseAccount('Beatriz Fictícia', 'beatriz-ficticia@example.test');
        $this->carla = $this->baseAccount('Carla Fictícia', 'carla-ficticia@example.test');
        $this->diana = $this->proAccount('Diana Fictícia', 'diana-ficticia@example.test');
    }

    /**
     * @return array<string, mixed>
     */
    private function props(User $user, string $uri): array
    {
        Inertia::flushShared();

        return AssertableInertia::fromTestResponse($this->asPersonal($user)->get($uri)->assertOk())->toArray()['props'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exported(User $user): array
    {
        $this->asPersonal($user)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $user->id)->latest('id')->firstOrFail();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->disk_path)));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        $this->assertSame(51, $json['schema_version']);

        return $json['direct_collaboration_requests'];
    }

    private function invite(User $inviter, string $email): CollaborationInvitation
    {
        $this->asPersonal($inviter)->post('/colaboracao/colegas/convites', ['email' => $email])->assertRedirect('/colaboracao/colegas');

        return CollaborationInvitation::query()->where('inviter_id', $inviter->id)->latest('id')->firstOrFail();
    }

    #[Test]
    public function the_whole_end_of_life_holds_export_sweep_closure_and_what_remains(): void
    {
        // ---- o cenário
        $anaBeatriz = $this->relate($this->ana, $this->beatriz);
        $anaCarla = $this->relate($this->ana, $this->carla);

        $declined = $this->invite($this->diana, $this->ana->email);
        $this->asPersonal($this->ana)->post("/colaboracao/colegas/convites/{$declined->ulid}/resposta", ['response' => 'block'])->assertRedirect();
        $unanswered = $this->invite($this->ana, 'sem-conta@example.test');
        $toAna = $this->invite($this->diana, 'outra-de-diana@example.test');

        $first = $this->directRequest($this->ana, $anaBeatriz, [
            'student_label' => 'A. B. · 7.º B',
            'observations' => 'OBS-DA-ANA',
            'strategies_tried' => 'ESTRATEGIAS-DA-ANA',
        ]);
        $this->gesture($this->beatriz, $first, 'accept', ['note' => 'NOTA-DA-BEATRIZ'])->assertRedirect();
        $this->gesture($this->ana, $first, 'follow_up', ['note' => 'SEGUIMENTO-DA-ANA'])->assertRedirect();

        $second = $this->directRequest($this->ana, $anaBeatriz, ['purpose' => 'SEM-ALUNO-DA-ANA']);
        $this->gesture($this->beatriz, $second, 'propose_alternative', ['note' => 'ALTERNATIVA-DA-BEATRIZ'])->assertRedirect();

        $toCarla = $this->directRequest($this->ana, $anaCarla, ['purpose' => 'SO-PARA-A-CARLA']);

        $this->assertSame(3, DirectCollaborationRequest::query()->count());
        $this->assertSame(1, CollaborationBlock::query()->count());

        // ---- exportação de cada parte: só os pedidos em que é parte, sem ids nem endereços
        $fromAna = $this->exported($this->ana);
        $this->assertSame([$first->ulid, $second->ulid, $toCarla->ulid], array_column($fromAna, 'ulid'));
        $this->assertSame(['requester', 'requester', 'requester'], array_column($fromAna, 'role'));

        $fromBeatriz = $this->exported($this->beatriz);
        $this->assertSame([$first->ulid, $second->ulid], array_column($fromBeatriz, 'ulid'), 'Nunca o pedido à Carla.');
        $this->assertSame(['recipient', 'recipient'], array_column($fromBeatriz, 'role'));
        $this->assertSame('Ana Fictícia', $fromBeatriz[0]['counterpart_name']);
        $this->assertSame('OBS-DA-ANA', $fromBeatriz[0]['observations'], 'O texto da outra parte viaja enquanto conteúdo dirigido a ela.');

        $fromCarla = $this->exported($this->carla);
        $this->assertSame([$toCarla->ulid], array_column($fromCarla, 'ulid'));

        foreach ([$fromAna, $fromBeatriz, $fromCarla] as $rows) {
            $encoded = (string) json_encode($rows);
            foreach (['"id"', '_id"', '@example.test'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $encoded);
            }
        }
        $this->assertStringNotContainsString('SO-PARA-A-CARLA', (string) json_encode($fromBeatriz));

        // ---- a rotina dos convites, com o relógio adiantado
        $this->travel(14)->days();
        $this->travel(1)->minutes();
        $this->artisan('collaboration:sweep-invitations')->expectsOutputToContain('Convites expirados: 2; eliminados: 0.')->assertSuccessful();
        $this->assertSame(CollaborationInvitationStatus::Expired, $unanswered->fresh()->status);
        $this->assertNull($unanswered->fresh()->email, 'O endereço sai quando o convite expira.');
        $this->assertSame(CollaborationInvitationStatus::Expired, $toAna->fresh()->status);
        $this->assertSame(CollaborationInvitationStatus::Declined, $declined->fresh()->status);

        $this->travel(30)->days();
        $this->artisan('collaboration:sweep-invitations')->expectsOutputToContain('eliminados: 3.')->assertSuccessful();
        $this->assertNull($unanswered->fresh());
        $this->assertNull($declined->fresh());
        $this->assertNull($toAna->fresh());
        $this->assertSame(2, CollaborationInvitation::query()->where('status', 'accepted')->count(), 'Os aceites ficam, ligados à relação.');

        // ---- encerramento e anonimização da Ana
        $removed = app(AnonymiseClosedAccount::class)->execute($this->ana);
        $this->assertSame(2, $removed['personal_collaboration_relationships_ended']);
        $this->assertSame(3, $removed['personal_collaboration_request_texts_erased']);
        $this->assertSame(1, $removed['personal_collaboration_event_notes_erased']);
        $this->assertSame(2, $removed['personal_collaboration_invitations_deleted']);
        $this->assertSame(1, $removed['personal_collaboration_blocks_deleted']);

        $this->assertSame(0, CollaborationRelationship::query()->active()->count());
        $this->assertSame(0, CollaborationInvitation::query()->count());
        $this->assertSame(0, CollaborationBlock::query()->count());

        foreach (DB::table('direct_collaboration_requests')->get() as $row) {
            foreach (['student_label', 'purpose', 'observations', 'strategies_tried'] as $column) {
                $this->assertNull($row->{$column}, "{$column} do pedido da Ana.");
            }
        }

        // A Beatriz lê «Conta encerrada», mantém o que escreveu e só pode cancelar o compromisso.
        $detail = $this->props($this->beatriz, "/colaboracao/diretos/{$first->ulid}")['request'];
        $this->assertSame('Conta encerrada', $detail['requester']);
        $this->assertSame(['cancel_commitment'], $detail['actions']);
        $this->assertTrue($detail['relationship_ended']);
        $notes = array_values(array_filter(array_column($detail['events'], 'note')));
        $this->assertSame(['NOTA-DA-BEATRIZ'], $notes);

        // A exportação da Beatriz depois do encerramento: o esqueleto, o nome «Conta encerrada» e o que ela escreveu.
        $after = $this->exported($this->beatriz);
        $this->assertSame([$first->ulid, $second->ulid], array_column($after, 'ulid'));
        $this->assertSame('Conta encerrada', $after[0]['counterpart_name']);
        $this->assertNull($after[0]['purpose']);
        $this->assertNull($after[0]['student_label']);
        $this->assertSame(['created', 'accepted', 'follow_up'], array_column($after[0]['events'], 'type'));
        $this->assertSame([null, 'NOTA-DA-BEATRIZ', null], array_column($after[0]['events'], 'note'));
        $this->assertSame('ALTERNATIVA-DA-BEATRIZ', $after[1]['events'][1]['note']);
        $this->assertStringNotContainsString('ana-ficticia', (string) json_encode($after));

        // ---- o que fica, e até quando: o esqueleto dos três pedidos e as relações terminadas, enquanto a
        // conta da outra parte existir; a rotina dos convites, mais tarde, não toca em nada disto.
        $this->travel(60)->days();
        $this->artisan('collaboration:sweep-invitations')->assertSuccessful();
        $this->assertSame(3, DirectCollaborationRequest::query()->count());
        $this->assertSame(6, DB::table('direct_collaboration_request_events')->count());
        $this->assertSame(2, CollaborationRelationship::query()->whereNotNull('ended_at')->count());
    }

    #[Test]
    public function a_closed_account_can_no_longer_be_reached_and_the_other_party_can_only_withdraw(): void
    {
        $relationship = $this->relate($this->ana, $this->beatriz);
        $request = $this->directRequest($this->ana, $relationship);
        // Um convite por endereço ainda sem resposta, dirigido à conta que vai fechar.
        $pending = $this->invite($this->diana, 'beatriz-ficticia@example.test');

        app(AnonymiseClosedAccount::class)->execute($this->beatriz);

        // Não tem quem o veja (o endereço da conta mudou com a anonimização): fica pendente até expirar, o
        // endereço cifrado sai ao expirar e a linha 30 dias depois — a regra de qualquer convite sem resposta.
        $this->assertSame(CollaborationInvitationStatus::Pending, $pending->fresh()->status);
        $this->assertNull($pending->fresh()->invitee_id);
        $this->travel(14)->days();
        $this->travel(1)->minutes();
        $this->artisan('collaboration:sweep-invitations')->assertSuccessful();
        $this->assertNull($pending->fresh()->email);
        $this->travel(30)->days();
        $this->artisan('collaboration:sweep-invitations')->assertSuccessful();
        $this->assertNull($pending->fresh());

        // A Ana não tem com quem iniciar um pedido novo, e o pedido antigo não aceita gestos que não sejam retirar.
        $this->assertSame([], $this->props($this->ana, '/colaboracao/diretos/novo')['relationships']);
        $this->assertSame(['withdraw'], $this->props($this->ana, "/colaboracao/diretos/{$request->ulid}")['request']['actions']);
        $this->assertSame('Conta encerrada', $this->props($this->ana, "/colaboracao/diretos/{$request->ulid}")['request']['recipient_label']);

        // Convidar o endereço antigo responde como sempre e fica um convite que ninguém vê: expira e é eliminado.
        $this->asPersonal($this->ana)->post('/colaboracao/colegas/convites', ['email' => 'beatriz-ficticia@example.test'])->assertRedirect('/colaboracao/colegas');
        $this->assertNull(CollaborationInvitation::query()->latest('id')->firstOrFail()->invitee_id);
    }
}
