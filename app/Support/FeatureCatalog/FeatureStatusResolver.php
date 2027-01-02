<?php

namespace App\Support\FeatureCatalog;

use App\Models\Module;
use App\Models\Plan;
use App\Services\Ai\AiExternalCommunication;
use App\Services\Ai\Budget\AiBudgetSettings;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiUseCase;
use App\Support\Commercial\FounderAvailability;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\HigherEducation\ExperimentalPeriod;
use App\Support\HigherEducation\SelfService;
use App\Support\Legal\PrivacyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Calcula o estado efetivo de cada funcionalidade a partir dos MECANISMOS DA APLICAÇÃO — a
 * configuração carregada, os interruptores de IA, os planos e concessões, as datas legais e as
 * áreas experimentais. Não é uma segunda fonte de verdade: não grava nada e não decide acessos.
 *
 * Uma instância por pedido: o que vem da base de dados é lido uma só vez, e o número de consultas
 * não cresce com o número de funcionalidades.
 *
 * @phpstan-import-type Feature from FeatureCatalog
 * @phpstan-import-type Gate from FeatureCatalog
 *
 * @phpstan-type Status array{
 *     state: FeatureState, explanation: string, since: CarbonImmutable|null, plans: list<string>|null,
 *     gates: list<array{status: string, sentence: string}>, incoherences: list<string>, published: bool|null
 * }
 */
class FeatureStatusResolver
{
    private const TIMEZONE = 'Europe/Lisbon';

    /** @var array<string, Status> */
    private array $resolved = [];

    /** @var array<string, list<string>>|null chave do módulo => chaves dos planos que o incluem */
    private ?array $planModules = null;

    /** @var array<string, string> chave do plano => nome */
    private array $planNames = [];

    /** @var array<string, int>|null chave do módulo => contas com concessão ou exceção em vigor */
    private ?array $grantedAccounts = null;

    /** @var list<AiUseCase>|null */
    private ?array $switchedOnUseCases = null;

    private ?bool $aiEngineReady = null;

    public function __construct(
        private readonly FeatureCatalog $catalog,
        private readonly AiFeatureSwitches $aiSwitches,
        private readonly AiExternalCommunication $aiCommunication,
        private readonly AiBudgetSettings $aiBudget,
        private readonly FounderAvailability $founder,
    ) {}

    /** @return Status */
    public function statusOf(string $id): array
    {
        return $this->resolved[$id] ??= $this->resolve($this->catalog->all()[$id]);
    }

    /** @return array<string, string> chave => nome, pela ordem comercial */
    public function planNames(): array
    {
        $this->loadPlans();

        return $this->planNames;
    }

