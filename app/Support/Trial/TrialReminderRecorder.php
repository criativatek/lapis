<?php

namespace App\Support\Trial;

use App\Models\TrialReminder;
use App\Models\TrialReminderEmailStatus;
use App\Models\TrialReminderStage;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * O único sítio que escreve em `trial_reminders`.
 *
 * UMA VEZ POR ETAPA, MESMO COM DUAS PASSAGENS AO MESMO TEMPO. A linha nasce
 * com `insertOrIgnore` contra a unicidade (subscrição, etapa): quem chega em
 * segundo não cria outra, lê a que existe. O email reclama-se debaixo de um
 * bloqueio da linha e só quem passa de `pending`/`failed` a `sending` envia; a
 * outra passagem encontra `sending` e não faz nada.
 *
 * UMA FALHA NÃO MARCA COMO ENVIADO, MAS TAMBÉM NÃO DUPLICA. Um erro do servidor
 * de correio deixa `failed` e volta a tentar-se na passagem seguinte, enquanto
 * a etapa estiver em vigor e houver tentativas. Um processo que morra depois
 * de reclamar e antes de marcar fica em `sending` — não se sabe se saiu, e
 * isso não se repete: o aviso continua na aplicação.
 *
 * Corre sempre dentro da organização (`CurrentOrganization::runFor` no
 * comando; o pedido já a tem resolvida na aplicação).
 */
