<?php

namespace App\Support\HigherEducation;

use App\Models\CapabilityGrant;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Support\Entitlements\AccessState;
use Carbon\CarbonInterface;

/**
 * O que fica depois de o acesso ao Ensino Superior terminar. Primeiro o período de conclusão, se configurado
 * (`lapis.higher_education.conclusion_days`): consultar, terminar o que está em curso e exportar, sem
 * criar unidades curriculares, estudantes nem grelhas. Depois, só consulta e exportação. Nada é apagado.
 *
 * Só há fim quando um acesso com data (concessão ou exceção) expirou. Uma revogação ou um bloqueio da
 * administração é uma decisão deliberada: não abre conclusão.
 */
final class RestrictedConclusion
{
    /** O estado que o fim do acesso deixa; `null` = não houve fim (nada a mudar). */
    public static function stateAfterEnd(Organization $organization): ?AccessState
    {
        if (self::endedAt($organization) === null) {
            return null;
        }

        return self::until($organization) !== null ? AccessState::Concluding : AccessState::ReadOnly;
    }

    /** O último momento da conclusão restrita em curso; `null` fora dela. */
    public static function until(Organization $organization): ?CarbonInterface
    {
        $days = self::days();
        $ended = self::endedAt($organization);

        if ($days <= 0 || $ended === null) {
            return null;
        }

        $until = $ended->copy()->setTimezone($organization->timezone)->addDays($days)->endOfDay();

        return $until->isPast() || ! self::accountInGoodStanding($organization) ? null : $until;
    }

    public static function days(): int
    {
        return max(0, (int) config('lapis.higher_education.conclusion_days'));
    }

    /**
     * Quando terminou o acesso: o fim mais tardio entre as concessões não revogadas e as exceções já
     * começadas. `null` se ainda houver alguma em vigor, se nunca houve, ou se depois desse fim houve a
     * revogação de um acesso que já vigorava. Uma renovação revogada antes de começar não conta.
     */
    public static function endedAt(Organization $organization): ?CarbonInterface
    {
        $grants = CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('starts_at', '<=', now())
            ->whereHas('modules', fn ($query) => $query->where('key', 'higher_education'))
            ->get();

        $override = OrganizationModuleOverride::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('enabled', true)
            ->whereNotNull('ends_at')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->whereHas('module', fn ($query) => $query->where('key', 'higher_education'))
            ->orderByDesc('ends_at')
            ->first();

        $ended = $grants->whereNull('revoked_at')->pluck('expires_at')->push($override?->ends_at)->filter()
            ->sortByDesc(fn (CarbonInterface $date): int => $date->getTimestamp())->first();

        if ($ended === null || $ended->greaterThan(now())) {
            return null;
        }

        $revokedAfterwards = $grants->contains(fn (CapabilityGrant $grant): bool => $grant->revoked_at !== null
            && $grant->revoked_at->greaterThanOrEqualTo($grant->starts_at)
            && $grant->revoked_at->greaterThanOrEqualTo($ended));

        return $revokedAfterwards ? null : $ended;
    }

    /** Uma conta suspensa ou a encerrar não tem conclusão: fica só com a consulta e a exportação. */
    private static function accountInGoodStanding(Organization $organization): bool
    {
        // Numa conta pessoal conta também o estado do próprio docente.
        $owner = $organization->isPersonal() ? $organization->owner : null;

        return $organization->closure_requested_at === null
            && $owner?->closure_requested_at === null
            && $owner?->deactivated_at === null
            && OrganizationSubscription::query()
                ->withoutGlobalScope('organization')
                ->where('organization_id', $organization->getKey())
                ->get()
                ->contains(fn (OrganizationSubscription $subscription): bool => $subscription->isInForce());
    }
}