    /**
     * @param  Feature  $feature
     * @return Status
     */
    private function resolve(array $feature): array
    {
        $gates = array_map(fn (array $gate): GateResult => $this->evaluate($gate), $feature['gates']);
        $incoherences = [];
        $published = $this->published($feature);

        $integrated = in_array($feature['development'], ['integrated', 'partial'], true);

        // A marca no código tem de concordar com o que o catálogo diz.
        if ($feature['route'] !== null) {
            $exists = Route::has($feature['route']);

            if ($integrated && ! $exists) {
                $incoherences[] = 'O catálogo diz que está na aplicação, mas o código não a tem.';
            } elseif (! $integrated && $exists) {
                $incoherences[] = 'O catálogo diz que não está integrada, mas o código já a tem.';
            }
        }

        $switchedOn = array_filter($gates, fn (GateResult $gate): bool => $gate->switchedOn) !== [];

        foreach ($feature['depends_on'] as $dependency) {
            $status = $this->statusOf($dependency);
            $name = $this->catalog->all()[$dependency]['name'];

            if ($status['state']->isOpenToTeachers()) {
                continue;
            }

            // Quem depende de uma funcionalidade em piloto não está aberto a mais ninguém.
            if ($status['state'] === FeatureState::Pilot) {
                $gates[] = new GateResult(GateResult::PASS, "Só para quem tem «{$name}»: contas escolhidas.", audience: 'pilot');

                continue;
            }

            $gates[] = new GateResult(
                $status['state'] === FeatureState::Scheduled ? GateResult::SCHEDULED : GateResult::CLOSED,
                "Depende de «{$name}», que não está disponível.",
                $status['since'],
            );

            if ($switchedOn && $status['state'] !== FeatureState::Scheduled) {
                $incoherences[] = "Está ligada, mas depende de «{$name}», que não está disponível.";
            }
        }

        $first = fn (string $status): ?GateResult => array_values(array_filter($gates, fn (GateResult $gate): bool => $gate->status === $status))[0] ?? null;

        $plans = null;
        $audience = $feature['audience'];

        foreach ($gates as $gate) {
            $plans = $gate->plans ?? $plans;

            if ($gate->audience !== null && $audience === 'all') {
                $audience = $gate->audience;
            }
        }

        $since = null;

        foreach ($gates as $gate) {
            if ($gate->status === GateResult::SCHEDULED && $gate->from !== null && ($since === null || $gate->from->isAfter($since))) {
                $since = $gate->from;
            }
        }

        if (! $integrated || $published === false) {
            $state = FeatureState::NotPublished;
            $explanation = $published === false && $integrated
                ? 'Ainda não está na versão em execução.'
                : FeatureCatalog::DEVELOPMENT[$feature['development']].'.';
        } elseif ($blocked = $first(GateResult::BLOCKED)) {
            $state = FeatureState::Blocked;
            $explanation = $blocked->sentence;
        } elseif ($closed = $first(GateResult::CLOSED)) {
            $state = FeatureState::Off;
            $explanation = 'Publicada, mas indisponível. '.$closed->sentence;
        } elseif ($unknown = $first(GateResult::UNKNOWN)) {
            $state = FeatureState::Unknown;
            $explanation = $unknown->sentence;
        } elseif ($scheduled = $first(GateResult::SCHEDULED)) {
            $state = FeatureState::Scheduled;
            $explanation = $since === null
                ? $scheduled->sentence
                : 'Disponível a partir de '.$since->format('d/m/Y').'.'.($switchedOn ? ' A configuração está ativa, aguardando a entrada em vigor das condições.' : '');
        } else {
            [$state, $explanation] = match (true) {
                $audience === 'platform' => [FeatureState::PlatformOnly, 'Disponível apenas à equipa da plataforma.'],
                $audience === 'demo' => [FeatureState::DemoOnly, 'Responde apenas na organização de demonstração interna.'],
                $audience === 'pilot' => [FeatureState::Pilot, 'Disponível apenas às contas escolhidas.'],
                default => [
                    $feature['experimental'] ? FeatureState::Experimental : FeatureState::Available,
                    $this->availableSentence($plans, $gates),
                ],
            };

            // A frase de quem a pode usar diz mais do que a genérica.
            // As condições próprias vêm antes das dependências: é a delas que explica.
            foreach ($gates as $gate) {
                if ($gate->audience !== null) {
                    $explanation = $gate->sentence;

                    break;
                }
            }
        }

        // O que uma ação em particular exige acompanha a explicação.
        if ($state->isOpenToTeachers()) {
            foreach ($gates as $gate) {
                if ($gate->note) {
                    $explanation .= ' '.$gate->sentence;
                }
            }
        }

        return [
            'state' => $state,
            'explanation' => $explanation,
            'since' => $since,
            'plans' => $plans,
            'gates' => array_map(fn (GateResult $gate): array => ['status' => $gate->status, 'sentence' => $gate->sentence], $gates),
            'incoherences' => $incoherences,
            'published' => $published,
        ];
    }

    /**
     * @param  list<string>|null  $plans
     * @param  list<GateResult>  $gates
     */
    private function availableSentence(?array $plans, array $gates): string
    {
        if ($plans !== null && $plans !== []) {
            $names = array_map(fn (string $key): string => $this->planNames[$key] ?? $key, $plans);

            return count($names) === 1
                ? "Disponível no plano {$names[0]}."
                : 'Disponível nos planos '.implode(', ', array_slice($names, 0, -1)).' e '.end($names).'.';
        }

        return $gates === [] ? 'Na aplicação, sem condições de acesso próprias.' : 'Disponível.';
    }

    /**
     * Se a versão em execução já a inclui; null quando o catálogo não diz a versão.
     *
     * @param  Feature  $feature
     */
    private function published(array $feature): ?bool
    {
        if (! in_array($feature['development'], ['integrated', 'partial'], true)) {
            return false;
        }

        return $feature['version'] === null
            ? null
            : version_compare($feature['version'], (string) config('app.version'), '<=');
    }

