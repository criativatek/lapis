<?php

namespace App\Console\Commands;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Actions\Accounts\AttemptAccountClosure;
use App\Actions\Accounts\ClosureAttemptOutcome;
use App\Models\AccountClosureIncident;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Carries out the account closures whose recovery window has ended.
 *
 * THIS IS THE HALF THAT WAS MISSING. Asking to close an account, the 60-day
 * window, `scheduled_deletion_at`, the banners and `retention:status` all
 * existed — and nothing ever executed. A person could ask for their account to
 * be closed, watch the countdown reach zero, and their data stayed exactly
 * where it was, indefinitely.
 *
 * `retention:status` stays what it was: a read-only preview that never
 * changes anything. This is its counterpart, and the only command in the
 * application that removes a person's identity.
 *
 * IT PROCESSES ONE ACCOUNT AT A TIME, and a failure on one does not stop the
 * rest. The alternative — one transaction over every due account — means the
 * hundredth account's locked photo file rolls back the ninety-nine closures
 * that had already succeeded, and none of them get carried out until somebody
 * notices. Each account is its own unit of work; what fails is logged, counted,
 * and retried on the next run, because the operation is idempotent.
 *
 * A FILE THAT WOULD NOT GO stops its own account before anything is written
 * (`ClosureFilesRemain`): the account stays due and the next run tries again.
 * It counts as a failure, so the exit code is non-zero, and the summary says
 * how many files were left behind — counts only.
 *
 * O ENCERRAMENTO FICA PENDENTE, com estado persistido: cada conta passa por
 * `AttemptAccountClosure`, a mesma porta do Backoffice, que regista a pendência
 * (`AccountClosureIncident`), bloqueia a conta enquanto ela durar e a dá por
 * resolvida quando uma passagem seguinte elimina tudo. Uma conta que outro
 * processo está a tratar nesse momento é saltada, não conta como falha.
 */
class ExecuteAccountClosures extends Command
{
    protected $signature = 'retention:execute
        {--dry-run : Conta e lista quantas contas seriam encerradas, sem alterar nada}
        {--limit=200 : Máximo de contas a processar nesta execução}';

    protected $description = 'Executa o encerramento das contas cuja janela de recuperação terminou';

    /**
     * Durante quanto tempo uma conta cuja passagem falhou vai para o fim da fila. Uma falha
     * que se repete não pode ocupar sempre os primeiros lugares do `--limit` e atrasar as
     * contas que vêm depois; continua a ser tentada sempre que houver lugar. Mais do que um
     * dia, para atravessar a passagem diária seguinte.
     *
     * A MARCA É OPCIONAL: vive na cache, e uma cache que falha não pára o lote nem conta como
     * falha de um encerramento — perde-se só a ordenação.
     */
    public const RECENT_FAILURE_HOURS = 48;

    /**
     * As contas com um encerramento pendente que falhou há menos de RECENT_FAILURE_HOURS. Lidas
     * uma vez por execução.
     *
     * @var list<int>|null
     */
    private ?array $recentlyFailedIncidents = null;

