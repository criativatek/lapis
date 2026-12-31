<?php

namespace App\Actions\Accounts;

use App\Models\AccountClosureIncident;
use App\Models\AccountClosureIncidentStatus;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Accounts\ClosureFileFailure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Uma tentativa de concluir o encerramento de UMA conta devida — a do agendamento
 * (`retention:execute`) e a que o Backoffice pede («Tentar novamente agora»). As duas passam
 * por aqui, e por isso seguem a mesma regra:
 *
 * UM FICHEIRO QUE NÃO SAI DEIXA O ENCERRAMENTO PENDENTE. `AnonymiseClosedAccount` pára antes de
 * qualquer escrita (`ClosureFilesRemain`); aqui regista-se a pendência (`AccountClosureIncident`,
 * estado `pending`), com a causa técnica, o número de tentativas e as datas. A conta continua por
 * anonimizar e, enquanto a pendência estiver aberta, bloqueada (`EnsureUserIsActive`). Nunca se
 * dá como encerrada uma conta com ficheiros por eliminar.
 *
 * UMA TENTATIVA SEGUINTE QUE ELIMINA TUDO conclui o encerramento normalmente e passa a pendência
 * a `resolved`. A confirmação dessa resolução é um gesto à parte, no Backoffice
 * (`ConfirmAccountClosureResolution`).
 *
 * SEM TRABALHO DUPLICADO: um trinco por conta (`Cache::lock`) impede que o agendamento e o
 * Backoffice trabalhem a mesma conta ao mesmo tempo. Quem chega em segundo não faz nada
 * (`busy`). Se a cache não responder, o agendamento continua (já corre com
 * `withoutOverlapping()`); o Backoffice recusa, porque não pode garantir que está sozinho.
 *
 * NÃO APAGA MAIS DO QUE JÁ APAGAVA: o trabalho é o de `AnonymiseClosedAccount::execute()`, sem
 * nada a mais. A auditoria é da plataforma (`recordPlatform*`): ids, contagens e vocabulário
 * fechado, nunca nomes, emails ou caminhos.
 */
class AttemptAccountClosure
{
    public const ORIGIN_SCHEDULER = 'scheduler';

    public const ORIGIN_BACKOFFICE = 'backoffice';

    /** Mais do que dura um encerramento lento; um trinco perdido solta-se sozinho ao fim disto. */
    public const LOCK_SECONDS = 900;

    public function __construct(
        protected AnonymiseClosedAccount $anonymise,
        protected AuditLog $audit,
    ) {}

    /**
     * @param  int|null  $expectedAttempts  do Backoffice: as tentativas que o operador tinha à
     *                                      vista. Verifica-se já com o trinco, para dois cliques
     *                                      seguidos não darem duas tentativas.
     */
    public function attempt(User $user, string $origin, ?User $operator = null, ?int $expectedAttempts = null): ClosureAttemptOutcome
    {
        $lock = $this->acquire($user);

        if ($lock === false || ($lock === null && $origin === self::ORIGIN_BACKOFFICE)) {
            return new ClosureAttemptOutcome(ClosureAttemptOutcome::BUSY, incident: $this->incidentOf($user));
        }

        try {
            if ($expectedAttempts !== null) {
                $incident = $this->incidentOf($user);

                if ($incident === null || ! $incident->isPending() || $incident->attempts !== $expectedAttempts) {
                    return new ClosureAttemptOutcome(ClosureAttemptOutcome::STALE, incident: $incident);
                }
            }

            return $this->run($user->fresh() ?? $user, $origin, $operator);
        } finally {
            if ($lock !== null) {
                rescue(fn () => $lock->release(), report: false);
            }
        }
    }

    protected function run(User $user, string $origin, ?User $operator): ClosureAttemptOutcome
    {
        $incident = $this->incidentOf($user);

        if (! $this->anonymise->isDue($user)) {
            // Concluído por outra via entretanto: a pendência deixou de ter razão de ser.
            if ($incident !== null && $incident->isPending() && $user->anonymized_at !== null) {
                $incident = $this->resolve($incident, $origin);
            }

            return new ClosureAttemptOutcome(ClosureAttemptOutcome::NOT_DUE, incident: $incident);
        }

        if ($incident !== null && $incident->isPending()) {
            $incident = $this->recordRetry($incident, $origin, $operator);
        }

        try {
            $removed = $this->anonymise->execute($user);
        } catch (ClosureFilesRemain $remaining) {
            return new ClosureAttemptOutcome(
                ClosureAttemptOutcome::DEFERRED,
                remaining: $remaining,
                incident: $this->recordFailure($user, $incident, $remaining, $origin),
            );
        }

        if ($incident !== null && $incident->isPending()) {
            $incident = $this->resolve($incident, $origin);
        }

        return new ClosureAttemptOutcome(ClosureAttemptOutcome::DONE, removed: $removed, incident: $incident);
    }

