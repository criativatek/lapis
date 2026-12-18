<?php

namespace Tests\Feature\Collaboration\Concerns;

use App\Models\CollaborationInvitation;
use App\Models\CollaborationRelationship;
use App\Models\DirectCollaborationRequest;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * Contas pessoais para a colaboração direta: uma Pro (convida e inicia) e uma Base (aceita,
 * recebe, responde e propõe alternativas). SÓ DADOS FICTÍCIOS.
 */
trait BuildsPersonalCollaborationFixtures
{
    protected function enableCollaboration(): void
    {
        // O relógio primeiro: tudo o que se cria a seguir nasce neste dia.
        $this->travelTo(Carbon::parse('2026-10-15 10:00:00', 'Europe/Lisbon'));
        config(['lapis.personal_collaboration_enabled' => true]);
        $this->withoutDefer();
    }

    protected function proAccount(string $name, string $email): User
    {
        $user = User::factory()->create(['name' => $name, 'email' => $email]);
        $this->subscribeOrganizationTo($user->personalOrganization(), 'pro');

        return $user;
    }

    protected function baseAccount(string $name, string $email): User
    {
        return User::factory()->create(['name' => $name, 'email' => $email]);
    }

    protected function personal(User $user): Organization
    {
        return $user->personalOrganization();
    }

    protected function asPersonal(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $user->personalOrganization()->id]);
    }

    protected function relate(User $inviter, User $invitee): CollaborationRelationship
    {
        $this->asPersonal($inviter)->post('/colaboracao/colegas/convites', ['email' => $invitee->email])->assertRedirect('/colaboracao/colegas');
        $invitation = CollaborationInvitation::query()->where('inviter_id', $inviter->id)->latest('id')->firstOrFail();
        $this->asPersonal($invitee)->post("/colaboracao/colegas/convites/{$invitation->ulid}/resposta", ['response' => 'accept'])->assertRedirect('/colaboracao/colegas');

        return CollaborationRelationship::activeBetween($inviter->id, $invitee->id) ?? $this->fail('Sem relação.');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function directRequest(User $requester, CollaborationRelationship $relationship, array $overrides = []): DirectCollaborationRequest
    {
        $this->asPersonal($requester)->post('/colaboracao/diretos', [
            'relationship' => $relationship->ulid,
            'kind' => 'reflection_advice',
            'purpose' => 'FINALIDADE-DIRETA-FICTICIA',
            ...$overrides,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return DirectCollaborationRequest::query()->where('requester_id', $requester->id)->latest('id')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function gesture(User $actor, DirectCollaborationRequest $request, string $action, array $data = []): TestResponse
    {
        return $this->asPersonal($actor)->post("/colaboracao/diretos/{$request->ulid}/eventos", ['action' => $action, ...$data]);
    }
}
