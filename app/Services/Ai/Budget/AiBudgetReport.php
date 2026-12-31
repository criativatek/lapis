<?php

namespace App\Services\Ai\Budget;

use App\Models\AiBudgetMonth;
use App\Models\AiBudgetOperation;
use App\Models\AiUsageEvent;
use App\Support\InternalDemo\InternalDemo;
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
        protected AiExemptAccounts $exempt,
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

        $exemptConsumed = $row === null ? 0 : $row->exempt_settled_micros;
        $exemptCarried = $this->ledger->carriedOverMicros($month, AiFundingSource::Exempt);
        $exemptReserved = ($row === null ? 0 : $row->exempt_reserved_micros) + $exemptCarried;
        $alertStep = $this->settings->exemptAlertMicros();

        /** @var Collection<int, AiBudgetOperation> $all */
        $all = AiBudgetOperation::query()->where('month', $month)->get([
            'day', 'provider', 'capability', 'organization_id', 'user_id', 'status', 'reserved_micros', 'settled_micros', 'funding_source',
        ]);
        // The breakdowns of the budget leave the exempt accounts out of it.
        [$exemptOperations, $operations] = $all->partition(
            fn (AiBudgetOperation $operation): bool => $operation->funding_source === AiFundingSource::Exempt->value,
        );

        // THE INTERNAL DEMONSTRATION ACCOUNT, told apart and NOT taken out: a view
        // of rows that stay in the regular users' figures, the balance and the
        // total. Taken from the REGULAR operations only, so the line is always a
        // part of the regular line it sits under; an exempt operation of the
        // account (which should not exist) is counted apart and flagged.
        $demoOrganizations = InternalDemo::organizationIds()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $isDemo = fn (AiBudgetOperation $operation): bool => in_array((int) $operation->organization_id, $demoOrganizations, true);
        $demoOperations = $operations->filter($isDemo);
        // Like `$carried` above: reservations of earlier months still open count in this month's «Reservado».
        $demoCarried = $demoOrganizations === [] ? 0 : (int) AiBudgetOperation::query()
            ->where('funding_source', AiFundingSource::Platform->value)
            ->where('status', AiBudgetOperation::RESERVED)
            ->where('month', '<', $month)
            ->whereIn('organization_id', $demoOrganizations)
            ->sum('reserved_micros');

        $pendingBefore = now()->subMinutes($this->settings->pendingAfterMinutes());

        return [
            'month' => $month,
            'configured' => $budget !== null,
            'budget_cents' => $budget === null ? null : $this->cents($budget),
            'consumed_cents' => $this->cents($consumed),
            'reserved_cents' => $this->cents($reserved),
            'carried_over_cents' => $this->cents($carried),
            'balance_cents' => $budget === null ? null : intdiv(max(0, $budget - $consumed - $reserved), AiBudgetSettings::MICROS_PER_CENT),
            // The administration workspace, kept apart: none of this lowers
            // the balance above.
            'exempt' => [
                'accounts' => count($this->exempt->ids()),
                'consumed_cents' => $this->cents($exemptConsumed),
                'reserved_cents' => $this->cents($exemptReserved),
                'carried_over_cents' => $this->cents($exemptCarried),
                'alert_cents' => $alertStep === null ? null : $this->cents($alertStep),
                'alerted_cents' => $row === null || $row->exempt_alerted_micros === 0 ? null : $this->cents($row->exempt_alerted_micros),
                'by_capability' => $this->grouped($exemptOperations, 'capability'),
                'by_provider' => $this->grouped($exemptOperations, 'provider'),
            ],
            'internal_demo' => [
                'organizations' => count($demoOrganizations),
                'calls' => $demoOperations->count(),
                // Should stay 0: the demonstration account is a regular teacher, never an
                // exempt one. These are NOT in the line: they count with the administration.
                'exempt_calls' => $exemptOperations->filter($isDemo)->count(),
                'consumed_cents' => $this->cents((int) $demoOperations->where('status', AiBudgetOperation::SETTLED)->sum('settled_micros')),
                'reserved_cents' => $this->cents((int) $demoOperations->where('status', AiBudgetOperation::RESERVED)->sum('reserved_micros') + $demoCarried),
                'by_capability' => $this->grouped($demoOperations, 'capability'),
            ],
            // What the platform actually uses: both together.
            'total' => [
                'consumed_cents' => $this->cents($consumed + $exemptConsumed),
                'reserved_cents' => $this->cents($reserved + $exemptReserved),
            ],
            'by_capability' => $this->grouped($operations, 'capability'),
            'by_provider' => $this->grouped($operations, 'provider'),
            'by_user' => $withUsers ? $this->grouped($operations, 'user_id') : null,
            'consumed_percent' => $budget === null || $budget === 0 ? null : intdiv($consumed * 100, $budget),
            'committed_percent' => $budget === null || $budget === 0 ? null : intdiv(($consumed + $reserved) * 100, $budget),
            'alert_level' => $row === null ? 0 : $row->alert_level,
            'exhausted_at' => $row?->exhausted_at?->toIso8601String(),
            'by_day' => collect($this->grouped($operations, 'day'))->sortBy('key')->values()->all(),
            'refusals' => AiUsageEvent::query()
                ->platformFunded()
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
                'exempt' => $operation->funding_source === AiFundingSource::Exempt->value,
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