    /**
     * As pendências que ficaram abertas com a conta já encerrada (uma falha entre a conclusão e o
     * registo da resolução, ou uma conclusão feita por código que ainda não as conhecia): passam
     * a resolvidas. O agendamento chama isto no início de cada execução, porque não volta a
     * contas já encerradas.
     */
    public function reconcile(): int
    {
        $resolved = 0;

        AccountClosureIncident::query()
            ->pending()
            ->whereIn('user_id', User::query()->select('id')->whereNotNull('anonymized_at'))
            ->get()
            ->each(function (AccountClosureIncident $incident) use (&$resolved): void {
                $this->resolve($incident, self::ORIGIN_SCHEDULER);
                $resolved++;
            });

        return $resolved;
    }

    /**
     * O trinco desta conta; `false` quando outro processo o tem; `null` quando a cache não
     * respondeu (o chamador decide se continua).
     */
    protected function acquire(User $user): Lock|false|null
    {
        try {
            $lock = Cache::lock('account-closure:attempt:'.$user->getKey(), self::LOCK_SECONDS);

            return $lock->get() ? $lock : false;
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    protected function incidentOf(User $user): ?AccountClosureIncident
    {
        return AccountClosureIncident::query()->where('user_id', $user->getKey())->first();
    }

    protected function recordRetry(AccountClosureIncident $incident, string $origin, ?User $operator): AccountClosureIncident
    {
        return DB::transaction(function () use ($incident, $origin, $operator): AccountClosureIncident {
            $incident->forceFill([
                'attempts' => $incident->attempts + 1,
                'last_attempt_at' => now(),
            ])->save();

            $properties = $this->properties($incident, $origin);
            $summary = __('Nova tentativa de concluir um encerramento de conta pendente.');

            $operator !== null
                ? $this->audit->recordPlatform('account.closure_retry_started', $operator, $summary, $properties)
                : $this->audit->recordPlatformWithoutCauser('account.closure_retry_started', $summary, $properties);

            return $incident;
        });
    }

    protected function recordFailure(User $user, ?AccountClosureIncident $incident, ClosureFilesRemain $remaining, string $origin): AccountClosureIncident
    {
        return DB::transaction(function () use ($user, $incident, $remaining, $origin): AccountClosureIncident {
            $now = now();
            $failures = array_map(
                fn (ClosureFileFailure $failure): array => $failure->toArray(),
                array_slice($remaining->failures, 0, AccountClosureIncident::MAX_FAILURE_REFERENCES),
            );

            $incident ??= (new AccountClosureIncident)->forceFill([
                'user_id' => $user->getKey(),
                'status' => AccountClosureIncidentStatus::Pending,
                'attempts' => 1,
                'first_failed_at' => $now,
                'last_attempt_at' => $now,
            ]);

            $incident->forceFill([
                'student_photos_failed' => $remaining->studentPhotos,
                'evaluation_sheet_files_failed' => $remaining->evaluationSheetFiles,
                'failures' => $failures,
                'last_failed_at' => $now,
            ])->save();

            $reasons = [];

            foreach ($remaining->failures as $failure) {
                $reasons[$failure->reason->value] = ($reasons[$failure->reason->value] ?? 0) + 1;
            }

            $this->audit->recordPlatformWithoutCauser(
                'account.closure_files_failed',
                __('Encerramento de conta pendente: há ficheiros por eliminar.'),
                [
                    ...$this->properties($incident, $origin),
                    'student_photos_failed' => $remaining->studentPhotos,
                    'evaluation_sheet_files_failed' => $remaining->evaluationSheetFiles,
                    'reasons' => $reasons,
                ],
            );

            return $incident;
        });
    }

    protected function resolve(AccountClosureIncident $incident, string $origin): AccountClosureIncident
    {
        return DB::transaction(function () use ($incident, $origin): AccountClosureIncident {
            $incident->forceFill([
                'status' => AccountClosureIncidentStatus::Resolved,
                'resolved_at' => now(),
            ])->save();

            $this->audit->recordPlatformWithoutCauser(
                'account.closure_incident_resolved',
                __('Encerramento de conta pendente concluído: os ficheiros foram eliminados.'),
                $this->properties($incident, $origin),
            );

            return $incident;
        });
    }

    /**
     * @return array{incident: string, user_id: int, attempt: int, origin: string}
     */
    protected function properties(AccountClosureIncident $incident, string $origin): array
    {
        return [
            'incident' => $incident->ulid,
            'user_id' => (int) $incident->user_id,
            'attempt' => (int) $incident->attempts,
            'origin' => $origin,
        ];
    }
}
