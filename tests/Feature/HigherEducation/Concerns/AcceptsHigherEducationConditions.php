<?php

namespace Tests\Feature\HigherEducation\Concerns;

use App\Actions\HigherEducation\AcceptHigherEducationConditions;
use App\Models\Organization;
use App\Models\User;
use App\Support\HigherEducation\Conditions;

/**
 * Quem escreve no superior já aceitou as condições em vigor; sem isso a área é só de consulta.
 *
 * Um ensaio que junte membros depois de montar a unidade e espere o 403 da Policy tem de chamar isto
 * depois de os juntar: antes da aceitação quem responde é o portão (redirecionamento), não a Policy.
 */
trait AcceptsHigherEducationConditions
{
    protected function acceptHigherEducationConditions(Organization $organization): void
    {
        foreach ($organization->members()->get()->push($organization->owner)->filter()->unique('id') as $person) {
            /** @var User $person */
            app(AcceptHigherEducationConditions::class)->handle($organization, $person, Conditions::SYNTHETIC);
        }
    }
}
