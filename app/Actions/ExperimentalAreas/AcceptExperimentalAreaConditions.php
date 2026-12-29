<?php

namespace App\Actions\ExperimentalAreas;

use App\Models\ExperimentalAreaConditionAcceptance;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\Legal\LegalDocuments;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;

/**
 * Regista a aceitação da versão em vigor das condições de uma área experimental e deixa-a na
 * auditoria da organização (só ids e versões). Corre dentro da transação de quem a chama, se houver.
 */
class AcceptExperimentalAreaConditions
{
    public function __construct(private AuditLog $audit, private CurrentOrganization $tenancy) {}

    public function handle(Organization $organization, User $user, ExperimentalArea $area): ExperimentalAreaConditionAcceptance
    {
        return $this->tenancy->runFor($organization, fn (): ExperimentalAreaConditionAcceptance => DB::transaction(function () use ($organization, $user, $area): ExperimentalAreaConditionAcceptance {
            $version = ExperimentalAreaConditions::version($area);
            // A data faz parte do texto aceite mas vem da configuração: grava-se à parte da versão.
            $until = $area->endsAt($organization->timezone)?->setTimezone($organization->timezone)->toDateString();
            $documents = LegalDocuments::documentVersions();
            $acceptance = ExperimentalAreaConditionAcceptance::create([
                'user_id' => $user->getKey(),
                'module_key' => $area->key(),
                'version' => $version,
                'conditions_until' => $until,
                ...$documents,
                'accepted_at' => now(),
            ]);

            $this->audit->record('experimental_area.conditions_accepted', $acceptance, $user, 'Condições da área experimental aceites.', [
                'organization_id' => $organization->getKey(),
                'module_key' => $area->key(),
                'conditions_version' => $version,
                'conditions_until' => $until,
                ...$documents,
            ]);

            return $acceptance;
        }));
    }
}
