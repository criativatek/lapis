<?php

namespace App\Support\ExperimentalAreas;

use App\Models\CapabilityGrant;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\User;

/**
 * O que uma conta pode fazer quanto a uma área experimental. Segue o padrão da ativação do Ensino
 * Superior (`App\Support\HigherEducation\Activation`), escrito por área e sem depender dele:
 *
 * - só uma conta PESSOAL adere; numa instituição decide a administração;
 * - é preciso um plano em vigor (qualquer um) e uma conta viva;
 * - um bloqueio da administração (exceção `enabled=false`) não se contorna;
 * - uma concessão do módulo que foi revogada não se repõe sozinha.
 *
 * Um acesso que já exista por outra via (uma concessão manual de piloto, por exemplo) não impede a
 * adesão: a concessão da área soma-se e só alarga.
 */
final class ExperimentalAreaActivation
{
    /** Tem uma concessão desta área em vigor. */
    public const ACTIVE = 'active';

    /** Pode aderir (o modo da área diz se por pedido ou pelo próprio). */
    public const AVAILABLE = 'available';

    /** Organização institucional: decide a administração. */
    public const INSTITUTION = 'institution';

    /** Não pode aderir agora. */
    public const UNAVAILABLE = 'unavailable';

    /** Aderiu e a experimentação terminou pela data; os dados mantêm-se. */
    public const ENDED = 'ended';

    public function status(Organization $organization, User $user, ExperimentalArea $area): string
    {
        if ($area->hasGrantInForce($organization)) {
            return self::ACTIVE;
        }

        if (! $organization->isPersonal()) {
            return self::INSTITUTION;
        }

        if (! $area->isOpen($organization->timezone)) {
            return $area->hasExpiredGrant($organization) && ! self::wasRevoked($organization, $area)
                ? self::ENDED
                : self::UNAVAILABLE;
        }

        if (! self::eligible($organization)
            || ! $user->owns($organization)
            || self::disabledByAdministration($organization, $area)
            || self::wasRevoked($organization, $area)) {
            return self::UNAVAILABLE;
        }

        return self::AVAILABLE;
    }

    /**
     * Quem pode aderir: uma conta pessoal viva (nem encerrada ou a encerrar, nem desativada) e com um
     * plano em vigor — uma conta suspensa não. O mesmo critério do Superior, sem depender dele.
     */
    public static function eligible(Organization $organization): bool
    {
        $owner = $organization->owner;

        return $organization->isPersonal()
            && $organization->closure_requested_at === null
            && $owner !== null
            && $owner->closure_requested_at === null
            && $owner->deactivated_at === null
            && $owner->anonymized_at === null
            && OrganizationSubscription::query()
                ->withoutGlobalScope('organization')
                ->where('organization_id', $organization->getKey())
                ->get()
                ->contains(fn (OrganizationSubscription $subscription): bool => $subscription->isInForce());
    }

    public static function disabledByAdministration(Organization $organization, ExperimentalArea $area): bool
    {
        return OrganizationModuleOverride::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('enabled', false)
            ->whereHas('module', fn ($query) => $query->where('key', $area->moduleKey()))
            ->get()
            ->contains(fn (OrganizationModuleOverride $override): bool => $override->isInForce());
    }

    /** Se alguma concessão do módulo desta organização foi revogada (de qualquer origem). */
    public static function wasRevoked(Organization $organization, ExperimentalArea $area): bool
    {
        return CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereNotNull('revoked_at')
            ->whereHas('modules', fn ($query) => $query->where('key', $area->moduleKey()))
            ->exists();
    }
}
