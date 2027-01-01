<?php

namespace App\Support\Trial;

use App\Models\TrialReminderStage;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * O calendário dos avisos de fim do período experimental Pro — só datas, sem
 * base de dados, para se poder testar dia a dia.
 *
 * CONTA-SE EM DIAS CIVIS, NO FUSO DA ORGANIZAÇÃO, a partir da data EFETIVA de
 * fim (`ends_at` do período experimental, seja qual for a duração atribuída).
 * «Faltam 3 dias» quer dizer que o fim é daqui a três dias no calendário da
 * pessoa, não daqui a 72 horas: um período que acaba às 09:00 de dia 10 está a
 * «1 dia» durante todo o dia 9.
 *
 * CADA ETAPA É UMA JANELA, não um instante, e é por isso que nada se envia
 * retroativamente: em cada momento há no máximo UMA etapa em vigor, e uma
 * etapa ultrapassada nunca volta. Quem já está a meio do período quando o
 * mecanismo é ligado recebe só a etapa do momento — com 5 dias por diante, a
 * dos 7 dias (o texto diz os dias que faltam de facto); com 2, a dos 3.
 *
 *  - 7 a 4 dias antes: `seven_days`;
 *  - 3 e 2 dias antes: `three_days`;
 *  - 1 dia antes e o próprio dia, até à hora do fim: `one_day`;
 *  - depois do fim, durante `trial.reminders.ended_notice_days`: `ended`.
 */
final class TrialReminderSchedule
{
    /**
     * Dias civis entre hoje e o dia do fim, no fuso indicado. Negativo depois
     * do dia do fim.
     */
    public function daysLeft(CarbonInterface $endsAt, string $timezone, ?CarbonInterface $now = null): int
    {
        // Compara DATAS CIVIS (AAAA-MM-DD), não instantes à meia-noite: num fuso
        // em que a hora muda à meia-noite, essa meia-noite não existe.
        return $this->civilDaysBetween(
            $this->civilDate($now ?? CarbonImmutable::now(), $timezone),
            $this->civilDate($endsAt, $timezone),
        );
    }

    /** A data civil (AAAA-MM-DD) de um instante, no fuso indicado. */
    public function civilDate(CarbonInterface $at, string $timezone): string
    {
        return CarbonImmutable::instance($at)->setTimezone($timezone)->format('Y-m-d');
    }

    /** Dias entre duas datas civis, contados num calendário sem horas nem fusos. */
    public function civilDaysBetween(string $from, string $to): int
    {
        return (int) CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($to, 'UTC'), false);
    }

    /** O dia civil em que começa uma etapa (o do fim, para a etapa do fim). */
    public function stageStartDate(TrialReminderStage $stage, CarbonInterface $endsAt, string $timezone): string
    {
        return CarbonImmutable::parse($this->civilDate($endsAt, $timezone), 'UTC')
            ->subDays($stage->daysBefore())
            ->format('Y-m-d');
    }

    /**
     * A etapa começou antes do primeiro dia em que o mecanismo correu? Então o
     * seu email não sai: nada retroativo na ativação (o aviso na aplicação, esse,
     * mostra a etapa do momento).
     */
    public function startedBeforeActivation(TrialReminderStage $stage, CarbonInterface $endsAt, string $timezone, string $activationDate): bool
    {
        return $this->stageStartDate($stage, $endsAt, $timezone) < $activationDate;
    }

    /**
     * A etapa em vigor para um período experimental, ou null.
     *
     * `$naturallyEnded` diz se o período terminou e a conta está agora no Base:
     * só então há etapa «fim». Quem chama decide isso a partir das
     * subscrições; aqui só se lê o relógio.
     */
    public function stageAt(CarbonInterface $endsAt, string $timezone, bool $inForce, bool $naturallyEnded, ?CarbonInterface $now = null): ?TrialReminderStage
    {
        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now());

        if ($inForce) {
            $days = $this->daysLeft($endsAt, $timezone, $now);

            return match (true) {
                $days >= 4 && $days <= 7 => TrialReminderStage::SevenDays,
                $days >= 2 && $days <= 3 => TrialReminderStage::ThreeDays,
                $days >= 0 && $days <= 1 => TrialReminderStage::OneDay,
                default => null,
            };
        }

        if (! $naturallyEnded || $now->lessThan($endsAt)) {
            return null;
        }

        $window = CarbonImmutable::instance($endsAt)->addDays((int) config('trial.reminders.ended_notice_days', 7));

        return $now->lessThan($window) ? TrialReminderStage::Ended : null;
    }

    /**
     * Quando começa cada etapa: à meia-noite local do dia em que faltam N dias,
     * e o fim no próprio instante do fim.
     */
    public function startsAt(TrialReminderStage $stage, CarbonInterface $endsAt, string $timezone): CarbonImmutable
    {
        if ($stage === TrialReminderStage::Ended) {
            return CarbonImmutable::instance($endsAt);
        }

        // A meia-noite local do dia civil; se não existir (hora mudada à meia-noite),
        // o PHP avança para a primeira hora que existe.
        return CarbonImmutable::parse($this->stageStartDate($stage, $endsAt, $timezone).' 00:00:00', $timezone);
    }

    /**
     * A próxima etapa ainda por chegar (para o Backoffice), ou null.
     *
     * @return array{stage: TrialReminderStage, at: CarbonImmutable}|null
     */
    public function next(CarbonInterface $endsAt, string $timezone, ?CarbonInterface $now = null): ?array
    {
        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now());

        foreach (TrialReminderStage::cases() as $stage) {
            $at = $this->startsAt($stage, $endsAt, $timezone);

            if ($at->greaterThan($now)) {
                return ['stage' => $stage, 'at' => $at];
            }
        }

        return null;
    }

    /** Até quando ainda se envia o email de uma etapa: nada de emails atrasados. */
    public function emailStillTimely(TrialReminderStage $stage, CarbonInterface $endsAt, string $timezone, bool $inForce, bool $naturallyEnded, ?CarbonInterface $now = null): bool
    {
        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now());

        if ($this->stageAt($endsAt, $timezone, $inForce, $naturallyEnded, $now) !== $stage) {
            return false;
        }

        if ($stage !== TrialReminderStage::Ended) {
            return true;
        }

        return $now->lessThan(CarbonImmutable::instance($endsAt)->addHours((int) config('trial.reminders.ended_email_hours', 48)));
    }

    /** DD/MM/AAAA no fuso da organização. */
    public function date(CarbonInterface $at, string $timezone): string
    {
        return CarbonImmutable::instance($at)->setTimezone($timezone)->format('d/m/Y');
    }
}
