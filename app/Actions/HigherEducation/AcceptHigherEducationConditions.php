<?php

namespace App\Actions\HigherEducation;

use App\Models\HigherEducationConditionAcceptance;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\HigherEducation\Conditions;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;

/** Regista a aceitação de uma versão das condições e deixa-a na auditoria da organização. */
class AcceptHigherEducationConditions
{
    public function __construct(private AuditLog $audit, private CurrentOrganization $tenancy) {}

    public function handle(Organization $organization, User $user, string $mode): HigherEducationConditionAcceptance
    {
        return $this->tenancy->runFor($organization, fn (): HigherEducationConditionAcceptance => DB::transaction(function () use ($user, $mode): HigherEducationConditionAcceptance {
            $version = Conditions::version($mode);
            // A declaração faz parte da aceitação da modalidade «dados reais»: quem chama já a exigiu.
            $declared = $mode === Conditions::REAL_DATA;
            $acceptance = HigherEducationConditionAcceptance::create([
                'user_id' => $user->getKey(),
                'mode' => $mode,
                'version' => $version,
                'declared_legitimacy' => $declared,
                'accepted_at' => now(),
            ]);

            $this->audit->record('higher_education.conditions_accepted', $acceptance, $user, 'Condições do ensino superior aceites.', [
                'conditions_version' => $version,
                'conditions_mode' => $mode,
                'declared_legitimacy' => $declared,
            ]);

            return $acceptance;
        }));
    }
}
