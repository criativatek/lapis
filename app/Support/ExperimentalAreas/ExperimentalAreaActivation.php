<?php

namespace App\Support\ExperimentalAreas;

use App\Actions\ExperimentalAreas\DecideExperimentalAccessRequest;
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
 * - uma concessão do módulo que foi revogada não se repõe sozinha;
 * - em `self_service`, um pedido RECUSADO pela plataforma não se ultrapassa ativando: a recusa vale
 *   até a administração a levantar (`DecideExperimentalAccessRequest::liftDecline`) ou aprovar um
 *   pedido posterior. Retirar um pedido ou vê-lo encerrado sem decisão não é restrição nem a levanta.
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

    /** As restrições da administração que impedem a adesão até ela as levantar (`restriction()`). */
    public const RESTRICTED_ACCOUNT = 'account';

    public const RESTRICTED_DISABLED = 'disabled';

    public const RESTRICTED_REVOKED = 'revoked';

    public const RESTRICTED_DECLINED = 'declined';

    /**
     * @param  bool  $grantedByPlatform  quem concede é a plataforma (aprovar um pedido): a recusa anterior
     *                                   não a impede — aprovar é uma das formas de a levantar.
     */
    public function status(Organization $organization, User $user, ExperimentalArea $area, bool $grantedByPlatform = false): string
    {
        if ($area->hasGrantInForce($organization)) {
            return self::ACTIVE;
        }

        if (! $organization->isPersonal()) {
            return self::INSTITUTION;
        }

        // A organização de ensaio não adere a nada experimental (`PilotSandbox`).
        if ($organization->isPilotSandbox()) {
            return self::UNAVAILABLE;
        }

        if (! $area->isOpen($organization->timezone)) {
            return $area->hasExpiredGrant($organization) && ! self::wasRevoked($organization, $area)
                ? self::ENDED
                : self::UNAVAILABLE;
        }

        if (! $user->owns($organization)) {
            return self::UNAVAILABLE;
        }

        $restriction = self::restriction($organization, $area);

        if ($restriction !== null && ! ($grantedByPlatform && $restriction === self::RESTRICTED_DECLINED)) {
            return self::UNAVAILABLE;
        }

        return self::AVAILABLE;
    }

    /**
     * A restrição da administração que impede esta conta pessoal de aderir, se houver uma — por esta
     * ordem: a conta (suspensa, a encerrar, desativada), a exceção que desliga o
     * módulo, uma concessão do módulo revogada e, só em `self_service`, a recusa de um pedido.
     * Nenhuma se ultrapassa pelo próprio professor; o Backoffice levanta-as (docs/backoffice.md).
     */
    public static function restriction(Organization $organization, ExperimentalArea $area): ?string
    {
        // Numa instituição decide a sua administração: não é uma restrição da plataforma.
        if (! $organization->isPersonal()) {
            return null;
        }

        return match (true) {
            ! self::eligible($organization) => self::RESTRICTED_ACCOUNT,
            self::disabledByAdministration($organization, $area) => self::RESTRICTED_DISABLED,
            self::wasRevoked($organization, $area) => self::RESTRICTED_REVOKED,
            $area->activation() === ExperimentalArea::SELF_SERVICE && self::declinedByPlatform($organization, $area) => self::RESTRICTED_DECLINED,
            default => null,
        };
    }

    /**
     * Se há uma recusa da plataforma por levantar nesta organização e área: um pedido recusado, sem
     * `decline_lifted_at` e sem nenhum pedido APROVADO depois dele (uma aprovação posterior da
     * plataforma levanta-a). Um pedido pendente, retirado ou encerrado sem decisão depois da recusa
     * não a levanta. Levanta-a o Backoffice («Levantar a recusa»), que a regista sem mudar o pedido.
     */
    public static function declinedByPlatform(Organization $organization, ExperimentalArea $area): bool
    {
        return DecideExperimentalAccessRequest::declinesToLift($organization, $area->key())->exists();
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
