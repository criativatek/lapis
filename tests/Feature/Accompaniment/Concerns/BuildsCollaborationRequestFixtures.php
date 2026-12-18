<?php

namespace Tests\Feature\Accompaniment\Concerns;

use App\Models\CollaborationRequest;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * O andaime dos testes dos pedidos de colaboração (E14). Cria pedidos pelo PEDIDO HTTP
 * (o caminho real, com a autorização e a validação) e lê-os no âmbito da organização.
 * SÓ DADOS FICTÍCIOS.
 */
trait BuildsCollaborationRequestFixtures
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function requestPayload(SchoolClass|string $context, array $overrides = []): array
    {
        return $overrides + [
            'context' => $context instanceof SchoolClass ? 'class:'.$context->ulid : $context,
            'kind' => 'observation_monitoring',
            'purpose' => 'FINALIDADE-DO-PEDIDO-FICTICIA',
            'observations' => 'OBSERVACOES-RELEVANTES-FICTICIAS',
            'strategies_tried' => 'ESTRATEGIAS-JA-TENTADAS-FICTICIAS',
            'recipient_type' => 'member',
        ];
    }

    /**
     * Cria um pedido pelo pedido HTTP e devolve-o (o mais recente de quem pede).
     *
     * @param  array<string, mixed>  $payload
     */
    protected function sendRequest(User $requester, Organization $organization, Student $student, array $payload): CollaborationRequest
    {
        $this->actAs($requester, $organization)
            ->post("/colaboracao/alunos/{$student->ulid}/pedidos", $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        return $this->inTenant($organization, fn (): CollaborationRequest => CollaborationRequest::query()
            ->where('requester_id', $requester->id)
            ->orderByDesc('id')
            ->firstOrFail());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function act(User $actor, Organization $organization, CollaborationRequest $request, string $action, array $data = []): TestResponse
    {
        return $this->actAs($actor, $organization)->post("/colaboracao/pedidos/{$request->ulid}/eventos", ['action' => $action] + $data);
    }

    protected function fresh(Organization $organization, CollaborationRequest $request): CollaborationRequest
    {
        return $this->inTenant($organization, fn (): CollaborationRequest => CollaborationRequest::query()->whereKey($request->id)->firstOrFail());
    }
}
