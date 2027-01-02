<?php

namespace App\Support\FeatureCatalog;

use App\Models\FeatureFollowup;
use App\Support\Help\HelpCenter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Junta o catálogo, o estado calculado e o acompanhamento manual em linhas para a listagem, a
 * ficha, os indicadores e o CSV — para que os quatro nunca digam coisas diferentes.
 *
 * @phpstan-import-type Feature from FeatureCatalog
 *
 * @phpstan-type Followup array{
 *     decision_state: string, reason_category: string|null, reason: string|null, owner_label: string|null,
 *     priority: string|null, next_step: string|null, review_on: string|null, notes: string|null,
 *     updated_at: string|null, updated_by: string|null
 * }
 * @phpstan-type Row array{
 *     id: string, name: string, area: string, description: string, development: string, development_label: string,
 *     version: string|null, state: string, state_label: string, explanation: string, plans: list<string>|null,
 *     experimental: bool, incoherences: list<string>, followup: Followup|null, stale: bool, overdue: bool,
 *     unavailable: bool, private: bool
 * }
 */
class FeatureOverview
{
    /** Dias sem acompanhamento a partir dos quais uma funcionalidade indisponível se assinala. */
    public const STALE_AFTER_DAYS = 30;

    /** Os indicadores, pela ordem em que se mostram; a chave é também o filtro `view`. */
    public const VIEWS = [
        'total' => 'Funcionalidades no catálogo',
        'available' => 'Disponíveis',
        'in_development' => 'Em desenvolvimento ou incompletas',
        'off' => 'Publicadas, mas desligadas',
        'experimental' => 'Experimentais',
        'pilot' => 'Em contas piloto',
        'scheduled' => 'Agendadas',
        'suspended' => 'Suspensas ou abandonadas',
        'awaiting' => 'A aguardar a minha decisão',
        'stale' => 'Sem acompanhamento há 30 dias ou nunca',
        'incoherent' => 'Com incoerências',
        'unavailable' => 'Implementadas, mas indisponíveis',
    ];

    public const SORTS = ['name' => 'Nome', 'area' => 'Área', 'state' => 'Estado', 'version' => 'Versão', 'priority' => 'Prioridade', 'review' => 'Reapreciação'];

    /** @var list<Row>|null */
    private ?array $rows = null;

    public function __construct(
        private readonly FeatureCatalog $catalog,
        private readonly FeatureStatusResolver $resolver,
        private readonly HelpCenter $helpCenter,
    ) {}

    /** @return list<Row> pela ordem do catálogo */
    public function rows(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }

        $followups = FeatureFollowup::query()->with('updater:id,name')->get()->keyBy('feature_id');

        $rows = array_values(array_map(
            fn (array $feature): array => $this->row($feature, $followups->get($feature['id'])),
            $this->catalog->all(),
        ));

        // O que só existe no acompanhamento (fora do repositório): não está na aplicação.
        foreach ($followups as $followup) {
            if ($followup->name !== null && $this->catalog->find($followup->feature_id) === null) {
                $rows[] = $this->privateRow($followup);
            }
        }

