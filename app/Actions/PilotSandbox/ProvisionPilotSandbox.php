<?php

namespace App\Actions\PilotSandbox;

use App\Actions\Admin\SetTestAccount;
use App\Actions\InternalDemo\InternalDemoRefused;
use App\Actions\InternalDemo\InternalDemoScenario;
use App\Actions\InternalDemo\ProvisionInternalDemoAccount;
use App\Actions\Organizations\CreatePersonalOrganization;
use App\Actions\Organizations\SubscribeOrganization;
use App\Actions\Usage\SetUsageClassification;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\UsageClassification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cria, completa ou retira a organização de ensaio de uma pessoa do piloto
 * (docs/organizacao-de-ensaio.md).
 *
 * O ÚNICO ESCRITOR DE `organizations.sandbox_of_user_id`. A pessoa tem de estar, pelo id, em
 * `lapis.ai.pilot.user_ids`; quem manda é um administrador da plataforma, e fica no rasto.
 *
 * IDEMPOTENTE. O cenário fictício é o da demonstração interna (`ProvisionInternalDemoAccount` e
 * `InternalDemoScenario`), e só cria o que falta. NADA É APAGADO: retirar é tirar a pertença, para
 * a organização deixar de aparecer; voltar a criar repõe-na.
 *
 * Nada aqui escreve na conta da pessoa nem nas suas outras organizações.
 */
class ProvisionPilotSandbox
{
    public const ORGANIZATION_NAME = 'Organização de ensaio (dados fictícios)';

    private const NOTE = 'Organização de ensaio do piloto (dados fictícios).';

    public function __construct(
        protected CreatePersonalOrganization $createPersonalOrganization,
        protected SubscribeOrganization $subscribe,
        protected ProvisionInternalDemoAccount $scenario,
        protected SetTestAccount $setTestAccount,
        protected SetUsageClassification $setUsageClassification,
        protected CurrentOrganization $currentOrganization,
        protected Entitlements $entitlements,
        protected AuditLog $audit,
    ) {}

    /** @return list<int> os ids da configuração do servidor, e nunca um email */
    public static function listedUserIds(): array
    {
        $ids = array_map('trim', explode(',', (string) config('lapis.ai.pilot.user_ids')));

        return array_values(array_unique(array_map('intval', array_filter($ids, fn (string $id): bool => ctype_digit($id) && (int) $id > 0))));
    }

    /**
     * A pessoa a que o pedido se refere: a indicada, que tem de estar na lista, ou a única da lista.
     */
    public function person(?int $userId): User
    {
        $listed = self::listedUserIds();

        if ($userId === null) {
            if (count($listed) !== 1) {
                throw new InternalDemoRefused($listed === []
                    ? 'LAPIS_AI_PILOT_USER_IDS não indica ninguém.'
                    : 'Há mais do que uma pessoa na lista: indique --user.');
            }

            $userId = $listed[0];
        } elseif (! in_array($userId, $listed, true)) {
            throw new InternalDemoRefused('Esse id não está em LAPIS_AI_PILOT_USER_IDS.');
        }

        return User::query()->whereKey($userId)->first()
            ?? throw new InternalDemoRefused('Não existe conta com esse id.');
    }

    /**
     * A pessoa de uma organização de ensaio QUE JÁ EXISTE, para a retirar ou conferir. Não depende da
     * lista do piloto: tirar o id da configuração é a primeira coisa que se faz ao desligar, e não
     * pode deixar a organização por retirar.
     */
    public function holder(?int $userId): User
    {
        if ($userId === null) {
            $listed = self::listedUserIds();
            $holders = Organization::query()->whereNotNull('sandbox_of_user_id')->pluck('sandbox_of_user_id');
            $userId = count($listed) === 1 ? $listed[0] : ($holders->count() === 1 ? (int) $holders->first() : null);

            if ($userId === null) {
                throw new InternalDemoRefused('Indique --user.');
            }
        }

        $person = User::query()->whereKey($userId)->first()
            ?? throw new InternalDemoRefused('Não existe conta com esse id.');

        if ($this->existing($person) === null && ! in_array($userId, self::listedUserIds(), true)) {
            throw new InternalDemoRefused('Essa pessoa não tem organização de ensaio.');
        }

        return $person;
    }

    public function existing(User $person): ?Organization
    {
        return Organization::query()->where('sandbox_of_user_id', $person->getKey())->first();
    }

    /**
     * O que existe e o que falta, sem escrever.
     *
     * @return array{steps: array<string, string>, ids: array<string, int|string|null>, refusal: string|null}
     */
    public function describe(User $person): array
    {
        $organization = $this->existing($person);

        $steps = [
            'organizacao' => $organization !== null ? 'existe' : 'criar',
            'pertenca' => $organization !== null && $organization->members()->whereKey($person->getKey())->exists() ? 'existe' : 'criar',
            'marca_teste' => $organization?->is_test_account === true ? 'existe' : 'criar',
            'classificacao_utilizacao' => $organization?->usage_classification === UsageClassification::Test->value ? 'existe' : 'criar',
            'plano_pro' => $organization !== null && $this->subscriptionsInForce($organization)->isNotEmpty() ? 'existe' : 'criar',
        ];

        $scenario = $organization === null ? [] : $this->currentOrganization->runFor($organization, fn (): array => $this->scenario->fictitiousScenarioState());

        foreach (['ano_letivo', 'perfil', 'turma', 'alunos', 'primeiro_elemento', 'elemento_periodo_em_curso', 'relatorio', ...InternalDemoScenario::STEPS] as $step) {
            $steps[$step] = ($scenario[$step] ?? false) ? 'existe' : 'criar';
        }

        return ['steps' => $steps, 'ids' => $this->ids($organization), 'refusal' => $this->refusal($person, $organization)];
    }

