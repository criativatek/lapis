<?php

namespace App\Console\Commands;

use App\Mail\TrialReminderMail;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\SubscriptionStatus;
use App\Models\TrialReminder;
use App\Models\TrialReminderEmailStatus;
use App\Models\TrialReminderStage;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Trial\TrialNotices;
use App\Support\Trial\TrialReminderRecorder;
use App\Support\Trial\TrialReminderSchedule;
use App\Support\Trial\TrialReminderState;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Regista a etapa em vigor de cada período experimental Pro e envia os dois
 * emails do calendário (7 dias antes e no fim).
 *
 * PODE CORRER AS VEZES QUE FOR: cada etapa regista-se uma só vez (unicidade na
 * base de dados) e cada email reclama-se debaixo de bloqueio
 * (App\Support\Trial\TrialReminderRecorder). Só a etapa do MOMENTO conta:
 * uma etapa que passou sem email (o comando esteve parado, a conta não tinha o
 * email confirmado) fica `skipped`, nunca chega atrasada.
 *
 * `--dry-run` não escreve nem envia nada: conta, por etapa, as contas que
 * estão agora em cada uma — o número a pedir antes de ligar e depois de
 * publicar.
 */
class SendTrialReminders extends Command
{
    protected $signature = 'trial:send-reminders {--dry-run : Só contar, por etapa, sem registar nem enviar}';

    protected $description = 'Regista os avisos de fim do período experimental Pro e envia os emails do calendário';

