<?php

namespace App\Console\Commands;

use App\Models\AiBudgetOperation;
use App\Models\AiUsageEvent;
use App\Support\Retention\RetentionPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Conservação do contador de consumo de IA (`ai_usage_events`).
 *
 * Por MESES DE CALENDÁRIO inteiros, contando o corrente: com 13, ficam este mês
 * e os doze anteriores, e um mês mostrado no ecrã do operador está completo ou
 * não está. O mês corrente nunca é apagado — as quotas contam-no
 * (`RetentionPolicy::aiUsageMonths()` é sempre ≥ 1).
 */
class PruneAiUsage extends Command
{
    protected $signature = 'ai-usage:prune';

    protected $description = 'Delete AI usage meter rows past their retention limit (never the current month)';

    public function handle(RetentionPolicy $retention): int
    {
        $cutoff = CarbonImmutable::now((string) config('app.timezone'))
            ->startOfMonth()
            ->subMonths($retention->aiUsageMonths() - 1);

        $total = 0;

        do {
            $ids = AiUsageEvent::query()->where('created_at', '<', $cutoff)->limit(5000)->pluck('id')->all();

            if ($ids !== []) {
                $total += AiUsageEvent::query()->whereIn('id', $ids)->delete();
            }
        } while ($ids !== []);

        // As operações do orçamento seguem o mesmo prazo. Uma reserva por
        // reconciliar fica: ainda pesa no saldo.
        AiBudgetOperation::query()
            ->where('created_at', '<', $cutoff)
            ->where('status', '!=', AiBudgetOperation::RESERVED)
            ->delete();

        $this->info("{$total} registo(s) de consumo de IA removido(s).");

        return self::SUCCESS;
    }
}
