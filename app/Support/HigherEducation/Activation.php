<?php

namespace App\Support\HigherEducation;

use App\Models\CapabilityGrant;
use App\Models\Organization;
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

    public function __construct(private Entitlements $entitlements) {}

    public function status(Organization $organization, User $user): string
    {
        if ($this->entitlements->canReadFor($organization, 'higher_education')) {
            return self::ACTIVE;
        }

        if (! $organization->isPersonal()) {
            return self::INSTITUTION;
        }

        if (! SelfService::enabled()
            || ! $user->owns($organization)
            || $this->entitlements->accessStateFor($organization, 'higher_education') !== AccessState::Locked
            || ExperimentalPeriod::endsAt($organization->timezone) === null
            || $this->wasRevoked($organization)) {
            return self::UNAVAILABLE;
        }

        return self::AVAILABLE;
    }

    public function wasRevoked(Organization $organization): bool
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