    public function __construct(
        protected AnonymiseClosedAccount $anonymise,
        protected AttemptAccountClosure $closures,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));
        $this->recentlyFailedIncidents = null;

        // Arrumar pendências órfãs nunca impede os encerramentos desta execução.
        if (! $dryRun && ($reconciled = (int) rescue(fn (): int => $this->closures->reconcile(), 0)) > 0) {
            $this->line("  {$reconciled} encerramento(s) pendente(s) já concluído(s): marcado(s) como resolvido(s).");
        }

        $due = $this->due($limit);

        if ($due === []) {
            $this->info('Nenhuma conta com a janela de encerramento terminada.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            // Counts and internal ids only. A dry run is something an operator
            // runs to decide whether to proceed — it must not become a way of
            // reading the names and emails of people who asked to be forgotten.
            $this->info(count($due).' conta(s) seriam encerradas:');

            foreach ($due as $user) {
                $this->line("  utilizador #{$user->getKey()} — pedido em ".$user->closure_requested_at?->toDateString());
            }

            return self::SUCCESS;
        }

        $done = 0;
        $failed = 0;
        $photosFailed = 0;
        $sheetFilesFailed = 0;

        foreach ($due as $user) {
            try {
                $outcome = $this->closures->attempt($user, AttemptAccountClosure::ORIGIN_SCHEDULER);

                if ($outcome->status === ClosureAttemptOutcome::DONE) {
                    $done++;
                    $this->forgetFailure($user);

                    $this->line("  utilizador #{$user->getKey()} encerrado — ".collect($outcome->removed)
                        ->map(fn (int $count, string $what): string => "{$what}={$count}")
                        ->implode(' '));
                } elseif ($outcome->status === ClosureAttemptOutcome::DEFERRED && $outcome->remaining !== null) {
                    $exception = $outcome->remaining;
                    $failed++;
                    $this->rememberFailure($user);
                    $photosFailed += $exception->studentPhotos;
                    $sheetFilesFailed += $exception->evaluationSheetFiles;

                    Log::error('Encerramento adiado: há ficheiros por remover.', [
                        'user_id' => $user->getKey(),
                        'student_photos_failed' => $exception->studentPhotos,
                        'evaluation_sheet_files_failed' => $exception->evaluationSheetFiles,
                        'incident' => $outcome->incident?->ulid,
                        'attempts' => $outcome->incident?->attempts,
                    ]);

                    $this->error("  utilizador #{$user->getKey()}: {$exception->getMessage()} Encerramento pendente (tentativa {$outcome->incident?->attempts}).");
                } elseif ($outcome->status === ClosureAttemptOutcome::BUSY) {
                    $this->line("  utilizador #{$user->getKey()}: já há uma tentativa em curso; fica para a passagem seguinte.");
                }
            } catch (\Throwable $exception) {
                $failed++;
                $this->rememberFailure($user);

                // The id, never the person. Whoever reads this log is
                // debugging a failure, not looking somebody up.
                Log::error('Falha ao executar o encerramento de uma conta.', [
                    'user_id' => $user->getKey(),
                    'exception' => $exception->getMessage(),
                ]);

                $this->error("  utilizador #{$user->getKey()}: {$exception->getMessage()}");
            }
        }

        $this->info("Encerramentos executados: {$done}. Falhas: {$failed}. evaluation_sheet_files_failed={$sheetFilesFailed} student_photos_failed={$photosFailed}");

        // A non-zero exit so a failure is visible to whatever runs this, instead
        // of a scheduler quietly reporting DONE over a closure that never
        // happened.
        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The accounts this run will act on.
     *
     * The narrowing happens in SQL — closure requested, not yet anonymised —
     * and the final word is `AnonymiseClosedAccount::isDue()`, which asks
     * `ClosureRetention` the same question the banners and `retention:status`
     * ask. The window is never re-derived here.
     *
     * The limit applies AFTER the ordering: oldest request first, but an
     * account whose run failed in the last RECENT_FAILURE_HOURS goes behind
     * the ones that have not failed, so a closure that keeps being deferred
     * never holds the queue — even with `--limit=1`.
     *
     * @return list<User>
     */
    protected function due(int $limit): array
    {
        $candidates = User::query()
            ->whereNotNull('closure_requested_at')
            ->whereNull('anonymized_at')
            ->orderBy('closure_requested_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (User $user): bool => $this->anonymise->isDue($user));

        [$failedRecently, $fresh] = $candidates->partition(fn (User $user): bool => $this->failedRecently($user));

        return array_values($fresh->concat($failedRecently)->take($limit)->all());
    }

    protected function failedRecently(User $user): bool
    {
        // A marca da cache, e, se a cache a perdeu, a pendência persistida: um encerramento
        // pendente que falhou há menos de RECENT_FAILURE_HOURS também vai para o fim da fila.
        return (bool) rescue(fn (): bool => Cache::has($this->failureKey($user)), false)
            || in_array((int) $user->getKey(), $this->recentlyFailedIncidents(), true);
    }

    /** @return list<int> */
    protected function recentlyFailedIncidents(): array
    {
        return $this->recentlyFailedIncidents ??= array_values(AccountClosureIncident::query()
            ->pending()
            ->where('last_failed_at', '>', now()->subHours(self::RECENT_FAILURE_HOURS))
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    protected function rememberFailure(User $user): void
    {
        rescue(fn () => Cache::put($this->failureKey($user), now()->toIso8601String(), now()->addHours(self::RECENT_FAILURE_HOURS)));
    }

    protected function forgetFailure(User $user): void
    {
        rescue(fn () => Cache::forget($this->failureKey($user)));
    }

    protected function failureKey(User $user): string
    {
        return 'retention:execute:failed:'.$user->getKey();
    }
}
