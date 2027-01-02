<?php

namespace App\Support\PilotSandbox;

use App\Models\Organization;
use App\Models\StudentIdentity;
use App\Support\InternalDemo\InternalDemo;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A organização de ensaio: a marca `organizations.sandbox_of_user_id` e as regras que dela
 * decorrem, num só sítio (docs/organizacao-de-ensaio.md).
 *
 * É uma segunda organização pessoal, só com dados fictícios, de uma pessoa do piloto, que lhe
 * acede pela interface normal alternando de organização.
 *
 * A MARCA É DA ORGANIZAÇÃO E NUNCA DA PESSOA. Fora dos indicadores, das métricas e dos avisos fica
 * o que é DESTA organização; nada se convida, partilha ou colabora a partir dela. A pessoa, o seu
 * email, a sua organização real, a sua colaboração e as suas partilhas ficam como estavam. É a
 * diferença para a conta de demonstração interna (`InternalDemo`), que é uma conta inteira.
 */
final class PilotSandbox
{
    public static function isOrganization(?Organization $organization): bool
    {
        return $organization !== null && $organization->isPilotSandbox();
    }

    /** As organizações de ensaio, como subconsulta (`select id`). */
    public static function organizationIds(): Builder
    {
        return DB::table('organizations')->whereNotNull('sandbox_of_user_id')->select('id');
    }

    /** Quantas estão em uso: o dono ainda lhe pertence (a retirada tira a pertença) e não está a encerrar. */
    public static function activeCount(): int
    {
        return Organization::query()
            ->whereNotNull('sandbox_of_user_id')
            ->whereNull('closure_requested_at')
            ->whereHas('members')
            ->count();
    }

    /**
     * As organizações que não contam em indicadores, métricas nem listagens: a demonstração interna
     * e as de ensaio, como subconsulta (`select id`).
     */
    public static function excludedOrganizationIds(): Builder
    {
        return DB::table('organizations')
            ->where(fn (Builder $query) => $query->where('is_internal_demo', true)->orWhereNotNull('sandbox_of_user_id'))
            ->select('id');
    }

    /** A organização corrente é uma organização de ensaio. */
    public static function isCurrent(): bool
    {
        $tenancy = app(CurrentOrganization::class);

        return $tenancy->isResolved() && $tenancy->get()->isPilotSandbox();
    }

    /**
     * Na organização de ensaio só se grava um aluno fictício, pela mesma regra da demonstração.
     *
     * @throws ValidationException
     */
    public static function assertFictitiousStudent(StudentIdentity $identity): void
    {
        // Um registo novo ainda não tem organização: é a corrente que vai receber.
        $tenancy = app(CurrentOrganization::class);
        $organizationId = (int) ($identity->organization_id ?? ($tenancy->isResolved() ? $tenancy->id() : 0));

        if ($organizationId === 0) {
            return;
        }

        $sandbox = $tenancy->isResolved() && (int) $tenancy->id() === $organizationId
            ? $tenancy->get()->isPilotSandbox()
            : self::organizationIds()->where('id', $organizationId)->exists();

        if ($sandbox) {
            InternalDemo::rejectRealStudent($identity, (string) __('Na organização de ensaio, os alunos chamam-se «Fictícia N» ou «Fictício N» (N é um número) e não têm fotografia, data de nascimento nem número de processo.'));
        }
    }

    /**
     * Recusa o que sairia desta organização, ou o que lá entraria: convites, partilhas e membros.
     *
     * @param  Organization|null  $organization  sem ela, a corrente
     *
     * @throws ValidationException
     */
    public static function assertNotSandbox(string $field, ?Organization $organization = null): void
    {
        if ($organization === null ? self::isCurrent() : $organization->isPilotSandbox()) {
            throw ValidationException::withMessages([$field => (string) __('Esta operação não está disponível na organização de ensaio.')]);
        }
    }
}
