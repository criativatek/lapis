<?php

namespace App\Support\Collaboration;

use App\Models\CollaborationBlock;
use App\Models\CollaborationInvitation;
use App\Models\CollaborationInvitationChannel;
use App\Models\CollaborationInvitationStatus;
use App\Models\CollaborationRelationship;
use App\Models\CollaborationRequestStatus;
use App\Models\DirectCollaborationRequest;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\PersonalCollaborationSetting;
use App\Models\User;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use App\Support\InternalDemo\InternalDemo;
use App\Support\PilotSandbox\PilotSandbox;
use App\Support\Privacy\BlindIndex;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * O ÚNICO SÍTIO que responde a «esta pessoa participa na colaboração direta entre contas
 * pessoais, e o que pode fazer nela?» (docs/colaboracao-entre-contas-pessoais.md).
 *
 * DESLIGADA POR CHAVE (`lapis.personal_collaboration_enabled`): sem ela, nada participa —
 * as rotas respondem 404, a navegação e os dados partilhados ficam como eram.
 *
 * A PARTIR DA CONTA PESSOAL. A relação é entre pessoas e cada uma participa a partir da sua
 * organização pessoal: as capacidades leem-se dessa organização, seja qual for a organização em
 * que a pessoa está a trabalhar. `collaboration` (Base) chega para aceitar e terminar relações,
 * receber, responder e propor alternativas; `collaboration_initiate` (Pro) acrescenta convidar e
 * iniciar pedidos diretos. Só contas com o endereço verificado convidam ou aceitam.
 */
