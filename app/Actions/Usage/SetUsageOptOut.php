<?php

namespace App\Actions\Usage;

use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\OptOutLedger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * A oposição à recolha de métricas de utilização («Não registar a minha
 * utilização», nas definições da conta; docs/usage-insights.md, «Direito de
 * oposição»).
 *
 * OPOR-SE: grava `usage_opted_out_at` e apaga, na mesma transação, tudo o que
 * as métricas guardam sobre a pessoa — eventos, agregados e primeiros passos.
 * Com a linha da pessoa bloqueada: um pedido que estava a meio e tenta gravar
 * depois (UsageRecorder::write()) espera por este commit e já vê a oposição; a
 * agregação ignora e volta a apagar quem se opôs em cada passagem. Nada mais
 * muda: dados pedagógicos, funcionalidades e acesso ficam exatamente iguais.
 *
 * RETIRAR A OPOSIÇÃO: a recolha volta a valer a partir DESTE instante
 * (`usage_resumed_at`), sem histórico — o que foi apagado não volta, e o
 * painel mostra o que vem antes como «sem recolha», nunca como zero.
 *
 * Idempotente nos dois sentidos: repetir não muda datas e não deixa restos.
 *
 * REGISTO FORA DA BASE DE DADOS. Cada alteração fica também numa linha do
 * `OptOutLedger` (identificador, tipo e instante, no disco privado), para que
 * repor uma cópia da base anterior à oposição não a perca
 * (`lapis:usage:reconcile-opt-outs`). Uma falha a escrevê-lo não impede nada.
 *
 * RASTO, MINIMIZADO. Quando (e só quando) o estado muda, regista-se na mesma
 * transação `privacy.usage_metrics_opted_out` / `…_opt_out_withdrawn`, com a
 * própria pessoa como causador e quase sem propriedades. Fica na organização
 * PESSOAL de quem decidiu — nunca na institucional corrente, onde o proprietário
 * de uma escola veria quem se opôs — e, sem organização pessoal, na auditoria de
 * plataforma. É o mesmo padrão de `account.closure_requested`, por isso a
 * anonimização do encerramento trata estas linhas como trata essas.
 */
class SetUsageOptOut
{
    public function __construct(
        protected ForgetUsageData $forget,
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
        protected OptOutLedger $ledger,
    ) {}

    /**
     * @param  bool  $byOperator  a oposição chegou por outro canal e é o operador
     *                            que a executa no servidor: o rasto fica SEM causador e com `via: console`,
     *                            porque não foi a pessoa que carregou no botão nem há operador identificado
     * @param  CarbonInterface|null  $at  só para voltar a aplicar uma oposição já registada no `OptOutLedger`
     *                                    (reposição de uma cópia da base de dados): mantém o instante original e
     *                                    não acrescenta uma linha nova ao registo
     * @return bool se o estado mudou
     */
    public function optOut(User $user, bool $byOperator = false, ?CarbonInterface $at = null): bool
    {
        return DB::transaction(function () use ($user, $byOperator, $at): bool {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $changed = $locked->usage_opted_out_at === null;

            if ($changed) {
                $instant = $at ?? now();
                $locked->forceFill(['usage_opted_out_at' => $instant, 'usage_resumed_at' => null])->save();

                if ($at === null) {
                    $this->ledger->record((int) $locked->getKey(), OptOutLedger::OPT_OUT, $instant);
                }
            }

            // Mesmo repetida, apaga: nunca ficam restos.
            $this->forget->forUser($locked);

            if ($changed) {
                $this->record($locked, 'privacy.usage_metrics_opted_out', 'Opôs-se à recolha de métricas de utilização.', ['metrics_erased' => true], $byOperator);
            }

            $user->forceFill([
                'usage_opted_out_at' => $locked->usage_opted_out_at,
                'usage_resumed_at' => $locked->usage_resumed_at,
            ])->syncOriginal();

            return $changed;
        });
    }

    /**
     * @param  bool  $byOperator  ver optOut()
     * @return bool se o estado mudou
     */
    public function optIn(User $user, bool $byOperator = false): bool
    {
        return DB::transaction(function () use ($user, $byOperator): bool {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->usage_opted_out_at === null) {
                return false;
            }

            $resumedAt = now();
            $locked->forceFill(['usage_opted_out_at' => null, 'usage_resumed_at' => $resumedAt])->save();
            $this->ledger->record((int) $locked->getKey(), OptOutLedger::RESUME, $resumedAt);

            $this->record($locked, 'privacy.usage_metrics_opt_out_withdrawn', 'Retirou a oposição à recolha de métricas de utilização.', [], $byOperator);

            $user->forceFill([
                'usage_opted_out_at' => null,
                'usage_resumed_at' => $locked->usage_resumed_at,
            ])->syncOriginal();

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    protected function record(User $user, string $event, string $summary, array $properties, bool $byOperator = false): void
    {
        $personalOrganization = $user->personalOrganization();

        if ($byOperator) {
            $properties['via'] = 'console';

            if ($personalOrganization === null) {
                $this->audit->recordPlatformWithoutCauser($event, $summary, [...$properties, 'target_user_id' => $user->getKey()]);

                return;
            }

            $this->currentOrganization->runFor($personalOrganization, fn () => $this->audit->recordWithoutCauser(
                $event,
                $user,
                $summary,
                $properties,
            ));

            return;
        }

        if ($personalOrganization === null) {
            $this->audit->recordPlatform($event, $user, $summary, $properties);

            return;
        }

        $this->currentOrganization->runFor($personalOrganization, fn () => $this->audit->record(
            $event,
            $user,
            causer: $user,
            summary: $summary,
            properties: $properties,
        ));
    }
}
