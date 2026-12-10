<?php

namespace App\Policies;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Auth\Access\Response;

/**
 * Quem gere os acompanhamentos (E13, incremento C; D5).
 *
 * UM SÓ MÉTODO DECIDE «QUEM ATRIBUI E TERMINA»: `mayManageAssignments`. Hoje é o
 * responsável da organização (`$user->owns()`) numa instituição, e o próprio
 * titular numa conta pessoal; delegar a competência a outra função (a coordenação
 * da equipa multidisciplinar, por exemplo) muda-se aqui, num só sítio, e nenhum
 * controlador é tocado. Não há matriz de papéis.
 *
 * GERIR NÃO É LER. Atribuir, listar e terminar não dão acesso ao conteúdo: o
 * `purpose`, a `shared_note` e o que se registar sobre o aluno só os lê quem
 * acompanha (StudentPolicy::viewAccompanied) — o responsável vê QUEM acompanha
 * QUEM, com que responsabilidade e entre que datas, porque gere essa atribuição.
 *
 * Quem não está relacionado com o acompanhamento recebe 404 (`denyAsNotFound`):
 * nem a existência se confirma.
 */
class AccompanimentPolicy
{
    /** A lista dos acompanhamentos do próprio utilizador, na organização corrente. */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Criar um acompanhamento PARA SI, sem passar por ninguém: só numa conta
     * pessoal, onde quem acompanha e quem atribui é a mesma pessoa. Numa
     * instituição o profissional não se atribui alunos — pede ao responsável.
     */
    public function createOwn(User $user, Organization $organization): Response
    {
        if ($organization->type === OrganizationType::Personal && $user->owns($organization)) {
            return Response::allow();
        }

        return Response::deny((string) __('Numa instituição, os acompanhamentos são atribuídos pelo responsável da organização.'));
    }

    /**
     * Atribuir um aluno da organização a um membro — A competência institucional.
     * Atribuir NÃO dá acesso indiscriminado: o profissional só lê o que a tabela
     * de leitura lhe abre (StudentReadingTable).
     */
    public function assign(User $user, Organization $organization): Response
    {
        if ($organization->type !== OrganizationType::Institutional) {
            return Response::deny((string) __('Só uma instituição atribui acompanhamentos a outros profissionais.'));
        }

        return $this->mayManageAssignments($user, $organization)
            ? Response::allow()
            : Response::deny((string) __('Só o responsável da organização atribui acompanhamentos.'));
    }

    /**
     * A lista das atribuições da organização (quem acompanha quem): a mesma
     * competência de `assign`, e nunca o conteúdo dos acompanhamentos.
     */
    public function viewOrganizationAssignments(User $user, Organization $organization): bool
    {
        return $organization->type === OrganizationType::Institutional
            && $this->mayManageAssignments($user, $organization);
    }

    /**
     * Terminar. Numa conta pessoal, o próprio; numa instituição, quem gere as
     * atribuições — o profissional não termina o que lhe foi atribuído.
     */
    public function end(User $user, Accompaniment $accompaniment): Response
    {
        $organization = $this->organizationOf($accompaniment);

        $allowed = $organization->type === OrganizationType::Personal
            ? (int) $accompaniment->user_id === (int) $user->getKey() && $user->owns($organization)
            : $this->mayManageAssignments($user, $organization);

        return $allowed ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * REATRIBUIR (continuidade, §10.19): terminar este acompanhamento e criar o mesmo, com
     * outro profissional, num só ato. É a soma das duas competências que já existem — terminar
     * e atribuir —, por isso só numa instituição e só a quem gere as atribuições. Um
     * acompanhamento já terminado não se reatribui (atribui-se de novo). 404 aos outros.
     */
    public function reassign(User $user, Accompaniment $accompaniment): Response
    {
        $organization = $this->organizationOf($accompaniment);

        $allowed = $organization->type === OrganizationType::Institutional
            && $this->mayManageAssignments($user, $organization)
            && $accompaniment->ended_at === null
            && ($accompaniment->ends_on === null || $accompaniment->ends_on->toDateString() >= $organization->today()->toDateString());

        return $allowed ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * Escrever a finalidade e a informação partilhada: só quem acompanha, e só
     * enquanto o acompanhamento está em vigor. Nem o responsável que o atribuiu.
     */
    public function updateContent(User $user, Accompaniment $accompaniment): Response
    {
        return (int) $accompaniment->user_id === (int) $user->getKey() && $accompaniment->isCurrent()
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * Alterar a responsabilidade, o início e o fim previsto depois de criado. Numa conta
     * pessoal, o titular; numa instituição, quem gere as atribuições (`assign`) — o
     * profissional a quem foi atribuído só edita os dois textos (`updateContent`). Um
     * acompanhamento terminado já não se altera. 404 a quem não tem esta competência.
     */
    public function updateTerms(User $user, Accompaniment $accompaniment): Response
    {
        $organization = $this->organizationOf($accompaniment);

        $allowed = $organization->type === OrganizationType::Personal
            ? (int) $accompaniment->user_id === (int) $user->getKey() && $user->owns($organization)
            : $this->mayManageAssignments($user, $organization);

        return $allowed && $accompaniment->ended_at === null ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * A organização do acompanhamento — a corrente quando é a mesma, para não ir
     * à base de dados uma vez por linha de uma lista.
     */
    private function organizationOf(Accompaniment $accompaniment): Organization
    {
        $current = app(CurrentOrganization::class);

        if ($current->isResolved() && (int) $current->id() === (int) $accompaniment->organization_id) {
            return $current->get();
        }

        return Organization::query()->findOrFail($accompaniment->organization_id);
    }

    /**
     * A competência de gerir atribuições. Ponto único de delegação futura.
     */
    private function mayManageAssignments(User $user, Organization $organization): bool
    {
        return $user->owns($organization);
    }
}
