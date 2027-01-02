<?php

namespace App\Services\Ai\Gateway;

use App\Models\AiUsageEvent;
use App\Models\Organization;
use App\Models\PlanVersion;
use App\Models\User;
use App\Services\Ai\Budget\AiExemptAccounts;
use App\Support\Entitlements\Entitlements;
use App\Support\Limits\Limits;
use Illuminate\Support\Facades\DB;

/**
 * How many AI requests are left, and to whom.
 *
 * FOUR CEILINGS, AND A REQUEST HAS TO PASS ALL OF THE ONES THAT APPLY:
 *
 *   per user per day, per capability            «one teacher cannot spend the
 *                                                school's month in an afternoon»
 *   per organization per month, per capability  «thirty teachers each within
 *                                                their own daily ceiling still
 *                                                cannot»
 *   the organization POOL, per month, across    «the school bought this much AI
 *   every capability                             in total»
 *   the individual ceiling INSIDE the pool,     «and no single teacher may take
 *   per month                                    more than this share of it»
 *
 * The first two have existed since the AI Core. The last two are the
 * institutional pool, and they apply ONLY to an organization that holds
 * `ai_institutional_pool` — see `poolApplies()`.
 *
 * NOT THE SAME THING AS RATE LIMITING, and both exist. The rate limiter answers
 * «is this a runaway loop right now» in seconds and forgets; this answers «has
 * this account had what it is entitled to» in days and months and remembers.
 * Neither substitutes for the other: a rate limit alone lets ten requests a
 * minute run all night, and a monthly quota alone lets the whole month burn in
 * ten minutes.
 *
 * AND ONE CEILING THAT IS NOT COUNTED IN REQUESTS: each user's monthly TOKEN
 * allowance, input plus output, across every capability and every organization
 * they belong to — see `userTokensThisMonth()`.
 *
 * WHERE THE NUMBERS COME FROM, in order:
 *
 *   1. the organization's PLAN, if its `limits` JSON names the key
 *   2. otherwise the platform default in `config('lapis.ai.quotas')` /
 *      `config('lapis.ai.pool')` / `config('lapis.ai.user_monthly_tokens')`,
 *      which the backoffice writes into `platform_settings.ai_quotas`
 *   3. and, for a per-capability window only, `config('lapis.ai.plan_ceilings')`
 *      keeps a listed plan BELOW that default — see `limit()`
 *
 * NO NUMBER HERE IS A COMMERCIAL RULE. Every default in `config/lapis.php` is a
 * TECHNICAL COST CEILING with an environment variable in front of it, and every
 * one of them is overridden the moment a plan names the key. What a Base or Pro
 * subscription actually includes is a commercial decision that belongs in
 * `plans.limits`, where it can change without a deploy — see §3 of the
 * AI-complete brief and docs/ai-core-contract.md. `plan_ceilings` is the one
 * entry there that is about a plan: it reaches organizations already contracted
 * on any version of it, which a new plan version would not.
 *
 * THE EXEMPT ACCOUNTS HAVE NO CEILING HERE, and what they spend is in nobody
 * else's count (`AiUsageEvent::scopeCountsTowardsQuota()`). The per-minute rate
 * limit is not a quota and still applies to them.
 *
 * NULL MEANS NO CEILING, NOT ZERO. `Limits` uses the string `"unlimited"` for
 * the same idea and this deliberately does not reuse that vocabulary, because
 * these values also come from environment variables where an empty string is the
 * natural way to say «do not cap this» — see the note in `config/lapis.php`.
 *
 * OVER-QUOTA IS A VALID, TEMPORARY STATE AND NOTHING REACTS TO IT. Like
 * `Limits`, this class never deletes, downgrades or notifies. It answers a
 * question and stops.
 */
class AiQuota
{
    /**
     * The plan-limits key under which an organization's pool is configured.
     *
     * NESTED UNDER ITS OWN KEY rather than flattened into
     * `ai_pool_organization_monthly`, for the same reason `ai_quota` is: a
     * plan's AI ceilings read as one block, and `LimitKey`'s flat catalogue is
     * not disturbed by keys that do not belong to it.
     */
    public const POOL_LIMIT_KEY = 'ai_pool';

    /**
     * The key of the per-user monthly token allowance, both in a plan's
     * `limits` and in the backoffice's `ai_quotas` map.
     */
    public const USER_TOKENS_LIMIT_KEY = 'ai_user_tokens';

    /** The two pool windows, in the order they are checked. */
    public const POOL_WINDOWS = ['organization_monthly', 'user_monthly'];

    /** The two per-capability windows, in the order they are checked. */
    public const CAPABILITY_WINDOWS = ['user_daily', 'organization_monthly'];

    public function __construct(
        protected Limits $limits,
        protected Entitlements $entitlements,
        protected AiExemptAccounts $exempt,
    ) {}

