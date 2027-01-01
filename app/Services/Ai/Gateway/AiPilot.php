<?php

namespace App\Services\Ai\Gateway;

use App\Models\SchoolClass;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Support\InternalDemo\InternalDemo;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\Auth;

/**
 * Who, by name in the server's configuration, may try a use case that is
 * otherwise only for the internal demonstration organization.
 *
 * OFF BY DEFAULT, AND IT FAILS CLOSED. Everything has to hold at once: the
 * switch, the person (`users.id`), the organization (id) and that the person
 * owns it, and no support session. It is decided per PERSON, so nobody else in
 * the organization gets it. It changes no permission, plan or record, and every
 * other rule (exclusions, plan, role in the class, the use case's own switch)
 * still applies after it.
 *
 * FICTITIOUS STUDENTS UNLESS SAID OTHERWISE. Without `real_data`, a class is
 * allowed only when every student in it is named as the demonstration names
 * them; one real name and the class is refused.
 *
 * THE PERSON'S OWN SANDBOX (`PilotSandbox`) needs no organization id in the
 * list, and `real_data` never applies to it.
 */
class AiPilot
{
    public function allows(SchoolClass $class): bool
    {
        if (config('lapis.ai.pilot.enabled') !== true) {
            return false;
        }

        $user = Auth::user();
        $tenancy = app(CurrentOrganization::class);

        if (! $user instanceof User
            || ! $tenancy->isResolved()
            || (request()->hasSession() && request()->session()->has('impersonator_id'))) {
            return false;
        }

        $organization = $tenancy->get();

        if (! $this->listed('user_ids', (int) $user->getKey())
            || (int) $organization->owner_id !== (int) $user->getKey()
            || (int) $class->organization_id !== (int) $organization->getKey()) {
            return false;
        }

        // A organização de ensaio da própria pessoa não precisa de estar na lista, e nunca aceita
        // dados reais, diga `real_data` o que disser (`PilotSandbox`).
        if ($organization->isPilotSandbox()) {
            return (int) $organization->sandbox_of_user_id === (int) $user->getKey() && $this->onlyFictitious($class);
        }

        return $this->listed('organization_ids', (int) $organization->getKey())
            && (config('lapis.ai.pilot.real_data') === true || $this->onlyFictitious($class));
    }

    private function listed(string $key, int $id): bool
    {
        $ids = array_map('trim', explode(',', (string) config('lapis.ai.pilot.'.$key)));

        return in_array((string) $id, $ids, true);
    }

    /** Names are encrypted: they are read through the model, inside the tenant. */
    private function onlyFictitious(SchoolClass $class): bool
    {
        $students = $class->enrollments()->pluck('student_id');
        $names = StudentIdentity::query()->whereIn('student_id', $students)->pluck('display_name');

        return $names->isNotEmpty()
            && $names->count() === $students->unique()->count()
            && $names->every(fn (mixed $name): bool => preg_match(InternalDemo::FICTITIOUS_STUDENT, (string) $name) === 1);
    }
}