    public function handle(
        TrialNotices $notices,
        TrialReminderRecorder $recorder,
        TrialReminderSchedule $schedule,
        CurrentOrganization $currentOrganization,
    ): int {
        $dryRun = (bool) $this->option('dry-run');

        if (! TrialNotices::enabled() && ! $dryRun) {
            $this->info('Os avisos do período experimental estão desligados (LAPIS_TRIAL_REMINDERS_ENABLED).');

            return self::SUCCESS;
        }

        $now = Carbon::now();
        $counts = array_fill_keys(array_map(fn (TrialReminderStage $stage): string => $stage->value, TrialReminderStage::cases()), 0);
        $excluded = 0;
        $sent = 0;
        $failed = 0;
        $emailsDue = 0;
        $errors = 0;
        // O primeiro dia do mecanismo (antes de qualquer registo, é hoje): nenhum
        // email de uma etapa que começou antes dele.
        $activationDate = $recorder->activationDate() ?? $now->copy()->setTimezone('Europe/Lisbon')->format('Y-m-d');

        // Só os períodos que podem estar numa etapa: a terminar nos próximos 8
        // dias ou terminados dentro da janela do aviso do fim. Folga de um dia
        // de cada lado para os fusos.
        $trials = OrganizationSubscription::query()
            ->withoutGlobalScope('organization')
            ->where('status', SubscriptionStatus::Trial)
            ->whereNotNull('ends_at')
            ->where('ends_at', '>=', $now->copy()->subDays((int) config('trial.reminders.ended_notice_days', 7) + 1))
            ->where('ends_at', '<=', $now->copy()->addDays(9))
            ->orderBy('ends_at')
            ->orderBy('id')
            ->get();

        foreach ($trials as $trial) {
            $organization = Organization::query()->with('owner')->find($trial->organization_id);

            if ($organization === null) {
                continue;
            }

            // UMA CONTA COM PROBLEMA NÃO PARA AS OUTRAS: fica no registo técnico, o
            // ciclo continua e o comando termina como falhado.
            try {
                $currentOrganization->runFor($organization, function () use ($notices, $recorder, $schedule, $organization, $trial, $dryRun, $activationDate, &$counts, &$excluded, &$sent, &$failed, &$emailsDue): void {
                    $state = $notices->assess($organization, $trial);

                    if ($state->exclusion !== null || $state->stage === null) {
                        $excluded += $state->exclusion !== null ? 1 : 0;

                        // Aderiu ou deixou de ter avisos: um email por sair já não sai.
                        if (! $dryRun) {
                            $recorder->skipOutstanding($trial->getKey());
                        }

                        return;
                    }

                    $counts[$state->stage->value]++;

                    if ($dryRun) {
                        $emailsDue += $this->emailDue($recorder, $schedule, $state, $activationDate) ? 1 : 0;

                        return;
                    }

                    $reminder = $recorder->record($state, $recorder->emailDeliverable($state));
                    $this->skipStaleEmails($recorder, $trial, $state->stage);

                    $outcome = $this->deliver($recorder, $schedule, $state, $reminder, $activationDate);
                    $sent += $outcome === 'sent' ? 1 : 0;
                    $failed += $outcome === 'failed' ? 1 : 0;
                });
            } catch (Throwable $exception) {
                $errors++;
                // Só ids e a classe: a mensagem de uma exceção pode trazer um endereço.
                Log::error('trial_reminders.account_failed', [
                    'organization_id' => $organization->getKey(),
                    'organization_subscription_id' => $trial->getKey(),
                    'exception' => $exception::class,
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ]);
            }
        }

        foreach ($counts as $stage => $count) {
            $this->line(sprintf('%s: %d', TrialReminderStage::from($stage)->label(), $count));
        }

        $this->line("Excluídas: {$excluded}");

        if ($dryRun) {
            $this->line("Emails a enviar na próxima passagem: {$emailsDue}");

            if (! TrialNotices::enabled()) {
                $this->warn('Os avisos estão desligados (LAPIS_TRIAL_REMINDERS_ENABLED): nada disto aparece nem é enviado enquanto assim estiverem.');
            } elseif (! TrialNotices::emailsEnabled()) {
                $this->warn('Os emails estão desligados (LAPIS_TRIAL_REMINDER_EMAILS_ENABLED): os avisos aparecem na aplicação, mas nenhum email é enviado.');
            }

            $this->info('Ensaio: nada foi registado nem enviado.');

            return $errors === 0 ? self::SUCCESS : self::FAILURE;
        }

        $this->info("Emails enviados: {$sent}; falhados: {$failed}.");

        if ($errors > 0) {
            $this->error("{$errors} conta(s) com erro; ver o registo técnico.");
        }

        // Um envio falhado também é falha do comando: é isso que dispara o
        // `onFailure` do agendamento e o deixa no registo técnico.
        if ($failed > 0) {
            $this->error("{$failed} email(s) falharam; voltam a tentar-se com espaçamento.");
        }

        return $errors === 0 && $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * O ensaio diz também quantos emails sairiam: etapa com email, endereço
     * confirmado, ainda a tempo, e ainda não enviado nem em envio.
     */
    protected function emailDue(TrialReminderRecorder $recorder, TrialReminderSchedule $schedule, TrialReminderState $state, string $activationDate): bool
    {
        /** @var TrialReminderStage $stage */
        $stage = $state->stage;

        // O ensaio conta o que sairia mesmo com os interruptores desligados (e diz que estão).
        if (! $this->emailAllowed($recorder, $schedule, $state, $activationDate, true)) {
            return false;
        }

        $existing = TrialReminder::query()
            ->where('organization_subscription_id', $state->trial->getKey())
            ->where('stage', $stage)
            ->first();

        return $existing === null
            || ! TrialReminderRecorder::sameEndDay($existing->trial_ends_at, $state->endsAt())
            || ($existing->email_status === TrialReminderEmailStatus::Skipped && $existing->email_attempts === 0)
            || $existing->email_status === TrialReminderEmailStatus::Pending
            || ($existing->email_status === TrialReminderEmailStatus::Failed
                && $existing->email_attempts < TrialReminderRecorder::maxAttempts()
                && TrialReminderRecorder::retryDue($existing));
    }

    /** A etapa leva email, há endereço confirmado, ainda vai a tempo e começou depois da ativação. */
    protected function emailAllowed(TrialReminderRecorder $recorder, TrialReminderSchedule $schedule, TrialReminderState $state, string $activationDate, bool $ignoringSwitches = false): bool
    {
        /** @var TrialReminderStage $stage */
        $stage = $state->stage;

        return $stage->sendsEmail()
            && $recorder->emailDeliverable($state, $ignoringSwitches)
            && $schedule->emailStillTimely($stage, $state->endsAt(), $state->timezone, $state->inForce, $state->naturallyEnded, $state->now)
            && ! $schedule->startedBeforeActivation($stage, $state->endsAt(), $state->timezone, $activationDate);
    }

    /**
     * @return 'sent'|'failed'|'none'
     */
    protected function deliver(TrialReminderRecorder $recorder, TrialReminderSchedule $schedule, TrialReminderState $state, TrialReminder $reminder, string $activationDate): string
    {
        /** @var TrialReminderStage $stage */
        $stage = $state->stage;

        if (! $stage->sendsEmail()) {
            return 'none';
        }

        // Não sai (sem endereço confirmado, fora de tempo, ou de antes da ativação):
        // um email por tentar fica «sem email»; um que falhou fica «falhou».
        if (! $this->emailAllowed($recorder, $schedule, $state, $activationDate)) {
            $recorder->markSkipped($reminder);

            return 'none';
        }

        // O espaçamento entre tentativas e o limite estão em claimEmail().
        if (! $recorder->claimEmail($reminder)) {
            return 'none';
        }

        try {
            Mail::to((string) $state->owner?->email)->send(new TrialReminderMail($stage, $schedule->date($state->endsAt(), $state->timezone)));
        } catch (Throwable $exception) {
            $recorder->markFailed($reminder, $exception);
            // Só ids e a classe: a mensagem do servidor de correio traz o endereço.
            Log::warning('trial_reminders.email_failed', [
                'trial_reminder_id' => $reminder->getKey(),
                'organization_id' => $reminder->organization_id,
                'stage' => $stage->value,
                'exception' => $exception::class,
            ]);

            return 'failed';
        }

        $recorder->markSent($reminder);

        return 'sent';
    }

    /**
     * Os emails de etapas anteriores que nunca saíram já não saem: passou a vez.
     */
    protected function skipStaleEmails(TrialReminderRecorder $recorder, OrganizationSubscription $trial, TrialReminderStage $current): void
    {
        TrialReminder::query()
            ->where('organization_subscription_id', $trial->getKey())
            ->where('stage', '!=', $current)
            ->where('email_status', TrialReminderEmailStatus::Pending)
            ->get()
            ->each(fn (TrialReminder $reminder) => $recorder->markSkipped($reminder));
    }
}
