<?php

namespace App\Console\Commands;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\OrganizationType;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pontual: aplica às contas pessoais encerradas ANTES da 0.335.14 os passos de texto livre que
 * o encerramento passou a ter nessa versão (`AnonymiseClosedAccount::eraseIndividualTexts`, que
 * inclui o passo das sínteses, já idempotente).
 * `retention:execute` nunca volta a uma conta já anonimizada — é o que o torna idempotente —,
 * por isso uma conta encerrada antes desta versão só os recebe por aqui.
 *
 * SIMULA POR OMISSÃO. Sem `--apply` não fica nada escrito: as contagens calculam-se com os
 * mesmos métodos que a execução usa, dentro de uma transação que é sempre desfeita — uma
 * simulação que contasse por outro caminho podia divergir do que a execução faz.
 *
 * O MESMO ISOLAMENTO: só contas com `anonymized_at` preenchido, e em cada uma só a sua
 * organização pessoal (os métodos filtram por `organization_id`). Uma organização institucional
 * nunca é tocada. Uma conta por transação; uma falha não trava as outras.
 *
 * IDEMPOTENTE: o que já foi retirado não se reescreve nem se conta, e só uma passagem que mude
 * alguma coisa fica na auditoria (`account.closure_texts_backfilled`, só contagens), na mesma
 * transação da conta.
 *
 * A saída tem ids internos e contagens, nunca nomes, emails ou textos.
 */
class BackfillClosureTexts extends Command
{
    protected $signature = 'lapis:closure-texts-backfill
        {--apply : Escreve. Sem esta opção só simula e conta}
        {--dry-run : Só simula e conta (é o comportamento por omissão)}';

    protected $description = 'Retira os textos livres individuais das contas pessoais encerradas antes da 0.335.14 (simula por omissão)';

    public function handle(AnonymiseClosedAccount $anonymise, CurrentOrganization $currentOrganization, AuditLog $audit): int
    {
        $apply = (bool) $this->option('apply');

        if ($apply && (bool) $this->option('dry-run')) {
            $this->error('Escolha --apply ou --dry-run, não as duas.');

            return self::FAILURE;
        }

        $this->info($apply ? 'A aplicar.' : 'Simulação: nada é escrito. Use --apply para executar.');

        $accounts = 0;
        $changed = 0;
        $failed = 0;

        foreach (User::query()->whereNotNull('anonymized_at')->orderBy('id')->lazyById(100) as $user) {
            $personal = $user->ownedOrganizations()->where('type', OrganizationType::Personal)->whereNull('sandbox_of_user_id')->first();

            if ($personal === null) {
                continue;
            }

            $accounts++;

            try {
                if ($apply) {
                    // A auditoria entra na mesma transação da conta: ou ficam as duas, ou nenhuma.
                    $counts = DB::transaction(function () use ($anonymise, $currentOrganization, $audit, $personal, $user): array {
                        $counts = $anonymise->eraseIndividualTexts($personal);

                        if (array_sum($counts) > 0) {
                            $currentOrganization->runFor($personal, fn () => $audit->record(
                                event: 'account.closure_texts_backfilled',
                                subject: $user,
                                causer: null,
                                summary: __('Textos livres retirados de uma conta encerrada.'),
                                properties: $counts,
                            ));
                        }

                        return $counts;
                    });
                } else {
                    DB::beginTransaction();

                    try {
                        $counts = $anonymise->eraseIndividualTexts($personal);
                    } finally {
                        DB::rollBack();
                    }
                }
            } catch (\Throwable $exception) {
                $failed++;
                Log::error('Falha ao retirar os textos de uma conta encerrada.', [
                    'user_id' => $user->getKey(),
                    'exception' => $exception->getMessage(),
                ]);
                $this->error("  utilizador #{$user->getKey()}: {$exception->getMessage()}");

                continue;
            }

            $total = array_sum($counts);

            if ($total > 0) {
                $changed++;
            }

            $this->line("  utilizador #{$user->getKey()} (organização #{$personal->getKey()}) — ".($total === 0
                ? 'nada a retirar'
                : collect($counts)->filter()->map(fn (int $count, string $what): string => "{$what}={$count}")->implode(' ')));
        }

        $this->info(($apply ? 'Contas alteradas' : 'Contas a alterar').": {$changed} de {$accounts}. Falhas: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
