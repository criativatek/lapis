<?php

namespace App\Services\Ai\Budget;

use App\Models\AiBudgetMonth;
use App\Models\AiBudgetOperation;
use App\Models\AiUsageEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The global budget of the current month, for the platform administrator only.
 *
 * Counts, amounts, internal ids and closed vocabularies — no names, no
 * organization data and nothing that was written or answered. Amounts are euro
 * cents, rounded up.
 */
class AiBudgetReport
{
    public function __construct(
        protected AiBudgetLedger $ledger,
        protected AiBudgetSettings $settings,
    ) {}

    /**
     * Per-user figures are only computed for somebody allowed to see usage
     * insights (ADR-0019); the caller records that they were seen.
     *
     * @return array<string, mixed>
     */
    public function currentMonth(bool $withUsers = false): array
    {
        $month = $this->ledger->currentMonth();
        $row = AiBudgetMonth::query()->where('month', $month)->first();
        $budget = $this->settings->monthlyMicros();

        $consumed = $row === null ? 0 : $row->settled_micros;
        $carried = $this->ledger->carriedOverMicros($month);
        $reserved = ($row === null ? 0 : $row->reserved_micros) + $carried;

        /** @var Collection<int, AiBudgetOperation> $operations */
        $operations = AiBudgetOperation::query()->where('month', $month)->get([
            'day', 'provider', 'capability', 'user_id', 'status', 'reserved_micros', 'settled_micros',
        ]);

        $pendingBefore = now()->subMinutes($this->settings->pendingAfterMinutes());

        return [
            'month' => $month,
            'configured' => $budget !== null,
            'budget_cents' => $budget === null ? null : $this->cents($budget),
            'consumed_cents' => $this->cents($consumed),
            'reserved_cents' => $this->cents($reserved),
            'carried_over_cents' => $this->cents($carried),
            'balance_cents' => $budget === null ? null : intdiv(max(0, $budget - $consumed - $reserved), AiBudgetSettings::MICROS_PER_CENT),
            'by_capability' => $this->grouped($operations, 'capability'),
            'by_provider' => $this->grouped($operations, 'provider'),
            'by_user' => $withUsers ? $this->grouped($operations, 'user_id') : null,
            'consumed_percent' => $budget === null || $budget === 0 ? null : intdiv($consumed * 100, $budget),
            'committed_percent' => $budget === null || $budget === 0 ? null : intdiv(($consumed + $reserved) * 100, $budget),
            'alert_level' => $row === null ? 0 : $row->alert_level,
            'exhausted_at' => $row?->exhausted_at?->toIso8601String(),
            'by_day' => collect($this->grouped($operations, 'day'))->sortBy('key')->values()->all(),
            'refusals' => AiUsageEvent::query()
                ->where('status', AiUsageEvent::BLOCKED)
                ->whereIn('error_category', AiBudgetExceeded::SCOPES)
                ->where('created_at', '>=', $this->ledger->now()->startOfMonth()->setTimezone((string) config('app.timezone')))
                ->selectRaw('error_category, COUNT(*) as total')
                ->groupBy('error_category')
                ->orderBy('error_category')
                ->toBase()
                ->get()
                ->map(fn (object $row): array => ['reason' => (string) $row->error_category, 'count' => (int) $row->total])
                ->all(),
            'pending' => $this->listed(AiBudgetOperation::query()
                ->where('status', AiBudgetOperation::RESERVED)
                ->where('created_at', '<=', $pendingBefore)
                ->orderBy('created_at')),
            // Charged at the maximum for want of better: may be corrected.
            'charged_at_maximum' => $this->listed(AiBudgetOperation::query()
                ->where('status', AiBudgetOperation::SETTLED)
                ->where('basis', AiBudgetOperation::BASIS_MAXIMUM)
                ->orderByDesc('created_at')),
        ];
    }

    /**
     * @param  Builder<AiBudgetOperation>  $query
     * @return list<array<string, mixed>>
     */
    protected function listed(Builder $query): array
    {
        return array_values($query->limit(100)->get()
            ->map(fn (AiBudgetOperation $operation): array => [
                'operation_id' => $operation->operation_id,
                'month' => $operation->month,
                'capability' => $operation->capability,
                'provider' => $operation->provider,
                'model' => $operation->model,
                'reserved_cents' => $this->cents($operation->reserved_micros),
                'created_at' => $operation->created_at->toIso8601String(),
            ])
            ->all());
    }

    /**
     * @param  Collection<int, AiBudgetOperation>  $operations
     * @return list<array{key: string, calls: int, cents: int}>
     */
    protected function grouped(Collection $operations, string $column): array
    {
        return array_values($operations
            ->groupBy(fn (AiBudgetOperation $operation): string => (string) ($operation->getAttribute($column) ?? ''))
            ->map(fn (Collection $group, int|string $key): array => [
                'key' => (string) $key,
                'calls' => $group->count(),
                'cents' => $this->cents((int) $group->sum(
                    fn (AiBudgetOperation $operation): int => $operation->settled_micros ?? $operation->reserved_micros,
                )),
            ])
            ->sortByDesc('cents')
            ->all());
    }

    protected function cents(int $micros): int
    {
        return (int) ceil($micros / AiBudgetSettings::MICROS_PER_CENT);
    }
}
