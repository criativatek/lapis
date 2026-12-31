<?php

namespace App\Support\Entitlements;

use App\Models\CapabilityGrant;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\PlanVersion;
use App\Models\SubscriptionStatus;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\HigherEducation\Activation;
use App\Support\HigherEducation\RestrictedConclusion;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Answers "may this organization use this module, and how much?".
 *
 * The answer is the modules of the plan VERSION the organization contracted
 * (ADR-0008 — never the composition that plan carries today), plus
 * per-organization overrides on top — resolved into one of three states
 * (`AccessState`) rather than a bare boolean, so a temporarily-suspended
 * organization can be told apart from one that never had the module at all
 * (§Lote 2). `allows()`/`modules()` are the
 * original boolean primitive, kept byte-for-byte compatible and now
 * implemented on top of the state resolution below, not duplicating it.
 *
 * Every check runs here, on the server (§8.2): hiding a menu item in the UI is
 * presentation, not access control.
 */
class Entitlements
{
    /** @var array<int, array<string, AccessState>> Resolved access state per module key, per organization, for this request. */
    protected array $resolved = [];

    /**
     * @var array<int, EloquentCollection<int, OrganizationSubscription>> As subscrições que `resolve()` já leu,
     *                                                                    por organização — para quem precisa delas no mesmo pedido não as voltar a pedir.
     */
    protected array $subscriptions = [];

    /** @var array<string, bool> Se cada área experimental tem alguma concessão (em qualquer organização), memorizado como `$resolved`. */
    protected array $experimentalAreaHasGrants = [];

    /**
     * Por organização: as chaves com uma exceção desligada em vigor, e o motivo
     * dessa exceção. Uma consulta por organização e pedido (`switchedOffReasonsFor()`).
     *
     * @var array<int, array<string, string|null>>
     */
    protected array $switchedOffReasons = [];

    public function __construct(protected CurrentOrganization $currentOrganization) {}

    public function allows(string $moduleKey): bool
    {
        if (! $this->currentOrganization->isResolved()) {
            return false;
        }

        return $this->allowsFor($this->currentOrganization->get(), $moduleKey);
    }

    public function allowsFor(Organization $organization, string $moduleKey): bool
    {
        return $this->accessStateFor($organization, $moduleKey)->permitsWrite();
    }

    public function accessState(string $moduleKey): AccessState
    {
        if (! $this->currentOrganization->isResolved()) {
            return AccessState::Locked;
        }

        return $this->accessStateFor($this->currentOrganization->get(), $moduleKey);
    }

    public function accessStateFor(Organization $organization, string $moduleKey): AccessState
    {
        return $this->accessStatesFor($organization)[$moduleKey] ?? AccessState::Locked;
    }

    /**
     * Whether an override in force explicitly withdraws this module from the
     * organization — as opposed to its plan merely not including it.
     */
    public function isSwitchedOffFor(Organization $organization, string $moduleKey): bool
    {
        return OrganizationModuleOverride::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('enabled', false)
            ->whereHas('module', fn ($query) => $query->where('key', $moduleKey))
            ->get()
            ->contains(fn (OrganizationModuleOverride $override): bool => $override->isInForce());
    }

    /**
     * As chaves com uma exceção desligada em vigor nesta organização, e o motivo
     * de cada uma — calculado uma vez por pedido (até ao próximo `flush()`).
     *
     * @return array<string, string|null>
     */
    public function switchedOffReasonsFor(Organization $organization): array
    {
        return $this->switchedOffReasons[$organization->getKey()] ??= OrganizationModuleOverride::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('enabled', false)
            ->with('module')
            ->get()
            ->filter(fn (OrganizationModuleOverride $override): bool => $override->isInForce())
            ->mapWithKeys(fn (OrganizationModuleOverride $override): array => [$override->module->key => $override->reason])
            ->all();
    }

    /**
     * @return array<string, AccessState>
     */
    public function accessStates(): array
    {
        if (! $this->currentOrganization->isResolved()) {
            return [];
        }

        return $this->accessStatesFor($this->currentOrganization->get());
    }

    /**
     * The full access-state map for this organization, computed once and
     * reused by every other method below — never one subscription/override
     * query per module key asked about.
     *
     * A key absent from the map is `Locked`: only keys the base subscription
     * grants (`Allowed`/`ReadOnly`) or an override touches are ever stored, so
     * this is not literally every catalogued key, but it answers exactly as
     * if it were — `accessStateFor()` falls back to `Locked` for anything
     * missing, which is the correct answer for a key nothing currently grants.
     *
     * @return array<string, AccessState>
     */
    public function accessStatesFor(Organization $organization): array
    {
        return $this->resolved[$organization->getKey()] ??= $this->resolve($organization);
    }

