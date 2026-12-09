<?php

namespace App\Services\Timetable;

use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use App\Services\Accompaniment\AccompaniedMeasures;
use Carbon\CarbonImmutable;

/**
 * O diário de intervenção, como o AUTOR o lê (E13, incremento D): a linha de
 * `ActivitySessionPresenter` — a mesma do Horário e de Aulas e Sumários — com o
 * que o diário acrescenta: modalidade, local, duração, próximos passos, o motivo
 * e o reagendamento, as medidas ligadas e uma linha por participante.
 *
 * NÃO É UM LEITOR PARA MAIS NINGUÉM. Tudo o que está aqui — sumário, próximos
 * passos, observações individuais de todos os alunos — é do autor; o que os
 * outros leem passa por `SupportStudentSlice`. Por isso recebe só linhas de
 * sessões e atividades DESSE autor.
 *
 * CONSTANTE EM CONSULTAS: carrega de uma vez as sessões (com os alunos, as
 * medidas ligadas e o reagendamento), as atividades (com os participantes) e as
 * medidas ativas de todos os alunos da lista. Uma ocorrência que ninguém
 * registou mostra os participantes dessa data, ainda sem presença.
 */
final class SupportDiaryPresenter
{
    public function __construct(private readonly AccompaniedMeasures $measures) {}

    /**
     * @param  list<array<string, mixed>>  $rows  linhas de ActivitySessionPresenter
     * @return list<array<string, mixed>>
     */
    public function enrich(User $author, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $sessionUlids = array_values(array_filter(array_map(fn (array $row): ?string => $row['session_ulid'], $rows)));
        $activityUlids = array_values(array_unique(array_filter(array_map(fn (array $row): ?string => $row['activity_ulid'], $rows))));

        $sessions = TimetableActivitySession::query()
            ->where('user_id', $author->getKey())
            ->whereIn('ulid', $sessionUlids)
            ->with(['participants.student.identity', 'interventions:id,ulid', 'rescheduledTo', 'rescheduledFrom'])
            ->get()
            ->keyBy('ulid');

        $activities = TimetableActivity::query()
            ->where('user_id', $author->getKey())
            ->whereIn('ulid', $activityUlids)
            ->with('participants.student.identity')
            ->get()
            ->keyBy('ulid');

        $plans = [];
        $studentIds = [];

        foreach ($rows as $index => $row) {
            $session = $row['session_ulid'] === null ? null : ($sessions[$row['session_ulid']] ?? null);
            $activity = $row['activity_ulid'] === null ? null : ($activities[$row['activity_ulid']] ?? null);
            $plans[$index] = $this->participantsOf($row, $session, $activity);

            foreach ($plans[$index] as $participant) {
                $studentIds[(int) $participant['student_id']] = true;
            }
        }

        $measuresByStudent = $this->measures->forStudents(array_keys($studentIds), $author);

        $result = [];

        foreach ($rows as $index => $row) {
            $session = $row['session_ulid'] === null ? null : ($sessions[$row['session_ulid']] ?? null);
            $activity = $row['activity_ulid'] === null ? null : ($activities[$row['activity_ulid']] ?? null);
            $participants = $plans[$index];

            $options = [];

            foreach ($participants as $participant) {
                foreach ($measuresByStudent[(int) $participant['student_id']] ?? [] as $measure) {
                    $options[$measure['ulid']] ??= $this->measureOption($measure);
                }
            }

            $selected = $session === null ? [] : $session->interventions->pluck('ulid')->all();

            $result[] = $row + [
                'modality' => $activity?->modality?->value,
                'modality_label' => $activity?->modality?->label(),
                'location' => $activity?->location,
                'scheduled_minutes' => $this->minutes((string) $row['start_time'], (string) $row['end_time']),
                'duration_minutes' => $session instanceof TimetableActivitySession && $session->duration_minutes !== null
                    ? $session->duration_minutes
                    : $this->minutes((string) $row['start_time'], (string) $row['end_time']),
                'next_steps' => $session?->next_steps,
                'share_next_steps' => $session instanceof TimetableActivitySession && $session->share_next_steps,
                'not_held_reason' => $session?->not_held_reason?->value,
                'not_held_reason_label' => $session?->not_held_reason?->label(),
                'rescheduled_to' => $session?->rescheduledTo === null ? null : [
                    'session_ulid' => $session->rescheduledTo->ulid,
                    'date' => $session->rescheduledTo->occurs_on->toDateString(),
                    'start_time' => substr($session->rescheduledTo->starts_at, 0, 5),
                    'end_time' => substr($session->rescheduledTo->ends_at, 0, 5),
                ],
                'rescheduled_from' => $session?->rescheduledFrom === null ? null : [
                    'date' => $session->rescheduledFrom->occurs_on->toDateString(),
                ],
                'participants' => array_map(
                    fn (array $participant): array => array_diff_key($participant, ['student_id' => true]),
                    $participants,
                ),
                'measure_options' => array_values($options),
                'measure_ulids' => array_values(array_filter($selected, fn ($ulid): bool => is_string($ulid))),
            ];
        }

        return $result;
    }