final class TrialReminderRecorder
{
    /**
     * Regista a etapa em vigor (se ainda não estava) e devolve a linha.
     */
    public function record(TrialReminderState $state, bool $emailDeliverable): TrialReminder
    {
        /** @var TrialReminderStage $stage */
        $stage = $state->stage;
        $now = Carbon::now();

        $emailStatus = match (true) {
            ! $stage->sendsEmail() => null,
            $emailDeliverable => TrialReminderEmailStatus::Pending,
            default => TrialReminderEmailStatus::Skipped,
        };

        TrialReminder::query()->insertOrIgnore([
            'organization_id' => $state->organization->getKey(),
            'organization_subscription_id' => $state->trial->getKey(),
            'stage' => $stage->value,
            'trial_ends_at' => $state->trial->ends_at,
            'notified_at' => $now,
            'email_status' => $emailStatus?->value,
            'email_attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $reminder = TrialReminder::query()
            ->where('organization_subscription_id', $state->trial->getKey())
            ->where('stage', $stage)
            ->firstOrFail();

        // A DATA DO FIM MUDOU desde que a etapa foi registada: é outra comunicação
        // (outra data), e recomeça — a dispensa antiga não esconde o aviso novo e o
        // email da etapa volta a poder sair. CONDICIONAL na própria escrita (a data
        // antiga e um estado que não está em envio): de duas passagens que leram a
        // data antiga, só uma repõe, e um email já reclamado não volta a pendente.
        if (! self::sameEndDay($reminder->trial_ends_at, $state->trial->ends_at)) {
            $reset = TrialReminder::query()
                ->whereKey($reminder->getKey())
                ->where('trial_ends_at', $reminder->trial_ends_at)
                ->where(fn ($query) => $query->whereNull('email_status')->orWhere('email_status', '!=', TrialReminderEmailStatus::Sending->value))
                ->update([
                    'trial_ends_at' => $state->trial->ends_at,
                    'notified_at' => $now,
                    'dismissed_at' => null,
                    'strip_dismissed_at' => null,
                    'email_status' => $emailStatus?->value,
                    'email_attempts' => 0,
                    // A prova de um envio anterior fica (`email_sent_at`).
                    'email_failed_at' => null,
                    'email_failure' => null,
                    'updated_at' => $now,
                ]);

            // Um envio preso em curso: o email não se toca, mas a data e as dispensas sim,
            // para dispensar o aviso da data nova continuar a funcionar.
            if ($reset === 0) {
                TrialReminder::query()
                    ->whereKey($reminder->getKey())
                    ->where('trial_ends_at', $reminder->trial_ends_at)
                    ->update([
                        'trial_ends_at' => $state->trial->ends_at,
                        'notified_at' => $now,
                        'dismissed_at' => null,
                        'strip_dismissed_at' => null,
                        'updated_at' => $now,
                    ]);
            }

            $reminder->refresh();
        }

        // Ficou «sem email» porque na altura não era possível (email por
        // confirmar, emails desligados) e agora é: volta a pendente, dentro da
        // mesma etapa. Um email que se esgotou em tentativas não volta.
        // CONDICIONAL na escrita e relida a seguir: se outra passagem (o comando
        // agendado, um manual, a dispensa no browser) já a repôs, reclamou ou
        // enviou entre a leitura e esta escrita, não se toca — senão um email já
        // enviado voltaria a «pendente» e sairia segunda vez.
        if ($reminder->email_status === TrialReminderEmailStatus::Skipped
            && $emailStatus === TrialReminderEmailStatus::Pending
            && $reminder->email_attempts === 0) {
            TrialReminder::query()
                ->whereKey($reminder->getKey())
                ->where('email_status', TrialReminderEmailStatus::Skipped->value)
                ->where('email_attempts', 0)
                ->update(['email_status' => TrialReminderEmailStatus::Pending->value, 'updated_at' => $now]);

            $reminder->refresh();
        }

        return $reminder;
    }

    /**
     * «Dispensar». No Painel (`panel`), o aviso inteiro sai do Painel e da
     * faixa; na faixa (`strip`), só a faixa. O Plano continua a mostrá-lo.
     */
    public function dismiss(TrialReminderState $state, string $channel = 'panel'): TrialReminder
    {
        $reminder = $this->record($state, $this->emailDeliverable($state));
        $column = $channel === 'strip' ? 'strip_dismissed_at' : 'dismissed_at';

        if ($reminder->{$column} === null) {
            $reminder->forceFill([$column => Carbon::now()])->save();
        }

        return $reminder;
    }

    /**
     * As linhas com email ainda por tentar de um período que deixou de ter
     * avisos (aderiu, foi excluído). Um email que FALHOU fica `failed`: é a
     * prova de que não chegou, e não se apaga com um «sem email».
     */
    public function skipOutstanding(int $subscriptionId): void
    {
        TrialReminder::query()
            ->where('organization_subscription_id', $subscriptionId)
            ->where('email_status', TrialReminderEmailStatus::Pending->value)
            ->update(['email_status' => TrialReminderEmailStatus::Skipped->value, 'updated_at' => Carbon::now()]);
    }

    /**
     * O primeiro dia (AAAA-MM-DD, Lisboa) em que o mecanismo correu: o da
     * configuração, ou o do primeiro registo. Null antes de qualquer registo —
     * quem chama trata isso como «hoje» (é a primeira passagem).
     */
    public function activationDate(): ?string
    {
        $configured = config('trial.reminders.active_since');

        if (is_string($configured) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $configured) === 1) {
            return $configured;
        }

        $first = TrialReminder::query()->withoutGlobalScope('organization')->min('created_at');

        return $first === null ? null : Carbon::parse((string) $first)->setTimezone('Europe/Lisbon')->format('Y-m-d');
    }

    /** Quantas tentativas de envio, no máximo: a primeira e uma por espaçamento. */
    public static function maxAttempts(): int
    {
        return count(self::retryHours()) + 1;
    }

    /** @return list<int> horas de espera depois da 1.ª, 2.ª, … falha */
    public static function retryHours(): array
    {
        $hours = array_values(array_map('intval', (array) config('trial.reminders.email_retry_hours', [1, 4, 12])));

        return $hours === [] ? [1] : $hours;
    }

    /** Um email que falhou já pode voltar a tentar-se? (o espaçamento cresce a cada falha) */
    public static function retryDue(TrialReminder $reminder, ?Carbon $now = null): bool
    {
        if ($reminder->email_status !== TrialReminderEmailStatus::Failed || $reminder->email_failed_at === null) {
            return true;
        }

        $hours = self::retryHours();
        $wait = $hours[min(max(0, $reminder->email_attempts - 1), count($hours) - 1)];

        return ($now ?? Carbon::now())->greaterThanOrEqualTo($reminder->email_failed_at->copy()->addHours($wait));
    }

    /**
     * Reclama o envio do email: true para UMA só passagem.
     */
    public function claimEmail(TrialReminder $reminder): bool
    {
        $maxAttempts = self::maxAttempts();

        return DB::transaction(function () use ($reminder, $maxAttempts): bool {
            $locked = TrialReminder::query()->whereKey($reminder->getKey())->lockForUpdate()->first();

            if ($locked === null
                || ! in_array($locked->email_status, [TrialReminderEmailStatus::Pending, TrialReminderEmailStatus::Failed], true)
                || $locked->email_attempts >= $maxAttempts
                || ! self::retryDue($locked)) {
                return false;
            }

            // Condicional também na escrita: mesmo num motor sem bloqueio de
            // linha (SQLite), só uma das duas passagens muda o estado.
            $claimed = TrialReminder::query()
                ->whereKey($locked->getKey())
                ->where('email_status', $locked->email_status)
                ->where('email_attempts', $locked->email_attempts)
                ->update([
                    'email_status' => TrialReminderEmailStatus::Sending->value,
                    'email_attempts' => $locked->email_attempts + 1,
                    'updated_at' => Carbon::now(),
                ]);

            return $claimed === 1;
        });
    }

    public function markSent(TrialReminder $reminder): void
    {
        TrialReminder::query()->whereKey($reminder->getKey())->update([
            'email_status' => TrialReminderEmailStatus::Sent->value,
            'email_sent_at' => Carbon::now(),
            'email_failure' => null,
            'updated_at' => Carbon::now(),
        ]);
    }

    public function markFailed(TrialReminder $reminder, Throwable $exception): void
    {
        TrialReminder::query()->whereKey($reminder->getKey())->update([
            'email_status' => TrialReminderEmailStatus::Failed->value,
            'email_failed_at' => Carbon::now(),
            // Só o nome da classe: a mensagem pode trazer o endereço.
            'email_failure' => mb_substr(class_basename($exception), 0, 64),
            'updated_at' => Carbon::now(),
        ]);
    }

    /**
     * Uma etapa cujo email já não se envia (passou a vez, ou não é possível).
     * Só um email ainda por tentar: um que falhou fica `failed`.
     */
    public function markSkipped(TrialReminder $reminder): void
    {
        TrialReminder::query()
            ->whereKey($reminder->getKey())
            ->where('email_status', TrialReminderEmailStatus::Pending->value)
            ->update([
                'email_status' => TrialReminderEmailStatus::Skipped->value,
                'updated_at' => Carbon::now(),
            ]);
    }

    /** O mesmo dia civil do fim, em Lisboa? (uma mudança de hora no mesmo dia não recomeça a etapa) */
    public static function sameEndDay(CarbonInterface $recorded, ?CarbonInterface $current): bool
    {
        return $current !== null
            && $recorded->copy()->setTimezone('Europe/Lisbon')->format('Y-m-d') === $current->copy()->setTimezone('Europe/Lisbon')->format('Y-m-d');
    }

    /**
     * Pode receber email: emails ligados, conta com o endereço confirmado.
     * `$ignoringSwitches` é para o ensaio, que conta o que sairia mesmo com os
     * interruptores desligados.
     */
    public function emailDeliverable(TrialReminderState $state, bool $ignoringSwitches = false): bool
    {
        return ($ignoringSwitches || TrialNotices::emailsEnabled())
            && $state->owner !== null
            && $state->owner->hasVerifiedEmail()
            && filled($state->owner->email);
    }
}