    /** @param  Gate  $gate */
    private function evaluate(array $gate): GateResult
    {
        return match ($gate['type']) {
            'switch' => config($gate['config'] ?? '') === true
                ? new GateResult(GateResult::PASS, 'Interruptor do servidor ligado.', switchedOn: true)
                : new GateResult(GateResult::CLOSED, 'Interruptor do servidor desligado.'),
            'value' => filled(config($gate['config'] ?? ''))
                ? new GateResult(GateResult::PASS, 'Configurado no servidor: '.($gate['label'] ?? 'valor').'.')
                : new GateResult(GateResult::CLOSED, 'Por configurar no servidor: '.($gate['label'] ?? 'valor').'.'),
            'days' => (int) config($gate['config'] ?? '') > 0
                ? new GateResult(GateResult::PASS, 'Período configurado.', switchedOn: true)
                : new GateResult(GateResult::CLOSED, 'Sem período configurado (zero dias).'),
            'all_or_list' => $this->allOrList($gate),
            'higher_education_real_data' => $this->higherEducationRealData(),
            'legal_date' => $this->legalDate((string) ($gate['config'] ?? '')),
            'open_until' => $this->openUntil((string) ($gate['config'] ?? '')),
            'higher_education_conditions' => PrivacyVersion::higherEducationConditionsDate() !== null
                ? new GateResult(GateResult::PASS, 'Condições do Ensino Superior publicadas.')
                : new GateResult(GateResult::CLOSED, 'Condições do Ensino Superior ainda não publicadas.'),
            'founder_places' => $this->founder->isOpen()
                ? new GateResult(GateResult::PASS, 'Há lugares e o prazo não terminou.')
                : new GateResult(GateResult::CLOSED, 'Sem lugares disponíveis ou prazo terminado.'),
            'ai_engine' => $this->aiEngine(),
            'ai_feature' => $this->aiFeature((string) ($gate['use_case'] ?? '')),
            'module' => isset($gate['action'])
                ? $this->actionModule((string) ($gate['module'] ?? ''), $gate['action'])
                : $this->module((string) ($gate['module'] ?? '')),
            'experimental_area' => $this->experimentalArea((string) ($gate['area'] ?? '')),
            'off_in_code' => new GateResult(GateResult::BLOCKED, 'Desligada no próprio código: só uma alteração revista a liga.'),
            default => new GateResult(GateResult::UNKNOWN, 'Por confirmar: não há forma automática de verificar.'),
        };
    }

    /** @param  Gate  $gate */
    private function allOrList(array $gate): GateResult
    {
        if (config($gate['config'] ?? '') === true) {
            return new GateResult(GateResult::PASS, 'Aberta a todas as contas.', switchedOn: true);
        }

        $chosen = count((array) config($gate['list'] ?? ''));

        return $chosen > 0
            ? new GateResult(GateResult::PASS, "Aberta apenas a contas escolhidas ({$chosen}).", audience: 'pilot', switchedOn: true)
            : new GateResult(GateResult::CLOSED, 'Fechada: interruptor do servidor desligado e sem contas escolhidas.');
    }

    /**
     * `Conditions::realDataAuthorised` nunca abre os dados reais a um acesso vindo da ativação pelo
     * próprio: mesmo com a chave geral, só contas com acesso atribuído pela plataforma.
     */
    private function higherEducationRealData(): GateResult
    {
        if (config('lapis.higher_education.real_data_enabled') === true) {
            return new GateResult(GateResult::PASS, 'Aberta às contas com acesso atribuído pela plataforma; não às que se ativaram sozinhas.', audience: 'pilot', switchedOn: true);
        }

        $chosen = count((array) config('lapis.higher_education.real_data_organizations'));

        return $chosen > 0
            ? new GateResult(GateResult::PASS, "Aberta apenas a contas escolhidas ({$chosen}), com acesso atribuído pela plataforma.", audience: 'pilot', switchedOn: true)
            : new GateResult(GateResult::CLOSED, 'Fechada: interruptor do servidor desligado e sem contas escolhidas.');
    }