final class PersonalCollaboration
{
    /**
     * A FRASE DE MINIMIZAÇÃO (0.259.0), num só sítio: no convite, no formulário do pedido direto,
     * na página de um pedido direto e no texto de ajuda de «Colegas». Viaja como prop, para que
     * um teste do servidor a possa ler. Sem caixa de confirmação: informa, não bloqueia.
     */
    public const DATA_NOTICE = 'Comunique apenas os dados necessários, a profissionais autorizados a intervir no percurso do aluno, e de acordo com as regras e instruções da sua escola.';

    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly CurrentOrganization $currentOrganization,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('lapis.personal_collaboration_enabled', false);
    }

    /**
     * @return array{invitation_days: int, invitations_per_day: int, pending_invitations: int, repeat_after_days: int, purge_after_days: int, introduction_max: int, code_attempts_per_hour: int}
     */
    public static function limits(): array
    {
        $limits = (array) config('lapis.personal_collaboration', []);

        return [
            'invitation_days' => (int) ($limits['invitation_days'] ?? 14),
            'invitations_per_day' => (int) ($limits['invitations_per_day'] ?? 10),
            'pending_invitations' => (int) ($limits['pending_invitations'] ?? 20),
            'repeat_after_days' => (int) ($limits['repeat_after_days'] ?? 30),
            'purge_after_days' => (int) ($limits['purge_after_days'] ?? 30),
            'introduction_max' => (int) ($limits['introduction_max'] ?? 140),
            'code_attempts_per_hour' => (int) ($limits['code_attempts_per_hour'] ?? 10),
        ];
    }

    public function personalOrganization(User $user): ?Organization
    {
        // A trabalhar na própria conta pessoal, é a organização já resolvida: nenhuma consulta (o
        // Painel tem orçamento).
        if ($this->currentOrganization->isResolved()) {
            $current = $this->currentOrganization->get();

            if ($current->isPersonal() && ! $current->isPilotSandbox() && (int) $current->owner_id === (int) $user->getKey()) {
                return $current;
            }
        }

        return $user->personalOrganization();
    }

    /**
     * O estado da capacidade `collaboration` na conta pessoal (Locked sem conta pessoal).
     */
    public function state(User $user): AccessState
    {
        $personal = $this->personalOrganization($user);

        return $personal === null ? AccessState::Locked : $this->entitlements->accessStateFor($personal, 'collaboration');
    }

    /**
     * O SUPORTE EM SESSÃO DE ACOMPANHAMENTO NÃO PARTICIPA: as rotas dos pedidos diretos já lhe
     * respondem 404 (RequirePersonalCollaboration); aqui fecha-se o resto — a lista, a contagem, os
     * estados nos contextos de origem, o calendário e a lista de colegas do formulário.
     */
    private static function inSupportSession(): bool
    {
        $request = request();

        return $request->hasSession() && $request->session()->has('impersonator_id');
    }

    /** Participa (vê a área, recebe, responde)? Com a chave ligada e `collaboration` na conta pessoal. */
    public function participates(User $user): bool
    {
        // A conta de demonstração interna não colabora com ninguém (`InternalDemo`).
        return self::enabled() && ! self::inSupportSession() && $user->anonymized_at === null
            && ! InternalDemo::involvesUser($user)
            // Nem a partir da organização de ensaio: a pessoa volta à sua para isso (`PilotSandbox`).
            && ! PilotSandbox::isCurrent()
            && $this->state($user) !== AccessState::Locked;
    }

    /** Pode aceitar convites e resgatar códigos (endereço verificado, capacidade com escrita). */
    public function mayAccept(User $user): bool
    {
        return $this->participates($user) && $user->hasVerifiedEmail() && $this->state($user) === AccessState::Allowed;
    }

    /** Pode convidar e iniciar pedidos diretos (Pro: `collaboration_initiate`; endereço verificado). */
    public function mayInitiate(User $user): bool
    {
        if (! $this->mayAccept($user)) {
            return false;
        }

        $personal = $this->personalOrganization($user);

        return $personal !== null && $this->entitlements->allowsFor($personal, 'collaboration_initiate');
    }

    // ------------------------------------------------------------ convites

    public static function emailHash(string $email): string
    {
        return BlindIndex::of('collaboration-invitation:'.mb_strtolower(trim($email)));
    }

    /**
     * O índice de um convite feito a partir da pesquisa: da PESSOA, nunca do endereço. Com o do
     * endereço, um convite por email à mesma pessoa diria a quem convida que aquele endereço é dela.
     */
    public static function personHash(User $user): string
    {
        return BlindIndex::of('collaboration-invitation-person:'.$user->getKey());
    }

    /**
     * Os convites POR ENDEREÇO e os feitos pelo nome que esta pessoa pode ver agora: com o endereço
     * VERIFICADO, por responder e dentro da validade, de quem ela não bloqueou — e nenhum, se
     * desligou a receção de convites. De cada pessoa só um, e nenhum de quem já é colega: quem
     * convidou pelos dois meios não aparece duas vezes.
     *
     * @return Collection<int, CollaborationInvitation>
     */
    public function invitationsFor(User $user): Collection
    {
        if (! $user->hasVerifiedEmail() || ! PersonalCollaborationSetting::acceptsInvitations($user)) {
            return new Collection;
        }

        $invitations = CollaborationInvitation::query()
            ->where('channel', CollaborationInvitationChannel::Email->value)
            ->whereIn('email_hash', [self::emailHash((string) $user->email), self::personHash($user)])
            ->where('status', CollaborationInvitationStatus::Pending->value)
            ->where('expires_at', '>', now())
            ->where('inviter_id', '!=', $user->getKey())
            ->whereNotIn('inviter_id', CollaborationBlock::query()->where('blocker_id', $user->getKey())->select('blocked_id'))
            ->with('inviter:id,name')
            ->orderBy('created_at')
            ->get();

        if ($invitations->isEmpty()) {
            return $invitations;
        }

        $colleagues = $this->activeRelationships($user)->map(fn (CollaborationRelationship $relationship): int => $relationship->otherId($user))->all();

        // Um convite de alguém com quem já colabora não precisa de resposta: aceitá-lo não muda nada.
        return $invitations->unique('inviter_id')
            ->reject(fn (CollaborationInvitation $invitation): bool => in_array((int) $invitation->inviter_id, $colleagues, true))
            ->values();
    }

    // ------------------------------------------------------------ relações

    /**
     * As relações EM VIGOR desta pessoa, com a outra parte carregada.
     *
     * @return Collection<int, CollaborationRelationship>
     */
    public function activeRelationships(User $user): Collection
    {
        return CollaborationRelationship::query()->of($user)->active()
            ->with(['userOne:id,name,anonymized_at', 'userTwo:id,name,anonymized_at'])
            ->orderBy('started_at')
            ->get();
    }

    // ------------------------------------------------------------ contagem

    /**
     * A CONTAGEM DA NAVEGAÇÃO (só um número, nunca conteúdo): os convites que esperam resposta,
     * os pedidos diretos recebidos por responder e as alternativas propostas aos seus pedidos.
     */
    public function awaitingCount(User $user): int
    {
        if (! $this->participates($user)) {
            return 0;
        }

        $toAnswer = DirectCollaborationRequest::query()
            ->where('recipient_id', $user->getKey())
            ->where('status', CollaborationRequestStatus::Sent->value)
            ->whereHas('relationship', fn (Builder $relationship) => $relationship->whereNull('ended_at'))
            ->count();

        $alternatives = DirectCollaborationRequest::query()
            ->where('requester_id', $user->getKey())
            ->where('status', CollaborationRequestStatus::AlternativeProposed->value)
            ->whereHas('relationship', fn (Builder $relationship) => $relationship->whereNull('ended_at'))
            ->count();

        return $toAnswer + $alternatives + $this->invitationsFor($user)->count();
    }

    // ------------------------------------------------------------ preferência institucional

    /**
     * As instituições (organizações que não são pessoais) de que AS DUAS pessoas são membros.
     * Quando existe alguma, a interface propõe o pedido interno — sem o impor
     * (docs/colaboracao-entre-contas-pessoais.md, secção 2).
     *
     * @return Collection<int, Organization>
     */
    public function sharedInstitutions(User $one, User $two): Collection
    {
        return Organization::query()
            ->where('type', '!=', OrganizationType::Personal->value)
            ->whereHas('members', fn (Builder $members) => $members->whereKey($one->getKey()))
            ->whereHas('members', fn (Builder $members) => $members->whereKey($two->getKey()))
            ->orderBy('name')
            ->get(['id', 'ulid', 'name', 'type']);
    }
}
