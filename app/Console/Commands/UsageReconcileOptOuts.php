<?php

namespace App\Console\Commands;

use App\Actions\Usage\SetUsageOptOut;
use App\Models\User;
use App\Support\Usage\OptOutLedger;
use Illuminate\Console\Command;

/**
 * Depois de se repor uma cópia da base de dados, volta a aplicar as oposições à
 * recolha de métricas de utilização que a cópia não conhecia (docs/usage-insights.md,
 * «Repor uma cópia da base de dados»).
 *
 * Lê o `OptOutLedger` (fora da base de dados) e, para cada pessoa cuja ÚLTIMA
 * alteração é uma oposição e que na base já não aparece como tendo-se oposto,
 * repõe `usage_opted_out_at` (com o instante original) e elimina as suas métricas
 * pela MESMA ação que as definições da conta usam (`SetUsageOptOut`).
 *
 * - NUNCA DESFAZ UMA OPOSIÇÃO: quem na base já está oposto fica como está, mesmo
 *   que o registo mostre uma retoma posterior (a pessoa pode retomar outra vez
 *   nas definições). Quem retomou depois de se opor não vê a oposição reposta.
 * - IDEMPOTENTE: uma segunda passagem não encontra nada para fazer.
 * - `--dry-run` só diz o que faria; não grava nada.
 */
class UsageReconcileOptOuts extends Command
{
    protected $signature = 'lapis:usage:reconcile-opt-outs {--dry-run : Only say what would be reapplied, write nothing}';

    protected $description = 'Reapply usage-metrics objections recorded outside the database after a database copy was restored';

    public function handle(SetUsageOptOut $optOut, OptOutLedger $ledger): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $reapplied = 0;
        $alreadyHolds = 0;
        $resumed = 0;
        $missing = 0;

        foreach ($ledger->latestByUser() as $userId => $latest) {
            if ($latest['kind'] === OptOutLedger::RESUME) {
                $resumed++;

                continue;
            }

            $user = User::query()->whereKey($userId)->whereNull('anonymized_at')->first();

            if ($user === null) {
                $missing++;

                continue;
            }

            if ($user->usage_opted_out_at !== null) {
                $alreadyHolds++;

                continue;
            }

            $reapplied++;

            if (! $dryRun) {
                $optOut->optOut($user, byOperator: true, at: $latest['at']);
            }
        }

        $this->info(($dryRun ? '[dry-run] ' : '')."Oposições reaplicadas: {$reapplied}; já em vigor: {$alreadyHolds}; retomadas depois (não reaplicadas): {$resumed}; contas que já não existem: {$missing}.");

        return self::SUCCESS;
    }
}
