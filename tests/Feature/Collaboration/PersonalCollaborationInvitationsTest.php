<?php

namespace Tests\Feature\Collaboration;

use App\Mail\PersonalCollaborationNoticeMail;
use App\Models\CollaborationBlock;
use App\Models\CollaborationInvitation;
use App\Models\CollaborationInvitationStatus;
use App\Models\CollaborationRelationship;
use App\Models\User;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Collaboration\PersonalCollaborationNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\Feature\Collaboration\Concerns\BuildsPersonalCollaborationFixtures;
use Tests\TestCase;

/**
 * CONVITES E RELAÇÕES da colaboração direta entre contas pessoais
 * (docs/colaboracao-entre-contas-pessoais.md, secções 2, 5 e 8): convidar por endereço ou por
 * código, aceitar, recusar (sem o dizer a quem convidou), revogar, expirar, bloquear, os limites,
 * o termo por cada parte — e nada que permita enumerar contas.
 *
 * O relógio fixa-se ANTES de criar dados. SÓ DADOS FICTÍCIOS.
 */
class PersonalCollaborationInvitationsTest extends TestCase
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

        $this->pro = $this->proAccount('Professora Pro Fictícia', 'pro-ficticia@example.test');
        $this->base = $this->baseAccount('Professora Base Fictícia', 'base-ficticia@example.test');
    }

    /**
     * @return array<string, mixed>
     */
    private function colleagues(User $user): array
    {
        return AssertableInertia::fromTestResponse($this->asPersonal($user)->get('/colaboracao/colegas')->assertOk())->toArray()['props'];
    }

    private function invite(User $inviter, string $email, array $extra = []): TestResponse
    {
        return $this->asPersonal($inviter)->post('/colaboracao/colegas/convites', ['email' => $email, ...$extra]);
    }

    #[Test]
    public function an_invitation_by_address_appears_to_the_verified_account_and_its_acceptance_creates_the_relationship(): void
    {
        $this->invite($this->pro, 'BASE-ficticia@example.test', ['introduction' => 'Sou a professora de Português do 7.º B.'])->assertRedirect('/colaboracao/colegas');

        $invitation = CollaborationInvitation::query()->sole();
        $this->assertSame(CollaborationInvitationStatus::Pending, $invitation->status);
        $this->assertSame('2026-10-29', $invitation->expires_at->timezone('Europe/Lisbon')->toDateString(), '14 dias de validade.');
        // O endereço e a apresentação ficam cifrados em repouso.
        $raw = \DB::table('collaboration_invitations')->first();
        $this->assertStringNotContainsString('base-ficticia', (string) $raw->email);
        $this->assertStringNotContainsString('Português', (string) $raw->introduction);

        $received = $this->colleagues($this->base)['received'];
        $this->assertCount(1, $received);
        $this->assertSame('Professora Pro Fictícia', $received[0]['inviter']);
        $this->assertSame('Sou a professora de Português do 7.º B.', $received[0]['introduction']);

        $this->asPersonal($this->base)->post("/colaboracao/colegas/convites/{$invitation->ulid}/resposta", ['response' => 'accept'])->assertRedirect();

        $relationship = CollaborationRelationship::query()->sole();
        $this->assertTrue($relationship->isActive());
        $this->assertNull($invitation->fresh()->email, 'O endereço apaga-se quando deixa de ser preciso.');
        $this->assertSame('Professora Base Fictícia', $this->colleagues($this->pro)['relationships'][0]['name']);
        $this->assertSame('Professora Pro Fictícia', $this->colleagues($this->base)['relationships'][0]['name']);
        $this->assertSame([], $this->colleagues($this->base)['received']);
    }

    #[Test]
    public function inviting_answers_the_same_whether_or_not_the_address_has_an_account_and_only_an_account_gets_an_email(): void
    {
        $existing = $this->invite($this->pro, 'base-ficticia@example.test');
        $missing = $this->invite($this->pro, 'ninguem-ficticio@example.test');

        $this->assertSame($existing->getStatusCode(), $missing->getStatusCode());
        $this->assertSame($existing->headers->get('Location'), $missing->headers->get('Location'));

        $this->assertSame(2, CollaborationInvitation::query()->count());

        // A lista de quem convidou trata os dois da mesma maneira.
        $sent = collect($this->colleagues($this->pro)['sent']);
        $this->assertSame(['Sem resposta', 'Sem resposta'], $sent->pluck('status_label')->all());

        Mail::assertSent(PersonalCollaborationNoticeMail::class, 1);
        Mail::assertSent(PersonalCollaborationNoticeMail::class, fn (PersonalCollaborationNoticeMail $mail): bool => $mail->hasTo('base-ficticia@example.test') && $mail->notice === PersonalCollaborationNotice::Invitation);
    }

    #[Test]
    public function the_invitation_email_carries_no_name_no_introduction_and_no_content(): void
    {
        $this->invite($this->pro, 'base-ficticia@example.test', ['introduction' => 'APRESENTACAO-FICTICIA']);

        Mail::assertSent(PersonalCollaborationNoticeMail::class, function (PersonalCollaborationNoticeMail $mail): bool {
            $body = $mail->render();
            $this->assertSame('Tem um convite de colaboração no Lapispro', $mail->build()->subject);
            $this->assertStringContainsString('Tem um convite de colaboração à espera na sua conta Lapispro.', $body);
            $this->assertStringContainsString('/colaboracao/colegas', $body);

            foreach (['APRESENTACAO-FICTICIA', 'Professora Pro Fictícia', 'pro-ficticia@example.test'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $body);
            }

            return true;
        });
    }

    #[Test]
    public function a_declined_invitation_reads_as_unanswered_for_the_inviter_and_then_expired(): void
    {
        $this->invite($this->pro, 'base-ficticia@example.test');
        $invitation = CollaborationInvitation::query()->sole();

        $this->asPersonal($this->base)->post("/colaboracao/colegas/convites/{$invitation->ulid}/resposta", ['response' => 'decline'])->assertRedirect();
        $this->assertSame(CollaborationInvitationStatus::Declined, $invitation->fresh()->status);
        $this->assertSame('Sem resposta', $this->colleagues($this->pro)['sent'][0]['status_label']);
        $this->assertSame([], $this->colleagues($this->base)['received']);
        $this->assertSame(0, CollaborationRelationship::query()->count());

        $this->travel(15)->days();
        $this->assertSame('Expirado', $this->colleagues($this->pro)['sent'][0]['status_label']);
    }

    #[Test]
    public function an_invitation_expires_after_fourteen_days_and_is_swept_thirty_days_later(): void
    {
        $this->invite($this->pro, 'base-ficticia@example.test');
        $invitation = CollaborationInvitation::query()->sole();

        $this->travel(14)->days();
        $this->travel(1)->minutes();
        $this->assertSame([], $this->colleagues($this->base)['received']);
        $this->asPersonal($this->base)->post("/colaboracao/colegas/convites/{$invitation->ulid}/resposta", ['response' => 'accept'])->assertNotFound();

        $this->artisan('collaboration:sweep-invitations')->assertSuccessful();
        $this->assertSame(CollaborationInvitationStatus::Expired, $invitation->fresh()->status);

        $this->travel(30)->days();
        $this->artisan('collaboration:sweep-invitations')->assertSuccessful();
        $this->assertNull($invitation->fresh());
    }

    #[Test]
    public function the_inviter_revokes_and_the_invitation_disappears(): void
    {
        $this->invite($this->pro, 'base-ficticia@example.test');
        $invitation = CollaborationInvitation::query()->sole();

        $this->asPersonal($this->base)->post("/colaboracao/colegas/convites/{$invitation->ulid}/revogar")->assertNotFound();
        $this->asPersonal($this->pro)->post("/colaboracao/colegas/convites/{$invitation->ulid}/revogar")->assertRedirect();

        $this->assertSame(CollaborationInvitationStatus::Revoked, $invitation->fresh()->status);
        $this->assertSame([], $this->colleagues($this->base)['received']);
    }

    #[Test]
    public function blocking_hides_future_invitations_silently_and_sends_no_email(): void
    {
        $this->invite($this->pro, 'base-ficticia@example.test');
        $invitation = CollaborationInvitation::query()->sole();
        $this->asPersonal($this->base)->post("/colaboracao/colegas/convites/{$invitation->ulid}/resposta", ['response' => 'block'])->assertRedirect();

        $this->assertTrue(CollaborationBlock::between($this->pro->id, $this->base->id));

        Mail::fake();
        $this->travel(45)->days();
        // A resposta a quem convida é a mesma de sempre.
        $this->invite($this->pro, 'base-ficticia@example.test')->assertRedirect('/colaboracao/colegas')->assertSessionHasNoErrors();
        $this->assertSame([], $this->colleagues($this->base)['received']);
        Mail::assertNothingSent();

        // Retirado o bloqueio, os convites voltam a aparecer.
        $block = CollaborationBlock::query()->sole();
        $this->asPersonal($this->base)->post("/colaboracao/colegas/bloqueios/{$block->ulid}/retirar")->assertRedirect();
        $this->assertCount(1, $this->colleagues($this->base)['received']);
    }

    #[Test]
    public function the_daily_and_pending_limits_and_the_repeat_interval_hold_without_revealing_anything(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->invite($this->pro, "pessoa-{$i}@example.test")->assertSessionHasNoErrors();
        }

        $this->invite($this->pro, 'pessoa-11@example.test')->assertSessionHasErrors(['email' => 'Atingiu o limite de 10 convites por dia. Pode convidar de novo amanhã.']);

        $this->travel(1)->days();
        // Repetir ao mesmo endereço enquanto o anterior espera: recusado (é um convite seu, nada sobre o destinatário).
        $this->invite($this->pro, 'pessoa-1@example.test')->assertSessionHasErrors(['email' => 'Já tem um convite à espera de resposta para este endereço.']);

        for ($i = 11; $i <= 20; $i++) {
            $this->invite($this->pro, "pessoa-{$i}@example.test")->assertSessionHasNoErrors();
        }

        $this->travel(1)->days();
        $this->invite($this->pro, 'pessoa-21@example.test')->assertSessionHasErrors(['email' => 'Tem 20 convites à espera de resposta, o máximo. Espere que expirem ou revogue algum.']);
        // Um código conta para os mesmos limites.
        $this->asPersonal($this->pro)->post('/colaboracao/colegas/convites/codigo')->assertSessionHasErrors('email');

        // Depois de expirar (a 2026-10-29), só 30 dias depois.
        $this->travel(13)->days();
        $this->invite($this->pro, 'pessoa-1@example.test')->assertSessionHasErrors(['email' => 'Só pode voltar a convidar este endereço a partir de 28/11/2026.']);
        $this->travel(30)->days();
        $this->invite($this->pro, 'pessoa-1@example.test')->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_introduction_is_short_and_without_links(): void
    {
        $this->invite($this->pro, 'x@example.test', ['introduction' => str_repeat('a', 141)])->assertSessionHasErrors('introduction');
        $this->invite($this->pro, 'x@example.test', ['introduction' => 'Veja https://exemplo.test'])->assertSessionHasErrors(['introduction' => 'A apresentação não pode ter ligações (em «https://exemplo.test»). Se é uma abreviatura ou o fim de uma frase, deixe um espaço depois do ponto.']);
        $this->invite($this->pro, 'x@example.test', ['introduction' => 'Veja exemplo.pt'])->assertSessionHasErrors('introduction');
        $this->assertSame(0, CollaborationInvitation::query()->count());
    }

    #[Test]
    public function a_code_invitation_is_shown_once_and_redeemed_by_a_base_account(): void
    {
        $this->asPersonal($this->pro)->post('/colaboracao/colegas/convites/codigo')->assertRedirect('/colaboracao/colegas');
        $code = $this->colleagues($this->pro)['createdCode'];
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', (string) $code);
        $this->assertNull($this->colleagues($this->pro)['createdCode'], 'Só se mostra uma vez.');
        $this->assertStringNotContainsString((string) $code, (string) \DB::table('collaboration_invitations')->value('code_hash'));

        // O próprio não o resgata; um código errado tem a mesma resposta.
        $this->asPersonal($this->pro)->post('/colaboracao/colegas/convites/resgatar', ['code' => $code])->assertSessionHasErrors(['code' => 'Esse código não é válido ou já expirou.']);
        $this->asPersonal($this->base)->post('/colaboracao/colegas/convites/resgatar', ['code' => 'AAAA-BBBB-CCCC'])->assertSessionHasErrors(['code' => 'Esse código não é válido ou já expirou.']);

        $this->asPersonal($this->base)->post('/colaboracao/colegas/convites/resgatar', ['code' => strtolower((string) $code)])->assertSessionHasNoErrors();
        $this->assertNotNull(CollaborationRelationship::activeBetween($this->pro->id, $this->base->id));

        // Usado, já não serve.
        $third = $this->baseAccount('Terceira Fictícia', 'terceira@example.test');
        $this->asPersonal($third)->post('/colaboracao/colegas/convites/resgatar', ['code' => $code])->assertSessionHasErrors('code');
    }

    #[Test]
    public function redeeming_codes_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->asPersonal($this->base)->post('/colaboracao/colegas/convites/resgatar', ['code' => "ZZZZ-ZZZZ-ZZ{$i}Z"]);
        }

        $this->asPersonal($this->base)->post('/colaboracao/colegas/convites/resgatar', ['code' => 'ZZZZ-ZZZZ-ZZZZ'])
            ->assertSessionHasErrors(['code' => 'Demasiadas tentativas. Tente de novo mais tarde.']);
    }

    #[Test]
    public function a_base_account_does_not_invite_and_an_unverified_account_neither_invites_nor_accepts(): void
    {
        $this->invite($this->base, 'pro-ficticia@example.test')->assertForbidden();
        $this->asPersonal($this->base)->post('/colaboracao/colegas/convites/codigo')->assertForbidden();
        $this->assertFalse($this->colleagues($this->base)['canInvite']);
        $this->assertTrue($this->colleagues($this->base)['canAccept']);

        // Sem o endereço verificado nem sequer se entra (a verificação vem antes), e o convite não lhe aparece.
        $unverified = User::factory()->unverified()->create(['email' => 'por-verificar@example.test']);
        $this->invite($this->pro, 'por-verificar@example.test');
        $this->asPersonal($unverified)->get('/colaboracao/colegas')->assertRedirect();
        $this->asPersonal($unverified)->post('/colaboracao/colegas/convites/resgatar', ['code' => 'AAAA-BBBB-CCCC'])->assertRedirect();
        $this->assertCount(0, app(PersonalCollaboration::class)->invitationsFor($unverified));
        $this->assertFalse(app(PersonalCollaboration::class)->mayAccept($unverified));
        Mail::assertNotSent(PersonalCollaborationNoticeMail::class, fn (PersonalCollaborationNoticeMail $mail): bool => $mail->hasTo('por-verificar@example.test'));
    }

    #[Test]
    public function turning_off_invitations_hides_them_and_turning_off_notices_stops_the_email(): void
    {
        $this->asPersonal($this->base)->post('/colaboracao/colegas/preferencias', ['email_notices' => false, 'accepts_invitations' => true])->assertRedirect();
        $this->invite($this->pro, 'base-ficticia@example.test');
        Mail::assertNothingSent();
        $this->assertCount(1, $this->colleagues($this->base)['received']);

        $this->asPersonal($this->base)->post('/colaboracao/colegas/preferencias', ['email_notices' => true, 'accepts_invitations' => false])->assertRedirect();
        $this->assertSame([], $this->colleagues($this->base)['received']);
    }

    #[Test]
    public function either_party_ends_the_relationship_and_a_new_invitation_can_start_another(): void
    {
        $relationship = $this->relate($this->pro, $this->base);

        $third = $this->baseAccount('Terceira Fictícia', 'terceira@example.test');
        $this->asPersonal($third)->post("/colaboracao/colegas/{$relationship->ulid}/terminar")->assertNotFound();

        $this->asPersonal($this->base)->post("/colaboracao/colegas/{$relationship->ulid}/terminar")->assertRedirect();
        $this->assertFalse($relationship->fresh()->isActive());
        $this->assertSame((int) $this->base->id, (int) $relationship->fresh()->ended_by);
        $this->assertSame([], $this->colleagues($this->pro)['relationships']);

        $this->travel(1)->days();
        $again = $this->relate($this->pro, $this->base);
        $this->assertNotSame($relationship->id, $again->id);

        $this->asPersonal($this->pro)->post("/colaboracao/colegas/{$again->ulid}/terminar")->assertRedirect();
        $this->assertSame((int) $this->pro->id, (int) $again->fresh()->ended_by);
    }

    #[Test]
    public function blocking_from_the_relationship_ends_it(): void
    {
        $relationship = $this->relate($this->pro, $this->base);

        $this->asPersonal($this->base)->post("/colaboracao/colegas/{$relationship->ulid}/bloquear")->assertRedirect();

        $this->assertFalse($relationship->fresh()->isActive());
        $this->assertTrue(CollaborationBlock::between($this->pro->id, $this->base->id));
        $this->assertSame('Professora Pro Fictícia', $this->colleagues($this->base)['blocks'][0]['name']);
    }

    #[Test]
    public function the_audit_keeps_only_ids_and_codes(): void
    {
        $this->invite($this->pro, 'base-ficticia@example.test', ['introduction' => 'APRESENTACAO-FICTICIA']);

        $events = \DB::table('audit_events')->where('event', 'like', 'collaboration%')->get();
        $this->assertNotEmpty($events);
        $this->assertNull($events->first()->organization_id);

        foreach ($events as $event) {
            $this->assertStringNotContainsString('base-ficticia', (string) $event->properties.$event->summary);
            $this->assertStringNotContainsString('APRESENTACAO', (string) $event->properties.$event->summary);
        }
    }
}