    public function canRead(string $moduleKey): bool
    {
        if (! $this->currentOrganization->isResolved()) {
            return false;
        }

        return $this->canReadFor($this->currentOrganization->get(), $moduleKey);
    }

    public function canReadFor(Organization $organization, string $moduleKey): bool
    {
        return $this->accessStateFor($organization, $moduleKey)->permitsRead();
    }

    /**
     * @return list<string>
     */
    public function modules(): array
    {
        if (! $this->currentOrganization->isResolved()) {
            return [];
        }

        return $this->modulesFor($this->currentOrganization->get());
    }

    /**
     * The module keys currently `Allowed` — the exact set `allowsFor()` would
     * say yes to, one at a time. Identical output to the pre-Lote-2 boolean
     * resolver for every scenario that existed before it: a `ReadOnly` module
     * (new in this Lote) is deliberately excluded here, the same as `Locked`.
     *
     * @return list<string>
     */
    public function modulesFor(Organization $organization): array
    {
        return array_keys(array_filter(
            $this->accessStatesFor($organization),
            fn (AccessState $state): bool => $state->permitsWrite(),
        ));
    }

    /**
     * @return list<string>
     */
    public function readOnlyModules(): array
    {
        if (! $this->currentOrganization->isResolved()) {
            return [];
        }

        return $this->readOnlyModulesFor($this->currentOrganization->get());
    }

    /**
     * @return list<string>
     */
    public function readOnlyModulesFor(Organization $organization): array
    {
        return array_keys(array_filter(
            $this->accessStatesFor($organization),
            fn (AccessState $state): bool => $state === AccessState::ReadOnly,
        ));
    }

    /**
     * As subscrições da organização (as mais recentes primeiro), as MESMAS que a
     * resolução dos direitos lê — e lê em quase todos os pedidos. Usar isto em
     * vez de consultar de novo custa zero consultas quando os direitos já foram
     * resolvidos neste pedido (ex.: o aviso do período experimental).
     *
     * @return EloquentCollection<int, OrganizationSubscription>
     */
    public function subscriptionsFor(Organization $organization): EloquentCollection
    {
        if (! array_key_exists($organization->getKey(), $this->subscriptions)) {
            $this->resolved[$organization->getKey()] = $this->resolve($organization);
        }

        return $this->subscriptions[$organization->getKey()];
    }

    /**
     * Drop any memoized answer. Needed after changing a plan or an override
     * inside a single request or test.
     */
    public function flush(): void
    {
        $this->resolved = [];
        $this->subscriptions = [];
        $this->experimentalAreaHasGrants = [];
        $this->switchedOffReasons = [];
    }

    /**
     * Rule 4 of `resolve()`: what a plan change leaves consultable.
     *
     * The organization's own history is the only source — no column, no flag
     * and no migration. Every subscription that ever TOOK EFFECT (`starts_at`
     * at or before now, whatever its status became afterwards) is read for the
     * capabilities ITS OWN CONTRACTED VERSION granted; a capability that
     * appears there, is not granted by whatever is in force today, and is
     * named by `RetainedOnDowngrade`, becomes `ReadOnly`.
     *
     * THE VERSION, NEVER THE PLAN — this is the method ADR-0008 was written
     * around. Reading `$subscription->plan->modules` answered «what could this
     * teacher do when they wrote this?» with the composition that plan has
     * TODAY, so re-running the seeder silently rewrote the past. A historical
     * subscription now names the historical offer, and publishing Pro v2
     * cannot reach an organization that only ever had v1.
     *
     * Rows SCHEDULED to start later are skipped, and that exclusion is
     * load-bearing rather than tidy: `ChangeOrganizationPlan::startProTrial()`
     * pre-creates a dormant Base row dated at the trial's end, and reading it
     * as history would describe a plan the organization has not been on yet.
     * Once the trial does end, the Trial row itself is history like any other,
     * so a teacher who wrote sumários during a trial can still open them —
     * which is exactly the promise «downgrade não destrutivo» makes.
     *
     * Never overwrites an entry already decided: a key the current plan
     * grants stays `Allowed`. Overrides are applied after this returns and
     * therefore still win, in both directions — an `enabled = false` override
     * locks a key this would have made `ReadOnly`.
     *
     * @param  array<string, AccessState>  $states
     * @param  Collection<int, OrganizationSubscription>  $subscriptions
     */
    protected function retainReadOnlyAfterDowngrade(array &$states, $subscriptions, OrganizationSubscription $inForce): void
    {
        $now = Carbon::now();

        foreach ($subscriptions as $subscription) {
            if ($subscription->is($inForce) || $subscription->starts_at->greaterThan($now)) {
                continue;
            }

            foreach ($subscription->planVersion->modules as $module) {
                if (isset($states[$module->key]) || ! RetainedOnDowngrade::includes($module->key)) {
                    continue;
                }

                $states[$module->key] = AccessState::ReadOnly;
            }
        }
    }

