<?php

namespace App\Support\FeatureCatalog;

use App\Actions\Support\ExportIssueToGithub;
use App\Http\Middleware\RequireDemoClass;
use App\Models\Module;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Services\Ai\AiExternalCommunication;
use App\Services\Ai\Budget\AiBudgetLedger;
use App\Services\Ai\Budget\AiBudgetSettings;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiPilot;
use App\Services\Ai\Gateway\AiQuota;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Personal\PersonalAi;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Commercial\FounderAvailability;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\HigherEducation\ExperimentalPeriod;
use App\Support\HigherEducation\RestrictedConclusion;
use App\Support\HigherEducation\SelfService;
use App\Support\Legal\PrivacyVersion;
use App\Support\PilotSandbox\PilotSandbox;
use App\Support\Sharing\MaterialSharing;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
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

    /**
     * A variável do servidor que alimenta cada chave de configuração: é o que o administrador vai
     * corrigir. Só o NOME; o valor nunca se mostra.
     */
    public const VARIABLES = [
        'lapis.classroom.enabled' => 'CLASSROOM_ENABLED',
        'lapis.classroom.pilot_user_ids' => 'LAPIS_CLASSROOM_PILOT_USER_IDS',
        'lapis.records_phase_one_enabled' => 'LAPIS_RECORDS_PHASE_ONE_ENABLED',
        'lapis.lesson_not_held_enabled' => 'LAPIS_LESSON_NOT_HELD_ENABLED',
        'lapis.strike_adhesion_recording' => 'LAPIS_STRIKE_ADHESION_RECORDING',
        'lapis.character.enabled' => 'LAPIS_CHARACTER_ENABLED',
        'lapis.demo_class_enabled' => 'LAPIS_DEMO_CLASS_ENABLED',
        'lapis.personal_collaboration_enabled' => 'LAPIS_PERSONAL_COLLABORATION_ENABLED',
        'lapis.material_sharing_enabled' => 'LAPIS_MATERIAL_SHARING_ENABLED',
        'lapis.higher_education.self_service_enabled' => 'LAPIS_HIGHER_EDUCATION_SELF_SERVICE_ENABLED',
        'lapis.higher_education.experimental_until' => 'LAPIS_HIGHER_EDUCATION_EXPERIMENTAL_UNTIL',
        'lapis.higher_education.conclusion_days' => 'LAPIS_HIGHER_EDUCATION_CONCLUSION_DAYS',
        'lapis.higher_education.real_data_enabled' => 'LAPIS_HIGHER_EDUCATION_REAL_DATA_ENABLED',
        'lapis.higher_education.real_data_organizations' => 'LAPIS_HIGHER_EDUCATION_REAL_DATA_ORGANIZATIONS',
        'lapis.higher_education.grid_comments' => 'LAPIS_HIGHER_EDUCATION_GRID_COMMENTS',
        'lapis.ai.personal.enabled' => 'LAPIS_AI_PERSONAL_CONNECTIONS_ENABLED',
        'lapis.ai.personal.providers.openrouter.enabled' => 'LAPIS_AI_PERSONAL_OPENROUTER_ENABLED',
        'lapis.ai.pool.organization_monthly' => 'LAPIS_AI_POOL_ORGANIZATION_MONTHLY',
        'lapis.ai.pool.user_monthly' => 'LAPIS_AI_POOL_USER_MONTHLY',
        'lapis.legal.personal_collaboration_effective_from' => 'LAPIS_LEGAL_PERSONAL_COLLABORATION_DATE',
        'lapis.legal.colleague_search_effective_from' => 'LAPIS_LEGAL_COLLEAGUE_SEARCH_DATE',
        'lapis.legal.material_sharing_effective_from' => 'LAPIS_LEGAL_MATERIAL_SHARING_DATE',
        'lapis.legal.higher_education_effective_from' => 'LAPIS_LEGAL_HIGHER_EDUCATION_DATE',
        'lapis.legal.material_sharing_invitations_effective_from' => 'LAPIS_LEGAL_MATERIAL_SHARING_INVITATIONS_DATE',
        'lapis.ai.pilot.enabled' => 'LAPIS_AI_PILOT_ENABLED',
        'lapis.ai.pilot.user_ids' => 'LAPIS_AI_PILOT_USER_IDS',
        'lapis.ai.pilot.organization_ids' => 'LAPIS_AI_PILOT_ORGANIZATION_IDS',
        'lapis.ai.pilot.real_data' => 'LAPIS_AI_PILOT_REAL_DATA',
        'lapis.legal.higher_education_conditions_published_on' => 'LAPIS_LEGAL_HIGHER_EDUCATION_CONDITIONS_DATE',
        'lapis.legal.special_education_effective_from' => 'LAPIS_LEGAL_SPECIAL_EDUCATION_DATE',
        'lapis.experimental_areas.accompaniment.activation' => 'LAPIS_EXPERIMENTAL_ACCOMPANIMENT_ACTIVATION',
        'lapis.experimental_areas.accompaniment.until' => 'LAPIS_EXPERIMENTAL_ACCOMPANIMENT_UNTIL',
        'lapis.support.github.token' => 'LAPIS_SUPPORT_GITHUB_TOKEN',
        'lapis.support.github.repository' => 'LAPIS_SUPPORT_GITHUB_REPOSITORY',
        'billing.bank_transfer.enabled' => 'BILLING_BANK_TRANSFER_ENABLED',
        'billing.bank_transfer.iban' => 'BILLING_BANK_IBAN',
    ];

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

    private ?GateResult $aiEngineResult = null;

    /** @var array<string, PlanVersion|null> chave do plano => versão em venda */
    private array $planVersions = [];

    public function __construct(
        private readonly FeatureCatalog $catalog,
        private readonly AiFeatureSwitches $aiSwitches,
        private readonly AiExternalCommunication $aiCommunication,
        private readonly AiBudgetSettings $aiBudget,
        private readonly AiBudgetLedger $aiLedger,
        private readonly AiQuota $aiQuota,
        private readonly AiPilot $aiPilot,
        private readonly FounderAvailability $founder,
        private readonly PersonalAi $personalAi,
        private readonly ExportIssueToGithub $githubExport,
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
            'switch' => $this->switchedOn((string) ($gate['config'] ?? ''))
                ? new GateResult(GateResult::PASS, 'Interruptor do servidor ligado.', switchedOn: true)
                : new GateResult(GateResult::CLOSED, 'Interruptor do servidor desligado ('.$this->variables((string) ($gate['config'] ?? '')).').'),
            'value' => filled(config($gate['config'] ?? ''))
                ? new GateResult(GateResult::PASS, 'Configurado no servidor: '.($gate['label'] ?? 'valor').'.')
                : new GateResult(GateResult::CLOSED, 'Por configurar no servidor: '.($gate['label'] ?? 'valor').' ('.$this->variables((string) ($gate['config'] ?? '')).').'),
            'conclusion_days' => RestrictedConclusion::days() > 0
                ? new GateResult(GateResult::PASS, 'Período configurado.', switchedOn: true)
                : new GateResult(GateResult::CLOSED, 'Sem período configurado, zero dias ('.$this->variables('lapis.higher_education.conclusion_days').').'),
            'all_or_list' => $this->allOrList($gate),
            'higher_education_real_data' => $this->higherEducationRealData(),
            'legal_date' => $this->legalDate((string) ($gate['config'] ?? '')),
            'higher_education_period' => $this->higherEducationPeriod(),
            'github_export' => $this->githubExport->isConfigured()
                ? new GateResult(GateResult::PASS, 'Exportação para o rastreador configurada no servidor.')
                : new GateResult(GateResult::CLOSED, 'Exportação para o rastreador por configurar no servidor ('.$this->variables('lapis.support.github.token', 'lapis.support.github.repository').').'),
            'higher_education_conditions' => $this->higherEducationConditions(),
            'founder_places' => $this->founderPlaces(),
            'pilot_sandboxes' => $this->pilotSandboxes(),
            'ai_pool' => $this->aiPool(),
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
        if ($this->switchedOn((string) ($gate['config'] ?? ''))) {
            return new GateResult(GateResult::PASS, 'Aberta a todas as contas.', switchedOn: true);
        }

        $chosen = count((array) config($gate['list'] ?? ''));

        return $chosen > 0
            ? new GateResult(GateResult::PASS, "Aberta apenas a contas escolhidas ({$chosen}).", audience: 'pilot', switchedOn: true)
            : new GateResult(GateResult::CLOSED, 'Fechada: interruptor do servidor desligado e sem contas escolhidas ('.$this->variables((string) ($gate['config'] ?? ''), (string) ($gate['list'] ?? '')).').');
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
            : new GateResult(GateResult::CLOSED, 'Fechada: interruptor do servidor desligado e sem contas escolhidas ('.$this->variables('lapis.higher_education.real_data_enabled', 'lapis.higher_education.real_data_organizations').').');
    }

    private function variables(string ...$keys): string
    {
        return implode(', ', array_map(fn (string $key): string => self::VARIABLES[$key] ?? $key, $keys));
    }

    /**
     * O interruptor, lido pela função da aplicação quando há uma; senão, como a aplicação o lê: um
     * booleano de configuração. A partilha de materiais lê só a sua chave: a exigência da
     * colaboração entre contas é uma dependência do catálogo, para se ver quando está ligada sem ela.
     */
    private function switchedOn(string $key): bool
    {
        return match ($key) {
            'lapis.demo_class_enabled' => RequireDemoClass::enabled(),
            'lapis.personal_collaboration_enabled' => PersonalCollaboration::enabled(),
            'lapis.higher_education.self_service_enabled' => SelfService::switchedOn(),
            'lapis.ai.personal.enabled' => $this->personalAi->enabled(),
            'lapis.ai.personal.providers.openrouter.enabled' => $this->personalAi->providerEnabled('openrouter'),
            default => (bool) config($key),
        };
    }

    /**
     * Uma data escrita na configuração que a aplicação não aceita. É a mesma leitura estrita da
     * aplicação (`PrivacyVersion::dayStart`): para ela, é como se não houvesse data.
     */
    private function invalidDate(string $key): bool
    {
        $value = config($key);

        return filled($value) && (! is_string($value) || PrivacyVersion::dayStart($value) === null);
    }

    /** As datas legais: quem diz se já vigoram é a aplicação; aqui só se escolhe a frase. */
    private function legalDate(string $key): GateResult
    {
        $inForce = match ($key) {
            'lapis.legal.personal_collaboration_effective_from' => fn (): bool => PrivacyVersion::describesPersonalCollaboration(),
            'lapis.legal.colleague_search_effective_from' => fn (): bool => PrivacyVersion::describesColleagueSearch(),
            'lapis.legal.material_sharing_effective_from' => fn (): bool => MaterialSharing::legalInForce(),
            'lapis.legal.higher_education_effective_from' => fn (): bool => PrivacyVersion::describesHigherEducation(),
            'lapis.legal.material_sharing_invitations_effective_from' => fn (): bool => PrivacyVersion::describesMaterialSharingInvitations(),
            default => null,
        };

        if ($inForce === null) {
            return new GateResult(GateResult::UNKNOWN, 'Por confirmar: data legal sem verificação automática.');
        }

        if ($this->invalidDate($key)) {
            return new GateResult(GateResult::CLOSED, 'Desligada (data inválida): a data de entrada em vigor dos textos está mal escrita no servidor ('.$this->variables($key).').');
        }

        $value = config($key);
        $date = is_string($value) ? PrivacyVersion::dayStart($value) : null;

        // A pesquisa de colegas só abre com a colaboração, e os convites com a partilha: a abertura
        // é a mais tardia das duas datas.
        $opens = $date;
        $waitsForever = false;
        $requires = match ($key) {
            'lapis.legal.colleague_search_effective_from' => 'lapis.legal.personal_collaboration_effective_from',
            'lapis.legal.material_sharing_invitations_effective_from' => 'lapis.legal.material_sharing_effective_from',
            default => null,
        };

        if ($date !== null && $requires !== null) {
            $required = config($requires);
            $requiredDate = is_string($required) ? PrivacyVersion::dayStart($required) : null;
            $waitsForever = $requiredDate === null;
            $opens = $requiredDate !== null && $requiredDate->isAfter($date) ? $requiredDate : $date;
        }

        return match (true) {
            $date === null => new GateResult(GateResult::CLOSED, 'Textos legais sem data de entrada em vigor ('.$this->variables($key).').'),
            $inForce() => new GateResult(GateResult::PASS, 'Textos legais em vigor desde '.$date->format('d/m/Y').'.'),
            ! $waitsForever && $opens->isFuture() => new GateResult(GateResult::SCHEDULED, 'Textos legais em vigor a partir de '.$opens->format('d/m/Y').'.', $opens),
            default => new GateResult(GateResult::CLOSED, 'Textos legais ainda não em vigor.'),
        };
    }

    private function higherEducationPeriod(): GateResult
    {
        $key = 'lapis.higher_education.experimental_until';
        $until = ExperimentalPeriod::endsAt(self::TIMEZONE);

        if ($until !== null) {
            return new GateResult(GateResult::PASS, 'Aberta até '.$until->setTimezone(self::TIMEZONE)->format('d/m/Y').'.');
        }

        return new GateResult(GateResult::CLOSED, match (true) {
            $this->invalidDate($key) => 'Desligada (data inválida): a data de fim está mal escrita no servidor ('.$this->variables($key).').',
            blank(config($key)) => 'Sem data de fim definida, por isso fechada ('.$this->variables($key).').',
            default => 'A experimentação terminou.',
        });
    }

    private function higherEducationConditions(): GateResult
    {
        if (PrivacyVersion::higherEducationConditionsDate() !== null) {
            return new GateResult(GateResult::PASS, 'Condições do Ensino Superior publicadas.');
        }

        // A aplicação aceita a data das condições ou, na falta dela, a dos textos gerais: diz-se qual falha.
        $published = 'lapis.legal.higher_education_conditions_published_on';
        $general = 'lapis.legal.higher_education_effective_from';
        $invalid = array_values(array_filter([$published, $general], fn (string $key): bool => $this->invalidDate($key)));

        $upcoming = array_filter(array_map(
            function (string $key): ?CarbonImmutable {
                $value = config($key);
                $date = is_string($value) ? PrivacyVersion::dayStart($value) : null;

                return $date?->isFuture() ? $date : null;
            },
            [$published, $general],
        ));

        if ($upcoming !== []) {
            $from = min($upcoming);

            return new GateResult(GateResult::SCHEDULED, 'Condições do Ensino Superior publicadas a partir de '.$from->format('d/m/Y').'.', $from);
        }

        return new GateResult(GateResult::CLOSED, match (true) {
            $invalid !== [] => 'Desligada (data inválida): data mal escrita no servidor ('.$this->variables(...$invalid).').',
            blank(config($published)) && blank(config($general)) => 'Condições do Ensino Superior sem data de publicação ('.$this->variables($published).').',
            default => 'Os textos do Ensino Superior não estão disponíveis nesta instalação.',
        });
    }

    /**
     * O plafond que a aplicação aplicaria (`AiQuota`): por janela, o do plano primeiro e depois o do
     * servidor. Zero recusa tudo; só o limite por pessoa deixa passar; sem nenhum, não há plafond.
     */
    private function aiPool(): GateResult
    {
        $this->loadPlans();

        $versions = array_intersect_key($this->planVersions, array_flip($this->planModules['ai_institutional_pool'] ?? []));
        $version = $versions === [] ? null : array_values($versions)[0];
        $organization = $this->aiQuota->poolLimitForPlan($version, 'organization_monthly');
        $user = $this->aiQuota->poolLimitForPlan($version, 'user_monthly');
        $scope = ' Valor da versão do plano em venda; versões antigas ou concessões podem diferir.';

        return match (true) {
            $organization === 0 || $user === 0 => new GateResult(GateResult::CLOSED, 'Desligada (plafond a zero).'.$scope),
            $organization !== null => new GateResult(GateResult::PASS, 'Plafond mensal da instituição definido.'.$scope),
            $user !== null => new GateResult(GateResult::PASS, 'Aplica-se o limite mensal por pessoa; não há plafond conjunto da instituição.'.$scope, note: true),
            default => new GateResult(GateResult::CLOSED, 'Sem plafond no plano nem no servidor ('.$this->variables('lapis.ai.pool.organization_monthly', 'lapis.ai.pool.user_monthly').').'.$scope),
        };
    }

    private function pilotSandboxes(): GateResult
    {
        $active = PilotSandbox::activeCount();

        return $active > 0
            ? new GateResult(GateResult::PASS, 'Organizações de ensaio ativas: '.$active.'.', audience: 'pilot')
            : new GateResult(GateResult::CLOSED, 'Nenhuma organização de ensaio ativa.');
    }

    private function founderPlaces(): GateResult
    {
        try {
            $open = $this->founder->isOpen();
        } catch (InvalidFormatException) {
            return new GateResult(GateResult::CLOSED, 'Desligada (data inválida): o prazo está mal escrito em config/billing.php.');
        }

        return $open
            ? new GateResult(GateResult::PASS, 'Há lugares e o prazo não terminou.')
            : new GateResult(GateResult::CLOSED, 'Sem lugares disponíveis ou prazo terminado.');
    }

    private function aiEngine(): GateResult
    {
        return $this->aiEngineResult ??= $this->evaluateAiEngine();
    }

    private function evaluateAiEngine(): GateResult
    {
        // «Pronta a servir» já exige um fornecedor aprovado, identificado nos textos em vigor e com credencial.
        if (! $this->aiCommunication->readyToServe()) {
            return new GateResult(GateResult::CLOSED, 'A IA da plataforma está desligada ou sem fornecedor aprovado e credencial.');
        }

        // Um orçamento a zero é uma escolha; por definir ou mal escrito é uma falha. Recusam ambos.
        if ($this->aiBudget->monthlyMicros() === 0) {
            return new GateResult(GateResult::CLOSED, 'Orçamento mensal de IA a zero (LAPIS_AI_MONTHLY_BUDGET_CENTS): os pedidos das contas normais são recusados.');
        }

        // Sem qualquer destes, o razão do orçamento recusa os pedidos das contas normais.
        $missing = array_keys(array_filter([
            'orçamento mensal (LAPIS_AI_MONTHLY_BUDGET_CENTS)' => $this->aiBudget->monthlyMicros() === null,
            'câmbio (LAPIS_AI_BUDGET_USD_TO_EUR)' => $this->aiBudget->usdToEur() === null,
            'sobretaxa (LAPIS_AI_BUDGET_SURCHARGE_PERCENT)' => $this->aiBudget->surchargePercent() === null,
        ]));

        if ($missing !== []) {
            return new GateResult(GateResult::CLOSED, 'IA da plataforma sem condições de orçamento: por definir ou mal escrito no servidor, '.implode(', ', $missing).'.');
        }

        if (! $this->aiCommunication->modelIsPriced($this->aiLedger)) {
            return new GateResult(GateResult::CLOSED, 'O modelo de IA em uso não tem preço na tabela de preços: os pedidos são recusados.');
        }

        return new GateResult(GateResult::PASS, 'IA da plataforma ativa, com fornecedor, credencial, orçamento e preço do modelo.');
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

        return $useCase->isInternalDemoOnly()
            ? $this->demoOnlyFeature()
            : new GateResult(GateResult::PASS, 'Função de IA ligada no Backoffice.', switchedOn: true);
    }

    /**
     * Uma função ainda só de demonstração responde também a quem o piloto admite: a regra é a do
     * `AiPilot`, e daqui sai só a contagem.
     */
    private function demoOnlyFeature(): GateResult
    {
        if (config('lapis.ai.pilot.enabled') !== true) {
            return new GateResult(GateResult::PASS, 'Só na organização de demonstração interna; o piloto está desligado ('.$this->variables('lapis.ai.pilot.enabled').').', audience: 'demo', switchedOn: true);
        }

        $realData = config('lapis.ai.pilot.real_data') === true;
        $data = $realData
            ? ' ATENÇÃO: dados reais autorizados ('.$this->variables('lapis.ai.pilot.real_data').'), só nas turmas que cada pessoa leciona; na organização de ensaio, só fictícios.'
            : ' Só turmas com alunos fictícios.';
        $accounts = $this->aiPilot->admittedAccounts();

        return $accounts > 0
            ? new GateResult(GateResult::PASS, 'Piloto: '.$accounts.($accounts === 1 ? ' conta.' : ' contas.').$data, audience: 'pilot', switchedOn: true)
            : new GateResult(GateResult::PASS, 'Piloto ligado, mas nenhuma conta reúne as condições ('.$this->variables('lapis.ai.pilot.user_ids', 'lapis.ai.pilot.organization_ids').'): só na demonstração.'.($realData ? $data : ''), audience: 'demo', switchedOn: true);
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

        $from = PrivacyVersion::higherEducationDate();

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

        $badLegalDate = $key === ExperimentalAreas::ACCOMPANIMENT && $this->invalidDate('lapis.legal.special_education_effective_from');

        if (! $area->isOpen(self::TIMEZONE)) {
            $until = config("lapis.experimental_areas.{$area->key()}.until");

            $why = match (true) {
                filled($until) && $area->configuredEnd(self::TIMEZONE) === null => 'Desligada (data inválida): a data de fim está mal escrita no servidor ('.$this->variables("lapis.experimental_areas.{$area->key()}.until").').',
                $badLegalDate => 'Desligada (data inválida): a data de entrada em vigor dos textos da área está mal escrita no servidor ('.$this->variables('lapis.legal.special_education_effective_from').').',
                $area->activation() === ExperimentalArea::OFF => 'Área experimental desligada no servidor ('.$this->variables("lapis.experimental_areas.{$area->key()}.activation").').',
                $area->endsAt(self::TIMEZONE) === null => 'Área experimental sem data de fim em vigor ('.$this->variables("lapis.experimental_areas.{$area->key()}.until").').',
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

            $this->planVersions[$plan->key] = $plan->currentVersionOrNull();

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
