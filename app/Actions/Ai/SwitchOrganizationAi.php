<?php

namespace App\Actions\Ai;

use App\Models\AuditEvent;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\User;
use App\Services\Ai\Gateway\AiCapability;
use App\Services\Audit\AuditLog;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Desligar (e voltar a ligar) toda a IA de uma organização, a pedido dela.
 *
 * O MECANISMO JÁ EXISTIA: uma exceção `organization_module_overrides` com
 * `enabled = false` numa chave de IA faz o `AiGateway` recusar o pedido
 * (`not_entitled`), mesmo a uma conta isenta e mesmo com uma concessão
 * temporária. Esta ação escreve essas exceções nas sete chaves que dão acesso a
 * um motor — as seis capacidades e a histórica `ai_assistance` —, numa só
 * transação, e retira-as.
 *
 * NADA SE PERDE AO DESLIGAR. Há uma exceção por módulo e organização (UNIQUE);
 * se já existia uma numa destas chaves (uma concessão, por exemplo), o seu
 * estado fica guardado no evento de auditoria e é reposto tal como estava
 * quando a IA volta a ser ligada. As exceções desta ação reconhecem-se pelo
 * motivo fixo `OVERRIDE_REASON`.
 *
 * O MOTIVO E O AUTOR SÃO DO BACKOFFICE. O motivo escrito por quem desliga fica
 * só nas propriedades do evento; o resumo é a indicação neutra que o dono da
 * conta lê na Atividade, e a Atividade mostra o autor como «Lapispro».
 *
 * IDEMPOTENTE: desligar uma organização já desligada, ou ligar uma que não foi
 * desligada por aqui, não escreve nada e devolve `false`.
 */
class SwitchOrganizationAi
{
    /**
     * As chaves de módulo que dão acesso a um motor de IA, hoje: as seis
     * capacidades e a histórica `ai_assistance`. Derivadas do catálogo
     * (`AiCapability::metered()`). ATENÇÃO a uma capacidade nova: nas organizações
     * já desligadas, a chave nova fica ABERTA até se clicar outra vez em «Desligar»
     * (o Backoffice mostra-as como «parcial»). Quem acrescentar uma capacidade
     * acrescenta também uma migração que a feche nessas organizações.
     *
     * @return list<string>
     */
    public static function moduleKeys(): array
    {
        $keys = [];

        foreach (AiCapability::metered() as $capability) {
            foreach ($capability->moduleKeys() as $key) {
                $keys[$key] = true;
            }
        }

        return array_keys($keys);
    }

    /** O motivo fixo das exceções escritas por esta ação; o do operador vai para a auditoria. */
    public const OVERRIDE_REASON = 'IA desligada a pedido da organização';

    public const SWITCHED_OFF_EVENT = 'ai.organization_switched_off';

    public const SWITCHED_ON_EVENT = 'ai.organization_switched_on';

    /** O que o utilizador lê na Atividade: neutro, sem motivo nem autor. */
    public const SWITCHED_OFF_SUMMARY = 'IA desligada nesta organização, a pedido';

    public const SWITCHED_ON_SUMMARY = 'IA disponível outra vez nesta organização';

    /** Ligar quando outras exceções de módulo continuam a fechar alguma chave de IA. */
    public const SWITCHED_ON_PARTIAL_SUMMARY = 'Pedido de desligar a IA retirado';

    /** Os dois eventos desta ação: a Atividade mostra-os «por Lapispro». */
    public const AUDIT_EVENTS = [self::SWITCHED_OFF_EVENT, self::SWITCHED_ON_EVENT];

    /** O autor que o utilizador vê nestes eventos, fora do Backoffice. */
    public const PLATFORM_AUTHOR = 'Lapispro';

    public function __construct(
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
        protected Entitlements $entitlements,
    ) {}

