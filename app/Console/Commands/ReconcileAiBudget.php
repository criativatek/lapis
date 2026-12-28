<?php

namespace App\Console\Commands;

use App\Models\AiBudgetOperation;
use App\Services\Ai\Budget\AiBudgetLedger;
use App\Services\Ai\Budget\AiBudgetSettings;
use App\Services\Audit\AuditLog;
use Illuminate\Console\Command;

/**
 * Reconciliation of the AI budget ledger, after checking the vendor's console.
 *
 * Two things: closing a reservation that was never settled (nothing releases one
 * by itself), and correcting an operation that was charged at the maximum
 * because nothing better was known. Without an argument both kinds are listed.
 */
class ReconcileAiBudget extends Command
{
    protected $signature = 'lapis:ai-budget-reconcile
        {operation? : identifier of the operation}
        {--charged : the vendor charged it (the reserved maximum, unless token counts are given)}
        {--not-charged : the vendor confirms it charged nothing}
        {--input= : input tokens shown by the vendor}
        {--output= : output tokens shown by the vendor}';

    protected $description = 'List, close or correct AI budget operations';

    public function handle(AiBudgetLedger $ledger, AiBudgetSettings $settings, AuditLog $audit): int
    {
        $id = $this->argument('operation');

        if ($id === null) {
            $this->table(
                ['operation', 'state', 'created_at', 'capability', 'model', 'funding'],
                AiBudgetOperation::query()
                    ->where('status', AiBudgetOperation::RESERVED)
                    ->orWhere('basis', AiBudgetOperation::BASIS_MAXIMUM)
                    ->orderBy('created_at')
                    ->get()
                    ->map(fn (AiBudgetOperation $operation): array => [
                        $operation->operation_id,
                        $operation->status === AiBudgetOperation::RESERVED ? 'pending' : 'maximum',
                        $operation->created_at->toDateTimeString(),
                        $operation->capability,
                        $operation->model,
                        $operation->funding_source,
                    ])->all(),
            );

            return self::SUCCESS;
        }

        $input = $this->option('input');
        $output = $this->option('output');
        $counted = $input !== null || $output !== null;

        if ($counted && ! (ctype_digit((string) $input) && ctype_digit((string) $output))) {
            return $this->refuse('Indique --input e --output, ambos com números inteiros.');
        }

        $charged = (bool) $this->option('charged') || $counted;

        if ($charged === (bool) $this->option('not-charged')) {
            return $this->refuse('Indique se foi cobrado (--charged, ou --input e --output) ou não (--not-charged).');
        }

        $operation = AiBudgetOperation::query()->where('operation_id', $id)->first();

        if ($operation === null) {
            return $this->refuse('Não há nenhuma operação com esse identificador.');
        }

        $before = $operation->basis;
        $inputTokens = $counted ? (int) $input : null;
        $outputTokens = $counted ? (int) $output : null;

        if ($operation->status === AiBudgetOperation::RESERVED) {
            if (! $ledger->reconcilePending($operation, $charged, $inputTokens, $outputTokens)) {
                return $this->refuse("O pedido pode ainda estar no fornecedor. Só se reconcilia {$settings->pendingAfterMinutes()} minutos depois de criado.");
            }
        } elseif (($charged && ! $counted) || ! $ledger->correctMaximum($operation, $inputTokens, $outputTokens)) {
            return $this->refuse('Só se corrige uma operação liquidada pelo máximo, com --not-charged ou com --input e --output.');
        }

        $after = $operation->refresh()->basis;

        $audit->recordPlatformWithoutCauser(
            'ai.budget_reconciled',
            summary: 'Operação do orçamento de IA reconciliada.',
            properties: ['operation' => $operation->operation_id, 'from' => $before, 'to' => $after],
        );

        $this->info($after === AiBudgetOperation::BASIS_MANUAL_USAGE
            ? 'Operação liquidada pelas contagens (nunca abaixo do consumo já conhecido).'
            : 'Operação reconciliada.');

        return self::SUCCESS;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
