<?php

namespace App\Actions\Ai;

use App\Models\AuditEvent;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\User;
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
    /** As chaves de módulo que dão acesso a um motor de IA. */
    public const MODULE_KEYS = [
        'help_assistant',
        'ai_pedagogical_analysis',
        'ai_assessment',
        'ai_followup',
        'ai_strategies',
        'ai_reports',
        'ai_assistance',
    ];

    /** O motivo fixo das exceções escritas por esta ação; o do operador vai para a auditoria. */
    public const OVERRIDE_REASON = 'IA desligada a pedido da organização';

    public const SWITCHED_OFF_EVENT = 'ai.organization_switched_off';

    public const SWITCHED_ON_EVENT = 'ai.organization_switched_on';

    /** O que o utilizador lê na Atividade: neutro, sem motivo nem autor. */
    public const SWITCHED_OFF_SUMMARY = 'IA desligada nesta organização, a pedido';

    public const SWITCHED_ON_SUMMARY = 'IA disponível outra vez nesta organização';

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

            // O que estava antes, para o repor ao ligar. As exceções que já são
            // desta ação (um desligar anterior a meio, por exemplo) não contam.
            $previous = $existing
                ->reject(fn (OrganizationModuleOverride $override): bool => $this->isOurs($override))
                ->map(fn (OrganizationModuleOverride $override): array => [
                    'module_key' => $override->module->key,
                    'enabled' => $override->enabled,
                    'reason' => $override->reason,
                    'starts_at' => $override->starts_at?->toDateTimeString(),
                    'ends_at' => $override->ends_at?->toDateTimeString(),
                ])
                ->values()
                ->all();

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
                'module_keys' => self::MODULE_KEYS,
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

            $this->record($organization, $operator, self::SWITCHED_ON_EVENT, self::SWITCHED_ON_SUMMARY, [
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

    /** A IA desta organização está desligada por esta ação (as sete chaves). */
    public function isOff(Organization $organization): bool
    {
        $modules = $this->modules();

        return $this->isOffWith($this->overridesOf($organization, $modules), $modules);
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
        $snapshots = $this->lastSwitchOff($organization)?->properties['previous_overrides'] ?? [];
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
        $modules = Module::query()->whereIn('key', self::MODULE_KEYS)->get();

        // Os módulos são dados de referência semeados em todos os ambientes:
        // faltar um é um problema maior do que esta ação, e desligar só parte
        // da IA seria prometer o que não se cumpre.
        if ($modules->count() !== count(self::MODULE_KEYS)) {
            throw new LogicException('AI modules missing from the catalogue: '.implode(', ', array_diff(self::MODULE_KEYS, $modules->pluck('key')->all())));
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