    /**
     * @param  string  $channel  por onde chegou: `backoffice` ou `console`
     * @return bool se alguma coisa mudou
     */
    public function off(Organization $organization, ?User $operator, string $reason, string $channel = 'backoffice'): bool
    {
        $reason = $this->validReason($reason);

        $changed = DB::transaction(function () use ($organization, $operator, $reason, $channel): bool {
            Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();

            $modules = $this->modules();
            $existing = $this->overridesOf($organization, $modules);

            if ($this->isOffWith($existing, $modules)) {
                return false;
            }

            // O que estava antes, para o repor ao ligar. Uma exceção que já é desta
            // ação (um desligar anterior que alguém deixou a meio, ou uma chave nova
            // no catálogo) herda o que o último desligar guardou para ela: nada se
            // perde por se desligar duas vezes.
            $inherited = $this->previousOverrides($organization);
            $previous = [];

            $byKey = $existing->keyBy(fn (OrganizationModuleOverride $override): string => $override->module->key);

            foreach ($modules as $module) {
                $override = $byKey->get($module->key);

                // Nossa, ou sem linha (apagada à mão depois de um desligar): herda o
                // que o desligar anterior guardou, se ainda não houve um ligar.
                if ($override === null || $this->isOurs($override)) {
                    if (isset($inherited[$module->key])) {
                        $previous[] = $inherited[$module->key];
                    }

                    continue;
                }

                $previous[] = [
                    'module_key' => $override->module->key,
                    'enabled' => $override->enabled,
                    'reason' => $override->reason,
                    'starts_at' => $override->starts_at?->toDateTimeString(),
                    'ends_at' => $override->ends_at?->toDateTimeString(),
                ];
            }

            foreach ($modules as $module) {
                OrganizationModuleOverride::query()
                    ->withoutGlobalScope('organization')
                    ->updateOrCreate(
                        ['organization_id' => $organization->getKey(), 'module_id' => $module->getKey()],
                        ['enabled' => false, 'reason' => self::OVERRIDE_REASON, 'starts_at' => null, 'ends_at' => null],
                    );
            }

            $this->record($organization, $operator, self::SWITCHED_OFF_EVENT, self::SWITCHED_OFF_SUMMARY, [
                'reason' => $reason,
                'channel' => $channel,
                'module_keys' => self::moduleKeys(),
                'previous_overrides' => $previous,
            ]);

            return true;
        });

        $this->entitlements->flush();

        return $changed;
    }

    /**
     * @param  string  $channel  por onde chegou: `backoffice` ou `console`
     * @return bool se alguma coisa mudou
     */
    public function on(Organization $organization, ?User $operator, string $reason, string $channel = 'backoffice'): bool
    {
        $reason = $this->validReason($reason);

        $changed = DB::transaction(function () use ($organization, $operator, $reason, $channel): bool {
            Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();

            $modules = $this->modules();
            $ours = $this->overridesOf($organization, $modules)->filter(fn (OrganizationModuleOverride $override): bool => $this->isOurs($override));

            if ($ours->isEmpty()) {
                return false;
            }

            $previous = $this->previousOverrides($organization);
            $restored = [];
            $present = $this->overridesOf($organization, $modules)->map(fn (OrganizationModuleOverride $override): string => $override->module->key)->all();

            // Uma exceção guardada cuja linha alguém apagou à mão entretanto: volta.
            foreach ($modules as $module) {
                $snapshot = $previous[$module->key] ?? null;

                if ($snapshot !== null && ! in_array($module->key, $present, true)) {
                    OrganizationModuleOverride::query()->withoutGlobalScope('organization')->create([
                        'organization_id' => $organization->getKey(),
                        'module_id' => $module->getKey(),
                        'enabled' => (bool) $snapshot['enabled'],
                        'reason' => $snapshot['reason'],
                        'starts_at' => $snapshot['starts_at'],
                        'ends_at' => $snapshot['ends_at'],
                    ]);
                    $restored[] = $module->key;
                }
            }

            foreach ($ours as $override) {
                $snapshot = $previous[$override->module->key] ?? null;

                if ($snapshot !== null) {
                    // A exceção que lá estava antes de desligar, tal como estava.
                    $override->forceFill([
                        'enabled' => (bool) $snapshot['enabled'],
                        'reason' => $snapshot['reason'],
                        'starts_at' => $snapshot['starts_at'],
                        'ends_at' => $snapshot['ends_at'],
                    ])->save();
                    $restored[] = $override->module->key;
                } else {
                    // Uma exceção que só existia por esta ação: sai.
                    $override->delete();
                }
            }

            // Outras exceções (de antes, repostas, ou escritas à mão) podem continuar
            // a fechar alguma chave: nesse caso o trilho não diz «disponível».
            $stillBlocked = $this->blockedKeys($organization);

            $this->record($organization, $operator, self::SWITCHED_ON_EVENT, $stillBlocked === [] ? self::SWITCHED_ON_SUMMARY : self::SWITCHED_ON_PARTIAL_SUMMARY, [
                'still_blocked' => $stillBlocked,
                'reason' => $reason,
                'channel' => $channel,
                'module_keys' => $ours->map(fn (OrganizationModuleOverride $override): string => $override->module->key)->values()->all(),
                'restored_overrides' => $restored,
            ]);

            return true;
        });

        $this->entitlements->flush();

        return $changed;
    }

    /** A IA desta organização está desligada por esta ação, em todas as chaves. */
    public function isOff(Organization $organization): bool
    {
        $modules = $this->modules();

        return $this->isOffWith($this->overridesOf($organization, $modules), $modules);
    }

    /**
     * O estado aplicado, para o Backoffice: `off` (desligada por esta ação em todas
     * as chaves), `partial` (alguma chave fechada — por esta ação ou por outra
     * exceção — mas não todas por esta ação) ou `plan` (nenhuma chave fechada).
     *
     * @return array{state: string, ours: int, blocked: int, total: int}
     */
    public function state(Organization $organization): array
    {
        $modules = $this->modules();
        $overrides = $this->overridesOf($organization, $modules);
        $ours = $overrides->filter(fn (OrganizationModuleOverride $override): bool => $this->isOurs($override))->count();
        $blocked = count($this->blockedKeys($organization));

        return [
            'state' => match (true) {
                $this->isOffWith($overrides, $modules) => 'off',
                $blocked > 0 || $ours > 0 => 'partial',
                default => 'plan',
            },
            'ours' => $ours,
            'blocked' => $blocked,
            'total' => $modules->count(),
        ];
    }