    /**
     * Rule 1b of `resolve()` (ADR-0008, adenda de 2026-12-12): the capabilities the CURRENT
     * published version of the subscription's own plan includes AND that
     * `ExtendedToEarlierVersions` names. Empty when the subscription already is on the
     * current version — the ordinary case, which costs one small query and nothing else.
     *
     * Additive only, and only ever for the subscription being resolved (in force, or the
     * suspended one): historical subscriptions are never read through this, so publishing
     * a version cannot reinterpret the past. The contracted version itself is not touched.
     *
     * @return list<string>
     */
    protected function extendedFromCurrentVersion(OrganizationSubscription $subscription): array
    {
        $currentId = PlanVersion::query()
            ->where('plan_id', $subscription->plan_id)
            ->whereNotNull('published_at')
            ->whereNull('retired_at')
            ->orderByDesc('version')
            ->value('id');

        if ($currentId === null || (int) $currentId === (int) $subscription->plan_version_id) {
            return [];
        }

        /** @var list<string> $keys */
        $keys = Module::query()
            ->whereIn('key', ExtendedToEarlierVersions::KEYS)
            ->whereIn('id', DB::table('module_plan_version')->where('plan_version_id', $currentId)->select('module_id'))
            ->pluck('key')
            ->all();

        return $keys;
    }

