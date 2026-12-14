<?php

namespace App\Actions\Users;

use App\Models\ClassTeachingPeriod;
use App\Models\OrganizationType;
use App\Models\User;
use App\Support\Accounts\AccountClosureException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Closes an account and removes the workspaces that only existed to hold it.
 *
 * A personal organization is the teacher's own workspace and has no life without
 * them, so it goes with the account. An institutional organization does not: it
 * may hold other teachers' classes and their students' records. Deleting the
 * owner's account must never take a school down with it, so organizations.owner_id
 * is ON DELETE RESTRICT and the database refuses that delete outright.
 *
 * The ownership-transfer flow now exists (TeamController::transferOwnership,
 * Fatia 4), so a caller has somewhere to send the operator: this guards
 * explicitly and names it, rather than letting a QueryException be the first
 * thing anyone sees (§35 of the lifecycle brief).
 *
 * The same holds for a teacher who merely taught in an institution: the class keeps the
 * history of who taught it (`class_teaching_periods`, RESTRICT on people), so the account
 * cannot be hard-deleted — it is closed and anonymised instead. And for everything else that
 * is RESTRICT on users or on the personal workspace (the audit trail above all): the database
 * is the authority on what still points here, and its refusal is turned into the same kind of
 * answer instead of a 500. Nothing is deleted when it refuses.
 */
class DeleteUserAccount
{
    public function delete(User $user): void
    {
        if ($user->ownedOrganizations()->where('type', OrganizationType::Institutional)->exists()) {
            throw AccountClosureException::ownsInstitution();
        }

        if ($this->isInInstitutionalClassHistory($user)) {
            throw AccountClosureException::taughtInInstitution();
        }

        try {
            DB::transaction(function () use ($user): void {
                foreach ($user->ownedOrganizations()->where('type', OrganizationType::Personal)->get() as $organization) {
                    $organization->delete();
                }

                $user->delete();
            });
        } catch (QueryException $exception) {
            // 23000: uma chave RESTRICT recusou. Qualquer outro erro é mesmo um erro.
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }

            throw AccountClosureException::hasRecords();
        }
    }

    private function isInInstitutionalClassHistory(User $user): bool
    {
        return ClassTeachingPeriod::query()
            ->where('user_id', $user->getKey())
            ->whereIn('class_id', DB::table('classes')
                ->join('organizations', 'organizations.id', '=', 'classes.organization_id')
                ->where('organizations.type', OrganizationType::Institutional->value)
                ->select('classes.id'))
            ->exists();
    }
}
