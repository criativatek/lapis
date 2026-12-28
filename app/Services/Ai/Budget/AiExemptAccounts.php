<?php

namespace App\Services\Ai\Budget;

use App\Models\User;

/**
 * The accounts that are commercially and financially exempt: no individual or
 * shared quotas, no plan entitlement needed for AI, no monthly money limit, the
 * administration credential and a total of their own in the ledger, which the
 * budget of everybody else never pays for.
 *
 * NOTHING ELSE IS LIFTED. The global switch, the per-feature switches, the
 * exclusions, the privacy checks, the tenant, the policies and the per-minute
 * rate limits are asked of these accounts exactly as of everybody else.
 *
 * BY `users.id` AND BY NOTHING ELSE, from a private server setting that is empty
 * by default. An address, a name or a role gives nobody the exemption, so
 * changing an e-mail moves nothing and an administrator does not get it for
 * being one.
 */
class AiExemptAccounts
{
    public function includes(?User $user): bool
    {
        return $user !== null && in_array((int) $user->getKey(), $this->ids(), strict: true);
    }

    /**
     * Whether a support technician is inside one of these accounts. The
     * exemption belongs to the person, not to whoever is looking through their
     * account: in that session no AI request is made at all — neither as
     * exempt, nor as regular on the budget of the others.
     */
    public function isInSupportSession(?User $user): bool
    {
        return $this->includes($user) && session()->has('impersonator_id');
    }

    /**
     * Anything that is not a plain positive integer is ignored: a malformed
     * entry exempts nobody.
     *
     * @return list<int>
     */
    public function ids(): array
    {
        $ids = [];

        foreach (explode(',', (string) config('lapis.ai.budget.exempt_user_ids')) as $entry) {
            $entry = trim($entry);

            if (ctype_digit($entry) && (int) $entry > 0) {
                $ids[] = (int) $entry;
            }
        }

        return array_values(array_unique($ids));
    }
}