    private function date(string $key): ?CarbonImmutable
    {
        $value = config($key);

        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10), self::TIMEZONE);
    }

    private function legalDate(string $key): GateResult
    {
        $date = $this->date($key);

        return match (true) {
            $date === null => new GateResult(GateResult::CLOSED, 'Textos legais sem data de entrada em vigor.'),
            $date->isAfter(CarbonImmutable::now(self::TIMEZONE)) => new GateResult(GateResult::SCHEDULED, 'Textos legais em vigor a partir de '.$date->format('d/m/Y').'.', $date),
            default => new GateResult(GateResult::PASS, 'Textos legais em vigor desde '.$date->format('d/m/Y').'.'),
        };
    }

    private function openUntil(string $key): GateResult
    {
        $date = $this->date($key);

        return match (true) {
            $date === null => new GateResult(GateResult::CLOSED, 'Sem data de fim definida, por isso fechada.'),
            $date->endOfDay()->isPast() => new GateResult(GateResult::CLOSED, 'Terminou a '.$date->format('d/m/Y').'.'),
            default => new GateResult(GateResult::PASS, 'Aberta até '.$date->format('d/m/Y').'.'),
        };
    }

    private function aiEngine(): GateResult
    {
        // «Pronta a servir» já exige um fornecedor aprovado, identificado nos textos em vigor e com credencial.
        $this->aiEngineReady ??= $this->aiCommunication->readyToServe();

        if (! $this->aiEngineReady) {
            return new GateResult(GateResult::CLOSED, 'A IA da plataforma está desligada ou sem fornecedor aprovado e credencial.');
        }

        // Sem orçamento mensal, o razão do orçamento recusa os pedidos das contas normais.
        return ($this->aiBudget->monthlyMicros() ?? 0) > 0
            ? new GateResult(GateResult::PASS, 'IA da plataforma ativa, com fornecedor, credencial e orçamento definidos.')
            : new GateResult(GateResult::CLOSED, 'A IA da plataforma não tem orçamento mensal definido.');
    }

    private function aiFeature(string $value): GateResult
    {
        $useCase = AiUseCase::tryFrom($value);

        if ($useCase === null) {
            return new GateResult(GateResult::UNKNOWN, 'Por confirmar: o código não conhece esta função de IA.');
        }

        if ($useCase->exclusion() !== null) {
            return new GateResult(GateResult::BLOCKED, (string) $useCase->exclusionSentence());
        }

        $this->switchedOnUseCases ??= $this->aiSwitches->switchedOn();

        if (! in_array($useCase, $this->switchedOnUseCases, true)) {
            return new GateResult(GateResult::CLOSED, 'Função de IA desligada no Backoffice.');
        }

        return new GateResult(
            GateResult::PASS,
            $useCase->isInternalDemoOnly() ? 'Ligada, mas responde apenas na organização de demonstração interna.' : 'Função de IA ligada no Backoffice.',
            audience: $useCase->isInternalDemoOnly() ? 'demo' : null,
            switchedOn: true,
        );
    }

    private function module(string $key): GateResult
    {
        $this->loadPlans();
        $this->loadGrants();

        $plans = $this->planModules[$key] ?? [];

        if ($plans !== []) {
            $names = implode(', ', array_map(fn (string $plan): string => $this->planNames[$plan] ?? $plan, $plans));

            return new GateResult(GateResult::PASS, "Incluída nos planos: {$names}.", plans: $plans);
        }

        $accounts = $this->grantedAccounts[$key] ?? 0;

        if ($key === 'higher_education' && ($selfService = $this->higherEducationSelfService($accounts)) !== null) {
            return $selfService;
        }

        return $accounts > 0
            ? new GateResult(GateResult::PASS, "Fora dos planos: só em contas com concessão ({$accounts}).", audience: 'pilot', plans: [])
            : new GateResult(GateResult::CLOSED, 'Fora dos planos e sem nenhuma conta com concessão.', plans: []);
    }

    /**
     * O Ensino Superior está fora dos planos mas também se ativa pelo próprio professor; as duas
     * condições são as da aplicação (`SelfService`, `ExperimentalPeriod`). Null: não há essa via.
     */
    private function higherEducationSelfService(int $accounts): ?GateResult
    {
        $until = ExperimentalPeriod::endsAt(self::TIMEZONE);

        if ($until === null || ! SelfService::switchedOn()) {
            return null;
        }

        if (SelfService::enabled()) {
            $date = $until->setTimezone(self::TIMEZONE)->format('d/m/Y');

            return new GateResult(GateResult::PASS, "Fora dos planos: ativação pelo próprio professor em contas pessoais até {$date}.", plans: []);
        }

        $from = $this->date('lapis.legal.higher_education_effective_from');

        return $accounts === 0 && $from !== null && $from->isFuture()
            ? new GateResult(GateResult::SCHEDULED, 'Ativação pelo próprio professor a partir de '.$from->format('d/m/Y').'.', $from, plans: [])
            : null;
    }

    /**
     * Um módulo que só uma AÇÃO da funcionalidade exige (convidar, enviar): não a fecha, mas
     * diz-se, para «disponível em todos os planos» não prometer mais do que a aplicação dá.
     */
    private function actionModule(string $key, string $action): GateResult
    {
        $this->loadPlans();

        $names = array_map(fn (string $plan): string => $this->planNames[$plan] ?? $plan, $this->planModules[$key] ?? []);

        return new GateResult(
            GateResult::PASS,
            $names === [] ? "{$action} não está em nenhum plano." : "{$action} exige o plano ".implode(' ou ', $names).'.',
            note: true,
        );
    }

    private function experimentalArea(string $key): GateResult
    {
        $area = ExperimentalAreas::find($key);

        if ($area === null) {
            return new GateResult(GateResult::UNKNOWN, 'Por confirmar: área experimental desconhecida.');
        }

        if (! $area->isOpen(self::TIMEZONE)) {
            $why = match (true) {
                $area->activation() === ExperimentalArea::OFF => 'Área experimental desligada no servidor.',
                $area->endsAt(self::TIMEZONE) === null => 'Área experimental sem data de fim em vigor.',
                default => 'Área experimental à espera dos textos legais.',
            };

            // Fechada a adesões não é o mesmo que ninguém a ter: as concessões continuam a valer.
            $this->loadGrants();
            $accounts = $this->grantedAccounts[$area->moduleKey()] ?? 0;

            return $accounts > 0
                ? new GateResult(GateResult::PASS, "Sem novas adesões; em uso nas contas com concessão ({$accounts}).", audience: 'pilot')
                : new GateResult(GateResult::CLOSED, $why);
        }

        $how = $area->activation() === ExperimentalArea::SELF_SERVICE ? 'ativação pelo próprio professor' : 'pedido de acesso';

        $sentence = 'Aberta por '.$how.' até '.$area->endsAt(self::TIMEZONE)?->setTimezone(self::TIMEZONE)->format('d/m/Y').'.';

        // Por pedido, cada conta precisa de aprovação: não está aberta a todos.
        return $area->activation() === ExperimentalArea::SELF_SERVICE
            ? new GateResult(GateResult::PASS, $sentence, switchedOn: true)
            : new GateResult(GateResult::PASS, $sentence.' Cada conta precisa de aprovação.', audience: 'pilot', switchedOn: true);
    }

    private function loadPlans(): void
    {
        if ($this->planModules !== null) {
            return;
        }

        $this->planModules = [];

        foreach (Plan::query()->with('currentVersion.modules')->orderBy('sort_order')->get() as $plan) {
            $this->planNames[$plan->key] = $plan->name;

            foreach ($plan->currentVersionOrNull()->modules ?? [] as $module) {
                /** @var Module $module */
                $this->planModules[$module->key][] = $plan->key;
            }
        }
    }

    /**
     * Só CONTAGENS de contas: a área de gestão não mostra quem são. Consulta agregada sobre as
     * tabelas, de todas as organizações, porque é uma leitura da plataforma.
     */
    private function loadGrants(): void
    {
        if ($this->grantedAccounts !== null) {
            return;
        }

        $now = now();

        $grants = DB::table('capability_grants')
            ->join('capability_grant_module', 'capability_grant_module.capability_grant_id', '=', 'capability_grants.id')
            ->join('modules', 'modules.id', '=', 'capability_grant_module.module_id')
            ->whereNull('capability_grants.revoked_at')
            ->where('capability_grants.starts_at', '<=', $now)
            ->where('capability_grants.expires_at', '>', $now)
            ->select('modules.key as module', 'capability_grants.organization_id');

        $overrides = DB::table('organization_module_overrides')
            ->join('modules', 'modules.id', '=', 'organization_module_overrides.module_id')
            ->where('organization_module_overrides.enabled', true)
            ->where(fn ($query) => $query->whereNull('organization_module_overrides.starts_at')->orWhere('organization_module_overrides.starts_at', '<=', $now))
            ->where(fn ($query) => $query->whereNull('organization_module_overrides.ends_at')->orWhere('organization_module_overrides.ends_at', '>', $now))
            ->select('modules.key as module', 'organization_module_overrides.organization_id');

        $this->grantedAccounts = $grants->union($overrides)->get()
            ->groupBy('module')
            ->map(fn ($rows): int => $rows->pluck('organization_id')->unique()->count())
            ->all();
    }
}
