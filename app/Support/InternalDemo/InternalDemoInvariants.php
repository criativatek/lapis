<?php

namespace App\Support\InternalDemo;

use App\Models\Organization;
use App\Models\StudentIdentity;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * As invariantes da conta de demonstração interna, lidas AGORA da base (nunca do que já estava
 * carregado). A sessão de demonstração confere-as à entrada e em cada pedido (`InternalDemoSession`);
 * se alguma falhar, a sessão fecha.
 *
 *  1. a organização tem a marca `is_internal_demo` e é a única com ela;
 *  2. tem um só membro, que é o dono; esse membro não é da equipa (administração ou suporte) e não
 *     pertence a mais nenhuma organização;
 *  3. todos os alunos da organização se chamam «Fictícia N»/«Fictício N»;
 *  4. o isolamento está ativo: nenhum convite ou relação de colaboração, nenhuma partilha entre
 *     contas, nenhum convite de organização e a pesquisa de colegas desligada para essa conta.
 *
 * FALHA FECHADA: um erro a ler a base é um problema, nunca um «está tudo bem».
 */
final class InternalDemoInvariants
{
    public function __construct(private readonly CurrentOrganization $currentOrganization) {}

    /**
     * O que não está como deve; vazio quando tudo se verifica. Só palavras fixas, nunca dados.
     *
     * @return list<string>
     */
    public function problems(Organization $organization): array
    {
        try {
            return $this->check((int) $organization->getKey());
        } catch (Throwable) {
            return ['verificacao_falhou'];
        }
    }

    public function hold(Organization $organization): bool
    {
        return $this->problems($organization) === [];
    }

    /** @return list<string> */
    private function check(int $id): array
    {
        $marked = DB::table('organizations')->where('is_internal_demo', true)->pluck('id')->map(fn (mixed $value): int => (int) $value)->all();

        if ($marked !== [$id]) {
            return ['marca'];
        }

        $problems = [];
        $ownerId = (int) DB::table('organizations')->where('id', $id)->value('owner_id');
        $members = DB::table('organization_memberships')->where('organization_id', $id)->pluck('user_id')->map(fn (mixed $value): int => (int) $value)->all();

        if ($ownerId === 0 || $members !== [$ownerId]) {
            return ['membros'];
        }

        $owner = DB::table('users')->where('id', $ownerId)->first(['is_platform_admin', 'is_support_technician', 'anonymized_at', 'deactivated_at']);

        if ($owner === null || (bool) $owner->is_platform_admin || (bool) $owner->is_support_technician
            || $owner->anonymized_at !== null || $owner->deactivated_at !== null) {
            $problems[] = 'conta';
        }

        if (DB::table('organization_memberships')->where('user_id', $ownerId)->where('organization_id', '!=', $id)->exists()) {
            $problems[] = 'outras_organizacoes';
        }

        if (! $this->onlyFictitiousStudents($id)) {
            $problems[] = 'alunos';
        }

        if (DB::table('collaboration_invitations')->where(fn ($query) => $query->where('inviter_id', $ownerId)->orWhere('invitee_id', $ownerId))->exists()
            || DB::table('collaboration_relationships')->where(fn ($query) => $query->where('user_one_id', $ownerId)->orWhere('user_two_id', $ownerId))->exists()
            || DB::table('cross_account_shares')->where(fn ($query) => $query->where('sender_id', $ownerId)->orWhere('recipient_id', $ownerId)->orWhere('source_organization_id', $id))->exists()
            || DB::table('organization_invitations')->where('organization_id', $id)->exists()
            || DB::table('personal_collaboration_settings')->where('user_id', $ownerId)->where('findable_by_name', true)->exists()) {
            $problems[] = 'isolamento';
        }

        return $problems;
    }

    /** Os nomes estão cifrados: lê-se pelo modelo, dentro da organização. */
    private function onlyFictitiousStudents(int $id): bool
    {
        $organization = Organization::query()->whereKey($id)->firstOrFail();
        $names = $this->currentOrganization->runFor($organization, fn (): array => StudentIdentity::query()->pluck('display_name')->all());

        foreach ($names as $name) {
            if (preg_match(InternalDemo::FICTITIOUS_STUDENT, (string) $name) !== 1) {
                return false;
            }
        }

        return true;
    }
}
