<?php

namespace App\Support\HigherEducation;

use App\Models\CapabilityGrant;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\User;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;

/**
 * O que esta conta pode fazer quanto ao ensino superior. Só uma conta PESSOAL se ativa sozinha;
 * numa instituição decide a administração. Uma concessão que foi revogada não se repõe sozinha.
 */
final class Activation
{
    /** O motivo gravado nas concessões feitas pelo próprio professor (e o que as distingue). */
    public const GRANT_REASON = 'Ativação autónoma — fase experimental do Ensino Superior';

    public const ACTIVE = 'active';

    public const AVAILABLE = 'available';

    public const INSTITUTION = 'institution';

    public const UNAVAILABLE = 'unavailable';

    /** Ativou-se sozinha e o período oficial terminou: os dados mantêm-se. */
    public const ENDED = 'ended';

    public function __construct(private Entitlements $entitlements) {}

    public function status(Organization $organization, User $user): string
    {
        // Um período de conclusão não é um acesso ativo: o que se segue decide como se tivesse terminado.
        if ($this->entitlements->accessStateFor($organization, 'higher_education')->permitsCreate()) {
            return self::ACTIVE;
        }

        if (! $organization->isPersonal()) {
            return self::INSTITUTION;
        }

        // A organização de ensaio não adere a nada experimental (`PilotSandbox`).
        if ($organization->isPilotSandbox()) {
            return self::UNAVAILABLE;
        }

        if (ExperimentalPeriod::endsAt($organization->timezone) === null
            && self::selfActivated($organization) && ! $this->wasRevoked($organization)) {
            return self::ENDED;
        }

        // O que só resta de um acesso terminado (conclusão ou consulta) não é um acesso: não impede a
        // ativação, tal como antes não impedia.
        $state = $this->entitlements->accessStateFor($organization, 'higher_education');

        // Um bloqueio posto pela administração da plataforma não se contorna, nem deixa uma
        // concessão latente à espera de ele sair.
        if (! SelfService::enabled()
            || ! self::eligible($organization)
            || $this->disabledByAdministration($organization)
            || ! $user->owns($organization)
            || ($state !== AccessState::Locked && RestrictedConclusion::endedAt($organization) === null)
            || ExperimentalPeriod::endsAt($organization->timezone) === null
            || $this->wasRevoked($organization)) {
            return self::UNAVAILABLE;
        }

        return self::AVAILABLE;
    }

    /**
     * Quem pode ativar-se e ser prolongado: uma conta pessoal viva (nem encerrada ou a
     * encerrar, nem desativada) e com um plano em vigor — uma conta suspensa não.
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

    /**
     * O que uma ativação autónoma JÁ EXPIRADA ainda dá. O trabalho nunca fica escondido: só
     * consulta e exportação. Se a data oficial avançou, volta a escrita logo, sem esperar pelo
     * comando que regista o prolongamento. `null` = não há ativação expirada.
     */
    public static function accessAfterExpiry(Organization $organization): ?AccessState
    {
        $expired = CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('reason', self::GRANT_REASON)
            ->whereNull('revoked_at')
            ->where('expires_at', '<=', now())
            ->exists();

        if (! $expired) {
            return null;
        }

        return SelfService::enabled() && ExperimentalPeriod::endsAt($organization->timezone) !== null && self::eligible($organization)
            && ! self::wasRevoked($organization)
            ? AccessState::Allowed
            : AccessState::ReadOnly;
    }

    /**
     * Se o acesso ao superior desta organização vem da ativação autónoma — e de mais nada. É a
     * essas, e só a essas, que se aplica o limite experimental de estudantes.
     */
    public static function accessIsSelfService(int $organizationId): bool
    {
        $overridden = OrganizationModuleOverride::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->where('enabled', true)
            ->whereHas('module', fn ($query) => $query->where('key', 'higher_education'))
            ->get()
            ->contains(fn (OrganizationModuleOverride $override): bool => $override->isInForce());

        if ($overridden) {
            return false;
        }

        $grants = CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->whereNull('revoked_at')
            ->whereHas('modules', fn ($query) => $query->where('key', 'higher_education'));

        return (clone $grants)->where('reason', self::GRANT_REASON)->exists()
            && ! $grants->where(fn ($query) => $query->whereNull('reason')->orWhere('reason', '!=', self::GRANT_REASON))
                // Na conclusão restrita o acesso continua a ser o mesmo que terminou.
                ->where('starts_at', '<=', now())
                ->where('expires_at', '>', now()->subDays(RestrictedConclusion::days()))
                ->exists();
    }

    public function disabledByAdministration(Organization $organization): bool
    {
        return OrganizationModuleOverride::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('enabled', false)
            ->whereHas('module', fn ($query) => $query->where('key', 'higher_education'))
            ->get()
            ->contains(fn (OrganizationModuleOverride $override): bool => $override->isInForce());
    }

    public static function wasRevoked(Organization $organization): bool
    {
        return CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereNotNull('revoked_at')
            ->whereHas('modules', fn ($query) => $query->where('key', 'higher_education'))
            ->exists();
    }

    /** Se esta organização entrou pela ativação autónoma (é o que pede o aviso de dados fictícios). */
    public static function selfActivated(Organization $organization): bool
    {
        return CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('reason', self::GRANT_REASON)
            ->exists();
    }
}
