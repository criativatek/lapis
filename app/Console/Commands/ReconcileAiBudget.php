<?php

namespace App\Console\Commands;

use App\Models\AiBudgetOperation;
use App\Services\Ai\Budget\AiBudgetLedger;
use App\Services\Audit\AuditLog;
use Illuminate\Console\Command;

/**
 * Reconciliation of reservations that were never settled.
 *
 * Nothing releases one by itself. An operator who has checked the vendor's
 * console says which of the two it was; without an argument the pending ones are
 * only listed.
 */
class ReconcileAiBudget extends Command
{
    protected $signature = 'lapis:ai-budget-reconcile
        {operation? : identifier of a pending operation}
        {--charged : the vendor charged it (the reserved maximum is consumed)}
        {--not-charged : the vendor confirms it charged nothing}';

    protected $description = 'List or close AI budget reservations that were never settled';

    public function handle(AiBudgetLedger $ledger, AuditLog $audit): int
    {
        $id = $this->argument('operation');

        if ($id === null) {
            $this->table(
                ['operation', 'month', 'provider', 'model', 'created_at'],
                AiBudgetOperation::query()->where('status', AiBudgetOperation::RESERVED)->orderBy('created_at')->get()
                    ->map(fn (AiBudgetOperation $operation): array => [
                        $operation->operation_id, $operation->month, $operation->provider,
                        $operation->model, $operation->created_at->toDateTimeString(),
                    ])->all(),
            );

            return self::SUCCESS;
        }

        if ((bool) $this->option('charged') === (bool) $this->option('not-charged')) {
            $this->error('Indique exatamente uma das opções: --charged ou --not-charged.');

            return self::FAILURE;
        }

        $operation = AiBudgetOperation::query()
            ->where('operation_id', $id)
            ->where('status', AiBudgetOperation::RESERVED)
            ->first();

        if ($operation === null) {
            $this->error('Não há nenhuma reserva pendente com esse identificador.');

            return self::FAILURE;
        }

        $this->option('charged') ? $ledger->settleMaximum($operation) : $ledger->release($operation);

        $audit->recordPlatformWithoutCauser(
            'ai.budget_reconciled',
            summary: 'Reserva de orçamento de IA reconciliada.',
            properties: ['operation' => $operation->operation_id, 'charged' => (bool) $this->option('charged')],
        );

        $this->info('Reserva reconciliada.');

        return self::SUCCESS;
    }
}