    /**
     * The state-resolution algorithm (§Lote 2):
     *
     * 1. The subscription currently `isInForce()`, if any, sets every one of
     *    the modules of ITS OWN CONTRACTED VERSION to `Allowed`.
     * 2. Otherwise, if the MOST RECENT subscription overall (same ordering as
     *    below — newest `starts_at`, then newest `id`) is specifically
     *    `Suspended`, every one of the modules of ITS OWN CONTRACTED VERSION
     *    is `ReadOnly` instead — a suspension is a pause, not a removal, so
     *    what was there stays visible.
     * 3. Otherwise — no subscription at all, the most recent one is
     *    `Expired`, or a grants-access status (`Active`/`Trial`) whose date
     *    window simply lapsed without anyone explicitly suspending it —
     *    nothing is granted at all. This is deliberately identical to
     *    pre-Lote-2 behaviour: only an EXPLICIT `suspend()` produces
     *    `ReadOnly`; a naturally time-lapsed subscription is exactly as
     *    locked as it always was (see the Lote 2 report's open questions).
     * 1b. On top of 1 and 2, the capabilities `ExtendedToEarlierVersions` names
     *    that the CURRENT version of the same plan includes are granted too, in
     *    the same state (`Allowed` in force, `ReadOnly` suspended). Additive
     *    only; the contracted version is never written to.
     * 4. WHEN — AND ONLY WHEN — SOMETHING IS IN FORCE (case 1), a capability
     *    the organization USED TO HOLD, no longer holds, and that
     *    `RetainedOnDowngrade` names, resolves to `ReadOnly` rather than
     *    falling through to `Locked`. This is §19 of the Matriz Mestre —
     *    «alguns workflows Pro com dados históricos podem ficar read_only» —
     *    and §15's literal Pro → Base example, which expects
     *    `lessons_workspace` and `teacher_timetable` to be consultable
     *    after the change rather than gone. It is scoped to case 1 on
     *    purpose: a subscription that simply lapsed leaving NOTHING in force
     *    is not a downgrade, it is an account with no plan, and it keeps the
     *    behaviour it always had. `RetainedOnDowngrade` is where the list of
     *    keys and the reason for each lives.
     *
     * Overrides are then applied on top, independently per module key: an
     * `enabled=false` override forces `Locked` regardless of the base state
     * (even downgrading a base `ReadOnly`); an `enabled=true` override forces
     * `Allowed` regardless of the base state (even upgrading a base `Locked`
     * or `ReadOnly`). Both are exactly today's pre-existing override
     * behaviour, made explicit under the three-state model rather than
     * changed by it — see the Lote 2 report for why this conservative choice
     * was kept rather than revisited.
     *
     * @return array<string, AccessState>
     */
    protected function resolve(Organization $organization): array
    {
        $subscriptions = OrganizationSubscription::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->with('planVersion.modules')
            // id as tiebreaker: two subscriptions with the same starts_at (a plan
            // changed the same second it was created) must resolve deterministically
            // to the newest one, not an arbitrary row.
            ->latest('starts_at')
            ->latest('id')
            ->get();

        $this->subscriptions[$organization->getKey()] = $subscriptions;

        $inForce = $subscriptions->first(fn (OrganizationSubscription $subscription) => $subscription->isInForce());

        $states = [];

        if ($inForce !== null) {
            foreach ($inForce->planVersion->modules as $module) {
                $states[$module->key] = AccessState::Allowed;
            }

            // Rule 1b: what the CURRENT version of the same plan extends to earlier versions.
            foreach ($this->extendedFromCurrentVersion($inForce) as $key) {
                $states[$key] ??= AccessState::Allowed;
            }

            $this->retainReadOnlyAfterDowngrade($states, $subscriptions, $inForce);
        } else {
            // Newest overall, thanks to the same ordering the query above
            // already applied.
            $mostRecent = $subscriptions->first();

            if ($mostRecent !== null && $mostRecent->status === SubscriptionStatus::Suspended) {
                foreach ($mostRecent->planVersion->modules as $module) {
                    $states[$module->key] = AccessState::ReadOnly;
                }

                foreach ($this->extendedFromCurrentVersion($mostRecent) as $key) {
                    $states[$key] ??= AccessState::ReadOnly;
                }
            }
        }

        $overrides = OrganizationModuleOverride::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->with('module')
            ->get()
            ->filter(fn (OrganizationModuleOverride $override) => $override->isInForce());

        foreach ($overrides as $override) {
            $states[$override->module->key] = $override->enabled ? AccessState::Allowed : AccessState::Locked;
        }

        // Temporary grants are the final additive layer. They can only upgrade
        // to Allowed, and an explicit in-force disabled override remains a hard
        // lock even here. Overlapping grants need no precedence: existence of
        // one active row is sufficient.
        $explicitlyLockedModuleIds = $overrides
            ->filter(fn (OrganizationModuleOverride $override): bool => ! $override->enabled)
            ->pluck('module_id')
            ->all();

        $grants = CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', Carbon::now())
            ->where('expires_at', '>', Carbon::now())
            ->with('modules')
            ->get();

        foreach ($grants as $grant) {
            foreach ($grant->modules as $module) {
                if (! in_array($module->getKey(), $explicitlyLockedModuleIds, true)) {
                    $states[$module->key] = AccessState::Allowed;
                }
            }
        }

        // Ativação autónoma do ensino superior já expirada: não se fecha a área a quem lá tem
        // trabalho (só consulta), e a data oficial avançada devolve a escrita. Um bloqueio
        // explícito da administração continua a valer.
        if (($states['higher_education'] ?? null) !== AccessState::Allowed
            && ! $overrides->contains(fn (OrganizationModuleOverride $override): bool => ! $override->enabled && $override->module->key === 'higher_education')
            && ($afterExpiry = Activation::accessAfterExpiry($organization)) !== null) {
            $states['higher_education'] = $afterExpiry;
        }

        // Fim de um acesso com data: conclusão restrita e, depois, consulta e exportação — nunca uma
        // área fechada a quem lá tem trabalho. Um bloqueio explícito da administração continua a valer.
        if (($states['higher_education'] ?? null) !== AccessState::Allowed
            && ! $overrides->contains(fn (OrganizationModuleOverride $override): bool => ! $override->enabled && $override->module->key === 'higher_education')
            && ($afterEnd = RestrictedConclusion::stateAfterEnd($organization)) !== null) {
            $states['higher_education'] = $afterEnd;
        }

        // Áreas experimentais (App\Support\ExperimentalAreas; o Superior não está registado): uma
        // experimentação terminada pela data não fecha a área a quem lá tem trabalho — fica em
        // consulta e exportação. Só atua sem nenhum estado resolvido: uma concessão em vigor já deu
        // `Allowed`, e um bloqueio explícito da administração já deu `Locked`. Uma revogação termina
        // todas as concessões da área, e a área fecha. Enquanto nenhuma organização tiver concessões
        // da área, não se consulta nada por organização (uma só consulta, memorizada).
        foreach (ExperimentalAreas::all() as $area) {
            if (! isset($states[$area->moduleKey()])
                && ($this->experimentalAreaHasGrants[$area->key()] ??= $area->hasAnyGrant())
                && $area->hasExpiredGrant($organization)) {
                $states[$area->moduleKey()] = AccessState::ReadOnly;
            }
        }

        return $states;
    }
}
