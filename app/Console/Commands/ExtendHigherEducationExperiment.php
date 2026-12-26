<?php

namespace App\Console\Commands;

use App\Actions\HigherEducation\ActivateExperimentalAccess;
use App\Models\CapabilityGrant;
use App\Models\Organization;
use App\Support\HigherEducation\Activation;
use App\Support\HigherEducation\ExperimentalPeriod;
use App\Support\HigherEducation\SelfService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A revisão central do fim da experimentação: quando a data oficial avança, quem se ativou
 * sozinho recebe uma concessão até à nova data (as antigas são imutáveis). Não repõe o que foi
 * revogado, não apaga nem encurta nada, e sem a chave não faz coisa alguma.
 */
class ExtendHigherEducationExperiment extends Command
{
    protected $signature = 'lapis:higher-education-extend';

    protected $description = 'Prolonga as ativações autónomas do ensino superior até ao fim oficial da experimentação';

    public function handle(ActivateExperimentalAccess $activate, Activation $activation): int
    {
        if (! SelfService::enabled()) {
            return self::SUCCESS;
        }

        $organizationIds = CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('reason', Activation::GRANT_REASON)
            ->distinct()
            ->pluck('organization_id');
        $extended = 0;

        foreach ($organizationIds as $organizationId) {
            $extended += DB::transaction(function () use ($organizationId, $activate, $activation): int {
                $organization = Organization::query()->whereKey($organizationId)->lockForUpdate()->first();

                if ($organization === null || $activation->wasRevoked($organization) || ! $this->stillInUse($organization)) {
                    return 0;
                }

                $endsAt = ExperimentalPeriod::endsAt($organization->timezone);
                $current = CapabilityGrant::query()
                    ->withoutGlobalScope('organization')
                    ->where('organization_id', $organizationId)
                    ->where('reason', Activation::GRANT_REASON)
                    ->orderByDesc('expires_at')
                    ->first();

                // Ao segundo: a coluna não guarda frações.
                if ($endsAt === null || $current === null || $current->expires_at->timestamp >= $endsAt->timestamp) {
                    return 0;
                }

                $activate->grant($organization, null, $endsAt, 'higher_education.experiment_extended', 'Fase experimental do ensino superior prolongada.');

                return 1;
            });
        }

        $this->info("Ativações prolongadas: {$extended}.");

        return self::SUCCESS;
    }

    /** Só se prolonga uma conta pessoal viva: nem encerrada ou a encerrar, nem desativada. */
    private function stillInUse(Organization $organization): bool
    {
        $owner = $organization->owner;

        return $organization->isPersonal()
            && $organization->closure_requested_at === null
            && $owner !== null
            && $owner->closure_requested_at === null
            && $owner->deactivated_at === null
            && $owner->anonymized_at === null;
    }
}
