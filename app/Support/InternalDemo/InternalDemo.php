<?php

namespace App\Support\InternalDemo;

use App\Models\Organization;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A conta de demonstração interna: a marca `organizations.is_internal_demo` e
 * as regras que dela decorrem, num só sítio (docs/conta-demonstracao-interna.md).
 *
 * O QUE A MARCA FAZ, e só isto:
 *  - fica fora dos indicadores comerciais (Backoffice comercial, métricas, CSV,
 *    Fundadores, períodos experimentais);
 *  - fica fora das métricas de utilização (recolha, agregação, painéis);
 *  - não recebe comunicações automáticas (avisos do período experimental e
 *    qualquer email: `SuppressInternalDemoMail` cancela-os à saída);
 *  - fica isolada das funcionalidades entre contas: pesquisa de colegas,
 *    convites e partilha, nos dois sentidos.
 *
 * O QUE NÃO FAZ: não muda plano, módulos, acesso nem IA. Uma conta de
 * demonstração segue o caminho de um professor — é para isso que existe.
 *
 * NUNCA PELO NOME. Quem decide é a coluna, escrita só por
 * `ProvisionInternalDemoAccount`. Um nome com «Demonstração» não marca nada.
 *
 * As consultas são subconsultas e não listas carregadas: a regra continua certa
 * dentro de um `INSERT … SELECT` ou de uma transação longa, e não há cache a
 * desatualizar.
 */
final class InternalDemo
{
    /** A mensagem de recusa, neutra: não diz a quem convida que conta é a outra. */
    public const REFUSAL = 'Esta operação não está disponível para esta conta.';

    /** As organizações marcadas, como subconsulta (`select id`). */
    public static function organizationIds(): Builder
    {
        return DB::table('organizations')->where('is_internal_demo', true)->select('id');
    }

    /** Quem pertence a uma organização marcada, como subconsulta (`select user_id`). */
    public static function memberIds(): Builder
    {
        return DB::table('organization_memberships')
            ->whereIn('organization_id', self::organizationIds())
            ->select('user_id');
    }

    public static function isOrganization(?Organization $organization): bool
    {
        return $organization !== null && $organization->isInternalDemo();
    }

    /**
     * A pessoa pertence a alguma organização de demonstração interna.
     *
     * PARA O DONO DA ORGANIZAÇÃO CORRENTE NÃO HÁ CONSULTA. Só o dono, e não «quem está autenticado»:
     * a organização resolvida pode não ser a da pessoa autenticada (um `Auth::login` a meio do pedido,
     * um `runFor` de outra organização). A conta de demonstração só pertence à sua
     * organização, e essa organização só a tem a ela (`ProvisionInternalDemoAccount` recusa outra
     * coisa, `AddOrganizationMember` e os convites também, e o `lapis:demo-account:verify`
     * confere-o). Por isso, para quem é DONO da organização resolvida, a resposta é a marca dessa
     * organização, que já está carregada — o que mantém o custo de cada página
     * igual para toda a gente (`HandleInertiaRequests` pergunta-o em cada pedido). Para outra pessoa,
     * ou sem pedido, consulta-se a base.
     */
    public static function involvesUser(?User $user): bool
    {
        if ($user === null || $user->getKey() === null) {
            return false;
        }

        $tenancy = app(CurrentOrganization::class);

        if ($tenancy->isResolved()) {
            $current = $tenancy->get();

            if ((int) $current->owner_id === (int) $user->getKey()) {
                return $current->isInternalDemo();
            }
        }

        return DB::table('organization_memberships')
            ->where('user_id', $user->getKey())
            ->whereIn('organization_id', self::organizationIds())
            ->exists();
    }

    /** O padrão dos nomes de alunos na conta de demonstração interna. */
    public const FICTITIOUS_STUDENT = '/^Fict[ií]ci[oa] \d+$/u';

    /**
     * Na conta de demonstração interna só se grava um aluno fictício: nome «Fictícia N»/«Fictício N»,
     * sem fotografia nem data de nascimento. É a escrita que recusa (criar, importar, restaurar,
     * fotografar), para que nenhum dado real chegue a ser gravado; a sessão de demonstração só o
     * confere depois.
     *
     * @throws ValidationException
     */
    public static function assertFictitiousStudent(StudentIdentity $identity): void
    {
        // `saving` corre antes do `creating` que carimba a organização: um registo novo ainda não a
        // tem, e é a do inquilino corrente que vai receber.
        $tenancy = app(CurrentOrganization::class);
        $organizationId = (int) ($identity->organization_id ?? ($tenancy->isResolved() ? $tenancy->id() : 0));

        if ($organizationId === 0 || ! self::isOrganizationId($organizationId)) {
            return;
        }

        self::rejectRealStudent($identity, (string) __('Na conta de demonstração, os alunos chamam-se «Fictícia N» ou «Fictício N» (N é um número) e não têm fotografia, data de nascimento nem número de processo.'));
    }

    /**
     * A regra do aluno fictício, para quem já decidiu que ela se aplica (também a organização de
     * ensaio, `PilotSandbox`).
     *
     * @throws ValidationException
     */
    public static function rejectRealStudent(StudentIdentity $identity, string $message): void
    {
        // A chave do campo que o ecrã mostra: o nome, a fotografia, a data ou o número.
        $field = match (true) {
            preg_match(self::FICTITIOUS_STUDENT, (string) $identity->display_name) !== 1 => 'name',
            $identity->photo_path !== null => 'photo',
            $identity->birth_date !== null => 'birth_date',
            $identity->school_number !== null && $identity->school_number !== '' => 'school_number',
            default => null,
        };

        if ($field !== null) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    /** A organização com este id é a de demonstração interna (sem consulta se for a corrente). */
    private static function isOrganizationId(int $organizationId): bool
    {
        $tenancy = app(CurrentOrganization::class);

        if ($tenancy->isResolved() && (int) $tenancy->id() === $organizationId) {
            return $tenancy->get()->isInternalDemo();
        }

        return DB::table('organizations')->where('id', $organizationId)->where('is_internal_demo', true)->exists();
    }

    /** O endereço é o de alguém de uma organização de demonstração interna (sem distinguir maiúsculas). */
    public static function involvesEmail(?string $email): bool
    {
        $email = mb_strtolower(trim((string) $email));

        if ($email === '') {
            return false;
        }

        return DB::table('users')
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereIn('id', self::memberIds())
            ->exists();
    }

    /**
     * Recusa a operação se tocar numa conta de demonstração interna, de um lado
     * ou do outro. Para convites, partilhas e colaboração.
     *
     * @param  list<User|null>  $users
     * @param  list<string|null>  $emails
     * @param  list<Organization|null>  $organizations
     *
     * @throws ValidationException
     */
    public static function assertIsolated(string $field, array $users = [], array $emails = [], array $organizations = []): void
    {
        foreach ($organizations as $organization) {
            if (self::isOrganization($organization)) {
                throw ValidationException::withMessages([$field => (string) __(self::REFUSAL)]);
            }
        }

        foreach ($users as $user) {
            if (self::involvesUser($user)) {
                throw ValidationException::withMessages([$field => (string) __(self::REFUSAL)]);
            }
        }

        foreach ($emails as $email) {
            if (self::involvesEmail($email)) {
                throw ValidationException::withMessages([$field => (string) __(self::REFUSAL)]);
            }
        }
    }
}