    /**
     * Cria o que falta, numa só transação, e audita.
     *
     * @return array{steps: array<string, string>, ids: array<string, int|string|null>}
     */
    public function apply(User $operator, User $person): array
    {
        $this->assertOperator($operator);

        return DB::transaction(function () use ($operator, $person): array {
            $before = $this->describe($person);

            if ($before['refusal'] !== null) {
                throw new InternalDemoRefused($before['refusal']);
            }

            $organization = $this->existing($person) ?? $this->create($person);

            if (! $organization->members()->whereKey($person->getKey())->exists()) {
                $organization->members()->attach($person, ['joined_at' => Carbon::now()]);
            }

            // Depois de um `retire` o plano está terminado: repõe-se.
            if ($this->subscriptionsInForce($organization)->isEmpty()) {
                $this->subscribe->subscribe($organization, Plan::query()->where('key', 'pro')->firstOrFail());
                $this->entitlements->flush();
            }

            if (! $organization->is_test_account) {
                $this->setTestAccount->set($organization, $operator, true, self::NOTE);
            }

            $organization = $this->reload($organization);

            if ($organization->usage_classification !== UsageClassification::Test->value) {
                $this->setUsageClassification->set($organization, $operator, UsageClassification::Test, self::NOTE);
            }

            $organization = $this->reload($organization);

            $this->currentOrganization->runFor($organization, fn () => $this->scenario->buildFictitiousScenario($person));
            $this->entitlements->flush();

            $steps = array_map(fn (string $state): string => $state === 'criar' ? 'criado' : 'existe', $before['steps']);
            $created = array_keys(array_filter($steps, fn (string $state): bool => $state === 'criado'));

            if ($created !== []) {
                $this->audit->recordPlatform('admin.pilot_sandbox_provisioned', $operator, 'Organização de ensaio criada ou completada (dados fictícios).', [
                    'organization_id' => $organization->getKey(),
                    'user_id' => $person->getKey(),
                    'created' => $created,
                ]);
            }

            return ['steps' => $steps, 'ids' => $this->ids($this->reload($organization))];
        });
    }

    /**
     * Tira a pertença: a organização sai do seletor e a sessão que a tinha volta à real no pedido
     * seguinte. Os dados ficam. Devolve se alguma coisa mudou.
     */
    public function retire(User $operator, User $person): bool
    {
        $this->assertOperator($operator);

        return DB::transaction(function () use ($operator, $person): bool {
            $organization = $this->existing($person)
                ?? throw new InternalDemoRefused('Essa pessoa não tem organização de ensaio.');

            // O plano termina com a retirada: uma versão anterior, que não conhece a marca, não conta
            // uma conta de teste com o Pro em vigor.
            $ended = 0;

            foreach ($this->subscriptionsInForce($organization) as $subscription) {
                $subscription->forceFill(['status' => SubscriptionStatus::Expired, 'ends_at' => Carbon::now()])->save();
                $ended++;
            }

            $detached = $organization->members()->detach($person->getKey());
            $this->entitlements->flush();

            if ($detached === 0 && $ended === 0) {
                return false;
            }

            $this->audit->recordPlatform('admin.pilot_sandbox_retired', $operator, 'Organização de ensaio retirada (os dados ficam).', [
                'organization_id' => $organization->getKey(),
                'user_id' => $person->getKey(),
            ]);

            return true;
        });
    }

    /** @return Collection<int, OrganizationSubscription> */
    private function subscriptionsInForce(Organization $organization): Collection
    {
        return OrganizationSubscription::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->get()
            ->filter(fn (OrganizationSubscription $subscription): bool => $subscription->isInForce())
            ->values();
    }

    private function assertOperator(User $operator): void
    {
        if (! $operator->isPlatformAdmin()) {
            throw new InternalDemoRefused('Só um administrador da plataforma mexe na organização de ensaio.');
        }
    }

    private function refusal(User $person, ?Organization $organization): ?string
    {
        if ($person->anonymized_at !== null || $person->isDeactivated() || $person->isClosureRequested()) {
            return 'A conta está desativada, em encerramento ou anonimizada: nada é feito.';
        }

        if ($person->personalOrganization() === null) {
            return 'A conta não tem organização pessoal: o ensaio é sempre uma segunda organização.';
        }

        if ($organization === null) {
            return null;
        }

        if ((int) $organization->owner_id !== (int) $person->getKey()
            || $organization->members()->where('users.id', '!=', $person->getKey())->exists()) {
            return 'A organização de ensaio tem outro dono ou mais membros: nada é feito.';
        }

        return null;
    }

    private function create(User $person): Organization
    {
        $organization = $this->createPersonalOrganization->create($person, Plan::query()->where('key', 'pro')->firstOrFail());

        // `forceFill`: nem o nome escolhido nem a marca são do `#[Fillable]`.
        $organization->forceFill([
            'name' => self::ORGANIZATION_NAME,
            'sandbox_of_user_id' => $person->getKey(),
        ])->save();

        return $organization;
    }

    private function reload(Organization $organization): Organization
    {
        return Organization::query()->whereKey($organization->getKey())->firstOrFail();
    }

    /**
     * Só identificadores técnicos.
     *
     * @return array<string, int|string|null>
     */
    private function ids(?Organization $organization): array
    {
        return $organization === null ? [] : $this->scenario->fictitiousScenarioIds($organization);
    }
}