    /**
     * As chaves de IA fechadas agora por uma exceção desligada em vigor, desta
     * ação ou de outra.
     *
     * @return list<string>
     */
    public function blockedKeys(Organization $organization): array
    {
        return array_values($this->overridesOf($organization, $this->modules())
            ->filter(fn (OrganizationModuleOverride $override): bool => ! $override->enabled && $override->isInForce())
            ->map(fn (OrganizationModuleOverride $override): string => $override->module->key)
            ->sort()
            ->values()
            ->all());
    }

    /**
     * Esta ação fecha a capacidade nesta organização: todas as chaves que a dão
     * têm uma exceção desta ação em vigor. É a pergunta que o `AiGateway` faz para
     * dizer «desligada a pedido» em vez de «não incluída no plano».
     */
    public function closesCapability(Organization $organization, AiCapability $capability): bool
    {
        $keys = $capability->moduleKeys();

        $ours = OrganizationModuleOverride::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('enabled', false)
            ->where('reason', self::OVERRIDE_REASON)
            ->whereHas('module', fn ($query) => $query->whereIn('key', $keys))
            ->with('module')
            ->get()
            ->filter(fn (OrganizationModuleOverride $override): bool => $override->isInForce())
            ->map(fn (OrganizationModuleOverride $override): string => $override->module->key)
            ->unique();

        return $ours->count() === count($keys);
    }

    /** O último evento de desligar desta organização, se houver. */
    public function lastSwitchOff(Organization $organization): ?AuditEvent
    {
        return AuditEvent::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('event', self::SWITCHED_OFF_EVENT)
            ->latest('created_at')
            ->latest('id')
            ->first();
    }

    /**
     * As exceções que existiam antes do último desligar, por chave de módulo.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function previousOverrides(Organization $organization): array
    {
        // Só enquanto o último acontecimento for um desligar: depois de um ligar, o
        // que estava guardado já foi reposto.
        $last = AuditEvent::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereIn('event', self::AUDIT_EVENTS)
            ->latest('created_at')
            ->latest('id')
            ->first();

        $snapshots = $last?->event === self::SWITCHED_OFF_EVENT ? ($last->properties['previous_overrides'] ?? []) : [];
        $byKey = [];

        foreach (is_array($snapshots) ? $snapshots : [] as $snapshot) {
            if (is_array($snapshot) && is_string($snapshot['module_key'] ?? null)) {
                $byKey[$snapshot['module_key']] = $snapshot;
            }
        }

        return $byKey;
    }

    /** @return Collection<int, Module> */
    protected function modules(): Collection
    {
        $modules = Module::query()->whereIn('key', self::moduleKeys())->get();

        // Os módulos são dados de referência semeados em todos os ambientes:
        // faltar um é um problema maior do que esta ação, e desligar só parte
        // da IA seria prometer o que não se cumpre.
        if ($modules->count() !== count(self::moduleKeys())) {
            throw new LogicException('AI modules missing from the catalogue: '.implode(', ', array_diff(self::moduleKeys(), $modules->pluck('key')->all())));
        }

        return $modules;
    }

    /**
     * @param  Collection<int, Module>  $modules
     * @return Collection<int, OrganizationModuleOverride>
     */
    protected function overridesOf(Organization $organization, Collection $modules): Collection
    {
        return OrganizationModuleOverride::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereIn('module_id', $modules->modelKeys())
            ->with('module')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  Collection<int, OrganizationModuleOverride>  $overrides
     * @param  Collection<int, Module>  $modules
     */
    protected function isOffWith(Collection $overrides, Collection $modules): bool
    {
        return $overrides->count() === $modules->count()
            && $overrides->every(fn (OrganizationModuleOverride $override): bool => $this->isOurs($override) && $override->isInForce());
    }

    protected function isOurs(OrganizationModuleOverride $override): bool
    {
        return ! $override->enabled && $override->reason === self::OVERRIDE_REASON;
    }

    protected function validReason(string $reason): string
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 255) {
            throw new InvalidArgumentException('A reason of 3 to 255 characters is required.');
        }

        return $reason;
    }

    /** @param  array<string, mixed>  $properties */
    protected function record(Organization $organization, ?User $operator, string $event, string $summary, array $properties): void
    {
        $this->currentOrganization->runFor($organization, fn () => $operator === null
            ? $this->audit->recordWithoutCauser($event, $organization, $summary, $properties)
            : $this->audit->record($event, $organization, $operator, summary: $summary, properties: $properties));
    }
}
