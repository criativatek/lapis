<?php

namespace App\Actions\Timetable;

use App\Models\Accompaniment;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\User;

/**
 * Fecha os apoios com participantes de um profissional que deixa de poder
 * escrever na organização (E13, D8): sai, é removido, ou a conta encerra.
 *
 * FECHAR NÃO É APAGAR. A vigência do apoio acaba hoje (`ends_on`), os
 * participantes saem com ele e as sessões que já têm registos ficam como
 * história da instituição, com a autoria original. Só as sessões ainda vazias
 * posteriores ao fim saem — como acontece ao eliminar o bloco.
 *
 * Corre sem âmbito de organização de propósito (um encerramento de conta
 * atravessa organizações): o filtro por utilizador, e opcionalmente por
 * organização, é explícito. Um apoio sem participantes não é «um apoio com
 * alunos» e não se toca: continua a ser o horário pessoal de quem sai.
 */
final class CloseMemberSupports
{
    /**
     * @return int quantos apoios foram fechados
     */
    public function forMember(User $user, ?int $organizationId = null): int
    {
        $withParticipants = TimetableActivityParticipant::withoutGlobalScope('organization')
            ->select('timetable_activity_id')
            ->distinct();

        $activities = TimetableActivity::withoutGlobalScope('organization')
            ->where('user_id', $user->getKey())
            ->when($organizationId !== null, fn ($query) => $query->where('organization_id', $organizationId))
            ->whereIn('id', $withParticipants)
            ->get();

        $closed = 0;

        foreach ($activities as $activity) {
            // O dia LOCAL da organização do apoio (a fonte única de «hoje»), nunca o do servidor.
            $endsOn = Accompaniment::todayFor((int) $activity->organization_id)->toDateString();

            if ($activity->starts_on !== null && $activity->starts_on->toDateString() > $endsOn) {
                $endsOn = $activity->starts_on->toDateString();
            }

            if ($activity->ends_on === null || $activity->ends_on->toDateString() > $endsOn) {
                $activity->forceFill(['ends_on' => $endsOn])->save();
                $closed++;
            }

            $participants = TimetableActivityParticipant::withoutGlobalScope('organization')
                ->where('timetable_activity_id', $activity->getKey())
                ->get();

            foreach ($participants as $participant) {
                $limit = $endsOn < $participant->starts_on->toDateString() ? $participant->starts_on->toDateString() : $endsOn;

                if ($participant->ends_on === null || $participant->ends_on->toDateString() > $limit) {
                    $participant->forceFill(['ends_on' => $limit])->save();
                }
            }

            TimetableActivitySession::withoutGlobalScope('organization')
                ->where('timetable_activity_id', $activity->getKey())
                ->withoutRecords()
                ->whereDate('occurs_on', '>', $endsOn)
                ->delete();
        }

        return $closed;
    }
}