    /**
     * @throws AiQuotaExceeded when any ceiling in force has been reached.
     */
    public function assertWithin(AiCapability $capability, Organization $organization, User $user): void
    {
        if ($this->exempt->includes($user)) {
            return;
        }

        // FIRST, because when it is spent no narrower ceiling matters: telling
        // the teacher to come back tomorrow would be false.
        $userTokens = $this->userMonthlyTokenLimit($organization);

        if ($userTokens !== null && $this->userTokensThisMonth($user) >= $userTokens) {
            throw AiQuotaExceeded::forUserTokens($userTokens);
        }

        $userDaily = $this->limit($organization, $capability, 'user_daily');

        if ($userDaily !== null && $this->userUsageToday($capability, $user) >= $userDaily) {
            throw AiQuotaExceeded::forUser($capability, $userDaily);
        }

        $organizationMonthly = $this->limit($organization, $capability, 'organization_monthly');

        if ($organizationMonthly !== null && $this->organizationUsageThisMonth($capability, $organization) >= $organizationMonthly) {
            throw AiQuotaExceeded::forOrganization($capability, $organizationMonthly);
        }

        $this->assertWithinPool($organization, $user);
    }

    /**
     * The organizational pool, checked last and only where it applies.
     *
     * LAST, BECAUSE IT IS THE WIDEST. A teacher who has exhausted their own
     * daily ceiling for one capability should be told that, not told that the
     * school has run out — the narrower, more actionable answer wins, and it is
     * also the cheaper query.
     *
     * ONLY FOR AN ORGANIZATION THAT HOLDS `ai_institutional_pool`. A Base or Pro
     * school has no pool, so nothing here can make its ceilings tighter than
     * they were before this class learned about pools. That is deliberate: the
     * pool is a governance instrument an Institucional contract buys, not a new
     * restriction applied to everybody.
     *
     * AND IT IS OFF UNTIL SOMEBODY SETS A NUMBER. Both defaults in
     * `config('lapis.ai.pool')` are null, so an Institucional organization is
     * unrestricted by the pool until a contract writes a figure into its plan's
     * `limits['ai_pool']`. «Prepared for» is not the same as «imposed», and §18
     * of the brief asks for the first.
     *
     * @throws AiQuotaExceeded
     */
    protected function assertWithinPool(Organization $organization, User $user): void
    {
        if (! $this->poolApplies($organization)) {
            return;
        }

        $organizationMonthly = $this->poolLimit($organization, 'organization_monthly');

        if ($organizationMonthly !== null && $this->organizationPoolUsageThisMonth($organization) >= $organizationMonthly) {
            throw AiQuotaExceeded::forPool($organizationMonthly);
        }

        $userMonthly = $this->poolLimit($organization, 'user_monthly');

        if ($userMonthly !== null && $this->userPoolUsageThisMonth($organization, $user) >= $userMonthly) {
            throw AiQuotaExceeded::forPoolShare($userMonthly);
        }
    }

    /** Whether this organization's consumption is governed by a pool at all. */
    public function poolApplies(Organization $organization): bool
    {
        return $this->entitlements->allowsFor($organization, AiCapability::InstitutionalPool->moduleKey());
    }

    /**
     * The ceiling in force for one per-capability window, or null when there is
     * none.
     *
     * The contracted version's own figure wins. Without one, it is the SMALLER
     * of the platform default and the plan's ceiling in
     * `config('lapis.ai.plan_ceilings')`: an operator's platform-wide number
     * can tighten a listed plan and can never raise it.
     *
     * An organization with no subscription in force has no plan key, so only
     * the platform default applies to it. It holds no capability through a
     * plan either; only an explicit concession lets it reach an engine.
     *
     * @param  'user_daily'|'organization_monthly'  $window
     */
    public function limit(Organization $organization, AiCapability $capability, string $window): ?int
    {
        $version = $this->limits->planVersionFor($organization);
        $fromPlan = $this->planLimit($version, 'ai_quota.'.$capability->value.'.'.$window);

        if ($fromPlan !== null) {
            return $fromPlan;
        }

        $configured = config('lapis.ai.quotas.'.$capability->value.'.'.$window);
        $configured = is_int($configured) ? $configured : null;

        $ceiling = $version === null
            ? null
            : config('lapis.ai.plan_ceilings.'.$version->plan->key.'.'.$capability->value.'.'.$window);

        if (! is_int($ceiling)) {
            return $configured;
        }

        return $configured === null ? $ceiling : min($configured, $ceiling);
    }

    /**
     * The monthly token allowance of one user, or null when there is none.
     *
     * Read for the organization the request is made in, because a plan version
     * may set its own figure; what is measured against it is everything the
     * user spent, in every organization.
     */
    public function userMonthlyTokenLimit(?Organization $organization): ?int
    {
        $version = $organization === null ? null : $this->limits->planVersionFor($organization);
        $fromPlan = $this->planLimit($version, self::USER_TOKENS_LIMIT_KEY.'.monthly');

        if ($fromPlan !== null) {
            return $fromPlan;
        }

        $configured = config('lapis.ai.user_monthly_tokens');

        return is_int($configured) ? $configured : null;
    }