        return $this->rows = $rows;
    }

    /** @return Row */
    private function privateRow(FeatureFollowup $followup): array
    {
        $development = array_key_exists((string) $followup->development, FeatureCatalog::DEVELOPMENT) ? (string) $followup->development : 'study';
        $label = FeatureCatalog::DEVELOPMENT[$development];

        return $this->compose([
            'id' => $followup->feature_id,
            'name' => (string) $followup->name,
            'area' => $followup->area ?? 'Sem área',
            'description' => (string) $followup->description,
            'development' => $development,
            'version' => null,
            'experimental' => false,
        ], FeatureState::NotPublished, $label.'. Não está na aplicação.', null, [], $followup, private: true);
    }

    /**
     * @param  Feature  $feature
     * @return Row
     */
    private function row(array $feature, ?FeatureFollowup $followup): array
    {
        $status = $this->resolver->statusOf($feature['id']);

        return $this->compose($feature, $status['state'], $status['explanation'], $status['plans'], $status['incoherences'], $followup, private: false);
    }

    /**
     * @param  array{id: string, name: string, area: string, description: string, development: string, version: string|null, experimental: bool}  $feature
     * @param  list<string>|null  $plans
     * @param  list<string>  $incoherences
     * @return Row
     */
    private function compose(array $feature, FeatureState $state, string $explanation, ?array $plans, array $incoherences, ?FeatureFollowup $followup, bool $private): array
    {
        $today = CarbonImmutable::now('Europe/Lisbon')->toDateString();
        $decision = $followup->decision_state ?? 'none';
        $reviewOn = $followup?->review_on?->toDateString();
        $closedByDecision = in_array($decision, ['suspended', 'abandoned'], true);

        if ($closedByDecision && $state->isOpenToTeachers()) {
            $incoherences[] = 'Está registada como suspensa ou abandonada, mas está disponível.';
        }

        $integrated = in_array($feature['development'], ['integrated', 'partial'], true);
        $needsFollowUp = ! $state->isOpenToTeachers() && $state !== FeatureState::PlatformOnly;
        // Uma suspensão justificada, ainda dentro do prazo, não é esquecimento.
        $justified = $closedByDecision && ($reviewOn === null || $reviewOn >= $today);

        return [
            'id' => $feature['id'],
            'name' => $feature['name'],
            'area' => $feature['area'],
            'description' => $feature['description'],
            'development' => $feature['development'],
            'development_label' => FeatureCatalog::DEVELOPMENT[$feature['development']],
            'version' => $feature['version'],
            'state' => $state->value,
            'state_label' => $state->label(),
            'explanation' => $explanation,
            'plans' => $plans,
            'experimental' => $feature['experimental'],
            'incoherences' => $incoherences,
            'followup' => $followup === null ? null : [
                'decision_state' => $followup->decision_state,
                'reason_category' => $followup->reason_category,
                'reason' => $followup->reason,
                'owner_label' => $followup->owner_label,
                'priority' => $followup->priority,
                'next_step' => $followup->next_step,
                'review_on' => $reviewOn,
                'notes' => $followup->notes,
                'updated_at' => $followup->updated_at->toIso8601String(),
                'updated_by' => $followup->updater?->name,
            ],
            'stale' => $needsFollowUp && ! $justified
                && ($followup === null || $followup->updated_at->lt(now()->subDays(self::STALE_AFTER_DAYS))),
            'overdue' => $reviewOn !== null && $reviewOn < $today,
            'unavailable' => $integrated && in_array($state, [FeatureState::Off, FeatureState::Blocked, FeatureState::Scheduled, FeatureState::DemoOnly, FeatureState::Pilot], true),
            'private' => $private,
        ];
    }

    /** @param  Row  $row */
    private function inView(array $row, string $view): bool
    {
        $decision = $row['followup']['decision_state'] ?? 'none';

        return match ($view) {
            'available' => FeatureState::from($row['state'])->isOpenToTeachers(),
            'in_development' => $row['development'] !== 'integrated',
            'off' => in_array($row['state'], [FeatureState::Off->value, FeatureState::Blocked->value], true),
            'experimental' => $row['experimental'],
            'pilot' => $row['state'] === FeatureState::Pilot->value,
            'scheduled' => $row['state'] === FeatureState::Scheduled->value,
            'suspended' => in_array($decision, ['suspended', 'abandoned'], true),
            'awaiting' => $decision === 'awaiting_decision',
            'stale' => $row['stale'],
            'incoherent' => $row['incoherences'] !== [],
            'unavailable' => $row['unavailable'],
            default => true,
        };
    }

    /** @return list<array{key: string, label: string, count: int}> */
    public function indicators(): array
    {
        $indicators = [];

        foreach (self::VIEWS as $key => $label) {
            $indicators[] = ['key' => $key, 'label' => $label, 'count' => count(array_filter($this->rows(), fn (array $row): bool => $this->inView($row, $key)))];
        }

        return $indicators;
    }

    /**
     * @param  array<string, string>  $filters  q, view, area, state, version, plan, owner, priority, reason, review, sort, direction
     * @return list<Row>
     */
    public function filtered(array $filters): array
    {
        $value = fn (string $key): string => trim($filters[$key] ?? '');
        $needle = Str::lower(Str::ascii($value('q')));
        $today = CarbonImmutable::now('Europe/Lisbon');

        $rows = array_filter($this->rows(), function (array $row) use ($value, $needle, $today): bool {
            $followup = $row['followup'];

            if ($needle !== '' && ! str_contains(Str::lower(Str::ascii($row['name'].' '.$row['description'].' '.$row['area'].' '.$row['id'])), $needle)) {
                return false;
            }

            if (($value('view') !== '' && ! $this->inView($row, $value('view')))
                || ($value('area') !== '' && $row['area'] !== $value('area'))
                || ($value('state') !== '' && $row['state'] !== $value('state'))
                || ($value('version') !== '' && $row['version'] !== $value('version'))
                || ($value('plan') !== '' && ! in_array($value('plan'), $row['plans'] ?? [], true))
                || ($value('owner') !== '' && ($followup['owner_label'] ?? '') !== $value('owner'))
                || ($value('priority') !== '' && ($followup['priority'] ?? '') !== $value('priority'))) {
                return false;
            }

            // «Sem motivo documentado»: indisponível e sem categoria nem justificação escritas.
            if ($value('reason') === 'undocumented') {
                if (! $row['unavailable'] || ($followup['reason_category'] ?? null) !== null || ($followup['reason'] ?? null) !== null) {
                    return false;
                }
            } elseif ($value('reason') !== '' && ($followup['reason_category'] ?? '') !== $value('reason')) {
                return false;
            }

            $reviewOn = $followup['review_on'] ?? null;

            return match ($value('review')) {
                'overdue' => $row['overdue'],
                'next30' => $reviewOn !== null && ! $row['overdue'] && $reviewOn <= $today->addDays(30)->toDateString(),
                'none' => $reviewOn === null,
                default => true,
            };
        });

        return $this->sorted(array_values($rows), $value('sort'), $value('direction') === 'desc');
    }

    /**
     * Quem não tem o valor por que se ordena vai sempre para o fim.
     *
     * @param  list<Row>  $rows
     * @return list<Row>
     */
    private function sorted(array $rows, string $sort, bool $descending): array
    {
        if (! array_key_exists($sort, self::SORTS)) {
            return $rows;
        }

        $key = fn (array $row): ?string => match ($sort) {
            'name' => Str::lower(Str::ascii($row['name'])),
            'area' => Str::lower(Str::ascii($row['area'])),
            'state' => Str::lower(Str::ascii($row['state_label'])),
            'version' => $row['version'],
            'priority' => match ($row['followup']['priority'] ?? null) {
                'high' => '1', 'normal' => '2', 'low' => '3', default => null,
            },
            default => $row['followup']['review_on'] ?? null,
        };

        usort($rows, function (array $first, array $second) use ($key, $sort, $descending): int {
            [$a, $b] = [$key($first), $key($second)];

            if ($a === null || $b === null) {
                return ($a === null) <=> ($b === null);
            }

            $order = $sort === 'version' ? version_compare($a, $b) : strcmp($a, $b);

            return $descending ? -$order : $order;
        });

        return $rows;
    }

    /**
     * @return array<string, list<array{value: string, label: string}>>
     */
    public function options(): array
    {
        $options = fn (array $map): array => array_map(
            fn (string $value, string $label): array => ['value' => $value, 'label' => $label],
            array_map(strval(...), array_keys($map)),
            array_values($map),
        );
        $unique = function (array $values) use ($options): array {
            $values = array_values(array_unique(array_filter($values)));
            natcasesort($values);

            return $options(array_combine($values, $values));
        };

        $states = [];

        foreach (FeatureState::cases() as $state) {
            $states[$state->value] = $state->label();
        }

        return [
            'areas' => $unique(array_column($this->rows(), 'area')),
            'states' => $options($states),
            'versions' => $unique(array_column($this->rows(), 'version')),
            'plans' => $options($this->resolver->planNames()),
            'owners' => $unique(array_map(fn (array $row): ?string => $row['followup']['owner_label'] ?? null, $this->rows())),
            'priorities' => $options(FeatureFollowup::PRIORITIES),
            'reasons' => [...$options(FeatureFollowup::REASONS), ['value' => 'undocumented', 'label' => 'Sem motivo documentado']],
            'decisions' => $options(FeatureFollowup::DECISIONS),
            'reviews' => $options(['overdue' => 'Data ultrapassada', 'next30' => 'Nos próximos 30 dias', 'none' => 'Sem data']),
            'sorts' => $options(self::SORTS),
        ];
    }

    /**
     * A ficha: a linha mais o que só ela mostra.
     *
     * @return array<string, mixed>|null
     */
    public function detail(string $id): ?array
    {
        $row = array_values(array_filter($this->rows(), fn (array $row): bool => $row['id'] === $id))[0] ?? null;

        if ($row === null) {
            return null;
        }

        $feature = $this->catalog->find($id);

        if ($feature === null) {
            return [
                ...$row,
                'purpose' => '',
                'prs' => [],
                'docs' => [],
                'published' => false,
                'gates' => [],
                'plan_names' => [],
                'dependencies' => [],
                'teacher' => ['path' => null, 'help_article' => null, 'discovery' => null],
                'manage' => null,
            ];
        }

        $status = $this->resolver->statusOf($id);
        $article = $feature['teacher']['help_article'] === null ? null : $this->helpCenter->find($feature['teacher']['help_article']);
        $planNames = $this->resolver->planNames();

        return [
            ...$row,
            'purpose' => $feature['purpose'],
            'prs' => $feature['prs'],
            'docs' => $feature['docs'],
            'published' => $status['published'],
            'gates' => $status['gates'],
            'plan_names' => array_map(fn (string $key): string => $planNames[$key] ?? $key, $status['plans'] ?? []),
            'dependencies' => array_map(function (string $dependency): array {
                $status = $this->resolver->statusOf($dependency);

                return ['id' => $dependency, 'name' => $this->catalog->all()[$dependency]['name'], 'state' => $status['state']->value, 'state_label' => $status['state']->label()];
            }, $feature['depends_on']),
            'teacher' => [
                'path' => $feature['teacher']['path'],
                'help_article' => $article?->title,
                'discovery' => FeatureCatalog::DISCOVERY[$feature['teacher']['discovery'] ?? ''] ?? null,
            ],
            'manage' => $feature['manage'],
        ];
    }
}
