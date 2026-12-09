<?php

namespace App\Services\Accompaniment;

use App\Models\AcademicYear;
use App\Models\Accompaniment;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityKind;
use App\Models\TimetableActivitySessionStatus;
use App\Models\User;
use App\Services\Dashboard\ItemState;
use App\Services\Timetable\ActivitySessionWeek;
use Carbon\CarbonImmutable;

/**
 * A agenda dos APOIOS de um profissional (E13, incremento E; EE02, EE18): o que
 * tem hoje, o que ficou por registar e o que vem a seguir — lida UMA vez, da
 * mesma fonte do Horário e do Diário (`ActivitySessionWeek`: as ocorrências
 * virtuais dos blocos e as sessões que já existem), e partilhada pela «Visão
 * geral» do Acompanhamento e pela ligação discreta do Painel.
 *
 * SÓ LEITURA, E SÓ DO PRÓPRIO: lê as atividades e as sessões do utilizador e
 * nunca as de outro profissional. Nada aqui cria uma sessão.
 *
 * CADA APOIO APARECE UMA SÓ VEZ. As três listas são uma partição das linhas:
 *  - `today`: os de hoje que ainda não pedem registo (por começar, a decorrer,
 *    ou já registados);
 *  - `pending`: os previstos que já terminaram — de hoje, mais cedo, e dos dias
 *    anteriores — e continuam por registar, do mais antigo para o mais recente,
 *    dentro de uma janela limitada (os últimos 14 dias e o ano letivo em curso);
 *  - `upcoming`: os dos próximos dias que continuam previstos (uma sessão já
 *    cancelada ou reagendada não é «próxima»).
 *
 * Os dias não letivos já vêm tratados: `ActivitySessionWeek` esconde a ocorrência
 * virtual de um dia não letivo (uma sessão que já existe fica sempre), e um
 * apoio por registar num dia não letivo não é registável nem pendente.
 */
final class SupportAgenda
{
    /** Quantos dias para trás se procuram sessões por registar. */
    public const PENDING_DAYS = 14;

    /** Quantos dias à frente são «as próximas sessões». */
    public const UPCOMING_DAYS = 7;

    public function __construct(private readonly ActivitySessionWeek $week) {}

    /**
     * O utilizador tem apoios criados por si (sejam quais forem as datas)?
     */
    public function hasSupports(User $user): bool
    {
        return TimetableActivity::query()
            ->where('user_id', $user->getKey())
            ->where('kind', TimetableActivityKind::StudentSupport->value)
            ->exists();
    }

    /**
     * O utilizador acompanha alguém hoje ou tem apoios seus? É o que decide se a
     * «Visão geral» e a ligação do Painel têm conteúdo para ele.
     */
    public function hasWork(User $user): bool
    {
        return Accompaniment::query()->current()->forProfessional($user)->exists() || $this->hasSupports($user);
    }

    /**
     * Cada linha é a de `ActivitySessionPresenter` com o `state` de `ItemState`
     * (`upcoming`, `current`, `pending` ou `done`).
     *
     * @return array{today: list<array<string, mixed>>, pending: list<array<string, mixed>>, upcoming: list<array<string, mixed>>}
     */
    public function for(User $user, CarbonImmutable $now, int $upcomingDays = self::UPCOMING_DAYS): array
    {
        $today = $now->startOfDay();
        $todayKey = $today->toDateString();

        $from = $today->subDays(self::PENDING_DAYS);
        $year = AcademicYear::containing($todayKey);

        // O ano letivo em curso limita a janela: o que ficou por registar de um
        // ano anterior não é uma pendência de hoje.
        if ($year !== null) {
            $yearStart = CarbonImmutable::parse($year->starts_on->toDateString(), $today->getTimezone());
            $from = $from->greaterThan($yearStart) ? $from : $yearStart;
        }

        $rows = [];

        foreach ($this->week->between($user, $from, $today->addDays(max(0, $upcomingDays))) as $row) {
            if ($row['kind'] !== TimetableActivityKind::StudentSupport->value) {
                continue;
            }

            $startsAt = CarbonImmutable::parse((string) $row['starts_at']);
            $endsAt = CarbonImmutable::parse((string) $row['ends_at']);
            $row['state'] = ItemState::forSession((string) $row['status'], $startsAt, $endsAt, $now);

            $rows[] = $row;
        }

        $result = ['today' => [], 'pending' => [], 'upcoming' => []];

        foreach ($rows as $row) {
            $date = (string) $row['occurs_on'];
            $planned = $row['status'] === TimetableActivitySessionStatus::Planned->value;

            if ($date > $todayKey) {
                // Só o que continua previsto: cancelado ou reagendado não é «próximo».
                if ($planned) {
                    $result['upcoming'][] = $row;
                }

                continue;
            }

            if ($date === $todayKey && ! ($planned && $row['registrable'] && $row['state'] === ItemState::PENDING)) {
                $result['today'][] = $row;

                continue;
            }

            if ($planned && $row['registrable'] && $date >= $from->toDateString()) {
                $result['pending'][] = $row;
            }
        }

        return $result;
    }
}