    /**
     * Input plus output tokens recorded for this user since the 1st.
     *
     * NOT SCOPED TO AN ORGANIZATION: the allowance belongs to the person. A
     * failed call the engine answered counts what it was billed; a blocked call,
     * or one with no answer, records no tokens and adds nothing.
     *
     * CHECKED BEFORE THE CALL, so the call that crosses the ceiling goes
     * through — and so do any already in flight beside it.
     *
     * Served by `ai_usage_user_capability_idx`: a lookup by user, with the
     * date filtered inside the index (the retention period bounds how many
     * rows one user can have).
     */
    public function userTokensThisMonth(User $user): int
    {
        return (int) AiUsageEvent::query()
            ->where('user_id', $user->getKey())
            ->countsTowardsQuota()
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum(DB::raw('COALESCE(input_tokens, 0) + COALESCE(output_tokens, 0)'));
    }

    /**
     * How much of the monthly allowance is used, as a whole percentage capped at
     * 100, or null when there is no allowance. Rounded down, so 100 means spent.
     */
    public function userMonthlyPercentageUsed(Organization $organization, User $user): ?int
    {
        $limit = $this->exempt->includes($user) ? null : $this->userMonthlyTokenLimit($organization);

        if ($limit === null) {
            return null;
        }

        return $limit <= 0 ? 100 : min(100, intdiv($this->userTokensThisMonth($user) * 100, $limit));
    }

    /**
     * The pool ceiling in force for one window, or null when there is none.
     *
     * @param  'organization_monthly'|'user_monthly'  $window
     */
    public function poolLimit(Organization $organization, string $window): ?int
    {
        return $this->poolLimitForPlan($this->limits->planVersionFor($organization), $window);
    }

    /**
     * The same ceiling for a plan version: the plan's own limit first, then the
     * installation's.
     *
     * @param  'organization_monthly'|'user_monthly'  $window
     */
    public function poolLimitForPlan(?PlanVersion $version, string $window): ?int
    {
        $fromPlan = $this->planLimit($version, self::POOL_LIMIT_KEY.'.'.$window);

        if ($fromPlan !== null) {
            return $fromPlan;
        }

        $configured = config('lapis.ai.pool.'.$window);

        return is_int($configured) ? $configured : null;
    }

    /** How many billable calls this user has made today, for one capability. */
    public function userUsageToday(AiCapability $capability, User $user): int
    {
        return AiUsageEvent::query()
            ->where('user_id', $user->getKey())
            ->where('capability', $capability->value)
            ->countsTowardsQuota()
            ->where('created_at', '>=', now()->startOfDay())
            ->count();
    }

    /** How many billable calls this organization has made this month, for one capability. */
    public function organizationUsageThisMonth(AiCapability $capability, Organization $organization): int
    {
        return AiUsageEvent::query()
            ->forOrganization($organization->getKey())
            ->where('capability', $capability->value)
            ->countsTowardsQuota()
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();
    }

    /**
     * Everything this organization has spent this month, across every
     * capability — what the pool actually measures.
     *
     * NOT FILTERED BY CAPABILITY, on purpose. A pool that counted each
     * capability separately would be a set of per-capability quotas with
     * another name; what an institution buys is a total.
     */
    public function organizationPoolUsageThisMonth(Organization $organization): int
    {
        return AiUsageEvent::query()
            ->forOrganization($organization->getKey())
            ->countsTowardsQuota()
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();
    }

    /**
     * One member's share of the pool this month.
     *
     * SCOPED TO THE ORGANIZATION, not just to the user. A teacher may belong to
     * a personal organization and to a school; what they spent in one is not
     * part of the other's pool.
     */
    public function userPoolUsageThisMonth(Organization $organization, User $user): int
    {
        return AiUsageEvent::query()
            ->forOrganization($organization->getKey())
            ->where('user_id', $user->getKey())
            ->countsTowardsQuota()
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();
    }

    /**
     * What the CONTRACTED PLAN VERSION says at a dotted path inside its frozen
     * `limits` JSON, or null when it says nothing.
     *
     * The version rather than the plan, since ADR-0008: an AI pool is a
     * quantitative promise like any other, and an organization that bought a
     * 5000-call pool keeps it when the plan starts selling 2000.
     *
     * `Limits::parse()` is deliberately NOT used: it throws on a key a plan
     * does not define, and «the plan does not define this» is the normal,
     * expected answer here rather than a configuration error.
     */
    protected function planLimit(?PlanVersion $version, string $path): ?int
    {
        if ($version === null) {
            return null;
        }

        $value = data_get($version->limits ?? [], $path);

        // A non-integer is treated as «not configured» rather than as an error:
        // this is an optional override, and an override nobody has set must not
        // be able to break a request path.
        return is_int($value) && $value >= 0 ? $value : null;
    }
}
