<?php

namespace App\Services\Ai\Gateway;

use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Policies\SchoolClassPolicy;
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
 * them, with no photograph, birth date or school number; one that is not and
 * the class is refused. With `real_data`, only classes the person teaches.
 *
 * THE PERSON'S OWN SANDBOX (`PilotSandbox`) needs no organization id in the
 * list, and `real_data` never applies to it.
 */
class AiPilot
{
    public function allows(SchoolClass $class): bool
    {
        if (! $this->admitsPerson()) {
            return false;
        }

        $tenancy = app(CurrentOrganization::class);

        if ((int) $class->organization_id !== (int) $tenancy->id()) {
            return false;
        }

        // The sandbox never takes real data, say `real_data` what it may.
        if (! $tenancy->get()->isPilotSandbox() && config('lapis.ai.pilot.real_data') === true) {
            /** @var User $user */
            $user = Auth::user();

            return app(SchoolClassPolicy::class)->requestAiReading($user, $class);
        }

        return $this->onlyFictitious($class);
    }

    /**
     * The person and the organization, without a class yet: what lets the
     * capability be seen as open to them, and to nobody else.
     */
    public function admitsPerson(): bool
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

        return $this->admits($user, $tenancy->get());
    }

    /**
     * How many accounts the configuration admits today, by the same rule — a
     * count for the backoffice, never who they are. Only organizations the
     * person still belongs to: a retired sandbox can no longer be entered.
     */
    public function admittedAccounts(): int
    {
        if (config('lapis.ai.pilot.enabled') !== true) {
            return 0;
        }

        $ids = array_filter(explode(',', (string) config('lapis.ai.pilot.user_ids')), fn (string $id): bool => ctype_digit(trim($id)));

        if ($ids === []) {
            return 0;
        }

        $users = User::query()->whereKey(array_map(intval(...), $ids))->get()->keyBy('id');

        return Organization::query()
            ->whereIn('owner_id', $users->keys())
            ->whereHas('members', fn ($query) => $query->whereColumn('users.id', 'organizations.owner_id'))
            ->get()
            ->filter(fn (Organization $organization): bool => $this->admits($users->get($organization->owner_id), $organization))
            ->unique('owner_id')
            ->count();
    }

    /** The person, as owner, in this organization. */
    private function admits(User $user, Organization $organization): bool
    {
        if (! $this->listed('user_ids', (int) $user->getKey())
            || (int) $organization->owner_id !== (int) $user->getKey()) {
            return false;
        }

        // The person's own sandbox, or an organization named in the list.
        return $organization->isPilotSandbox()
            ? (int) $organization->sandbox_of_user_id === (int) $user->getKey()
            : $this->listed('organization_ids', (int) $organization->getKey());
    }

    private function listed(string $key, int $id): bool
    {
        $ids = array_map('trim', explode(',', (string) config('lapis.ai.pilot.'.$key)));

        return in_array((string) $id, $ids, true);
    }

    /**
     * The demonstration's own rule for a fictitious student: the name, and no
     * photograph, birth date or school number. Read through the model, inside
     * the tenant.
     */
    private function onlyFictitious(SchoolClass $class): bool
    {
        $students = $class->enrollments()->pluck('student_id');
        $identities = StudentIdentity::query()->whereIn('student_id', $students)->get();

        return $identities->isNotEmpty()
            && $identities->count() === $students->unique()->count()
            && $identities->every(fn (StudentIdentity $identity): bool => preg_match(InternalDemo::FICTITIOUS_STUDENT, (string) $identity->display_name) === 1
                && $identity->photo_path === null
                && $identity->birth_date === null
                && ($identity->school_number === null || $identity->school_number === ''));
    }
}