    /**
     * Os alunos desta linha: os que têm registo na sessão e, enquanto a sessão
     * ainda não se realizou, os participantes dessa data que ainda o não têm.
     *
     * @param  array<string, mixed>  $row
     * @return list<array<string, mixed>>
     */
    private function participantsOf(array $row, ?TimetableActivitySession $session, ?TimetableActivity $activity): array
    {
        $date = (string) $row['occurs_on'];
        $result = [];
        $seen = [];

        if ($session !== null) {
            foreach ($session->participants as $participant) {
                $seen[(int) $participant->student_id] = true;
                $result[] = $this->recorded($participant);
            }
        }

        $held = $session !== null && $session->status->wasHeld();

        if ($activity !== null && ! $held) {
            foreach ($activity->participants as $participant) {
                if (! $participant->isOn($date) || isset($seen[(int) $participant->student_id])) {
                    continue;
                }

                $result[] = $this->planned($participant);
            }
        }

        usort($result, fn (array $a, array $b): int => strcmp((string) $a['identification'], (string) $b['identification']));

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function recorded(TimetableActivitySessionParticipant $participant): array
    {
        return [
            'student_id' => (int) $participant->student_id,
            'student' => $participant->student->ulid,
            'identification' => $participant->student->identificationLabel(),
            'presence' => $participant->presence->value,
            'presence_label' => $participant->presence->label(),
            'observation' => $participant->observation,
            'share' => (bool) $participant->share_with_class_teachers,
            'recorded' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function planned(TimetableActivityParticipant $participant): array
    {
        return [
            'student_id' => (int) $participant->student_id,
            'student' => $participant->student->ulid,
            'identification' => $participant->student->identificationLabel(),
            'presence' => null,
            'presence_label' => null,
            'observation' => null,
            'share' => false,
            'recorded' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $measure
     * @return array{ulid: string, label: string}
     */
    private function measureOption(array $measure): array
    {
        $parts = [];

        foreach ((array) ($measure['measures'] ?? []) as $designation) {
            $parts[] = (string) $designation['label'];
        }

        if (($measure['adaptation'] ?? null) !== null) {
            $parts[] = (string) $measure['adaptation'];
        }

        return [
            'ulid' => (string) $measure['ulid'],
            'label' => ($parts === [] ? (string) __('Medida') : implode(' · ', $parts)).' — '.(string) $measure['class_label'],
        ];
    }

    private function minutes(string $start, string $end): int
    {
        return (int) CarbonImmutable::parse('2000-01-01 '.$end)->diffInMinutes(CarbonImmutable::parse('2000-01-01 '.$start), true);
    }
}
