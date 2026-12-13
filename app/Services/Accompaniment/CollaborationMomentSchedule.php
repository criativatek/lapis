<?php

namespace App\Services\Accompaniment;

use App\Models\Lesson;
use App\Models\SchoolClass;
use App\Models\TimetableActivityKind;
use App\Models\User;
use App\Services\Lessons\ScheduleOccurrences;
use App\Services\Timetable\ActivityOccurrences;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonImmutable;

/**
 * O HORÁRIO DE QUEM RECEBE, SÓ PARA SI (decisão E14-3; docs/domain-model.md §10.23).
 *
 * Quando um pedido de colaboração tem um MOMENTO (o dia e, se indicado, o intervalo de horas),
 * quem o recebe vê se tem aula ou outra atividade do seu horário nesse momento — UM AVISO,
 * NUNCA UMA RECUSA. A leitura é do horário DE QUEM LÊ, e de mais ninguém: quem pede nunca
 * vê o horário de quem recebe (uma leitura nova entre profissionais não está aprovada), e
 * esta classe só é chamada para o próprio.
 *
 * As mesmas fontes que o Painel já junta: as aulas materializadas das turmas que leciona sem
 * ser observador, as ocorrências do horário que ainda ninguém abriu (`ScheduleOccurrences`,
 * que respeita a vigência e os dias não letivos), e as ocorrências das «outras atividades»
 * (`ActivityOccurrences`; o apoio a alunos é uma delas). Só a turma ou a espécie da atividade
 * e as horas — nunca o título livre de uma atividade nem nomes de alunos.
 *
 * Só leitura: nada é criado, nem uma aula por materializar.
 */
final class CollaborationMomentSchedule
{
    public function __construct(
        private readonly ScheduleOccurrences $schedule,
        private readonly ActivityOccurrences $activities,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * O que o utilizador tem no seu horário no momento dado. Sem horas, o dia inteiro.
     *
     * @return list<array{kind: 'lesson'|'activity', label: string, starts_at: string, ends_at: string}>
     */
    public function busy(User $user, string $date, ?string $startsAt, ?string $endsAt): array
    {
        $from = $startsAt ?? '00:00';
        $to = $endsAt ?? '23:59';
        $overlaps = fn (string $start, string $end): bool => $start < $to && $end > $from;
        $items = [];

        if ($this->entitlements->canRead('lessons')) {
            foreach ($this->lessonsOn($user, $date) as $lesson) {
                if ($overlaps($lesson['starts_at'], $lesson['ends_at'])) {
                    $items[] = $lesson;
                }
            }
        }

        if ($this->entitlements->canRead('lessons') || $this->entitlements->canRead('accompaniment')) {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'Europe/Lisbon');

            foreach ($day === false ? [] : $this->activities->between($user, $day, $day) as $occurrence) {
                $activity = $occurrence['activity'];
                $start = substr($activity->starts_at, 0, 5);
                $end = substr($activity->ends_at, 0, 5);

                if ($overlaps($start, $end)) {
                    $items[] = [
                        'kind' => 'activity',
                        'label' => $activity->kind instanceof TimetableActivityKind ? $activity->kind->label() : (string) __('Atividade'),
                        'starts_at' => $start,
                        'ends_at' => $end,
                    ];
                }
            }
        }

        usort($items, fn (array $a, array $b): int => [$a['starts_at'], $a['label']] <=> [$b['starts_at'], $b['label']]);

        return $items;
    }

    /**
     * As horas da primeira aula de uma turma num dia (a aula materializada, ou a ocorrência do
     * horário) — para propor o intervalo de um pedido que parte de um elemento de avaliação dessa
     * turma. Lidas para quem pede, que leciona a turma. Nulas se nesse dia não houver aula.
     *
     * @return array{starts_at: string, ends_at: string}|null
     */
    public function classTimeOn(SchoolClass $class, string $date): ?array
    {
        $first = $this->classLessonsOn($class, $date)[0] ?? null;

        return $first === null ? null : ['starts_at' => $first['starts_at'], 'ends_at' => $first['ends_at']];
    }

    /**
     * @return list<array{kind: 'lesson', label: string, starts_at: string, ends_at: string}>
     */
    private function lessonsOn(User $user, string $date): array
    {
        $classes = SchoolClass::query()
            ->notArchived()
            ->whereHas('teachers', fn ($teachers) => $teachers->whereKey($user->getKey())->where('class_teachers.role', '!=', 'observer'))
            ->orderBy('label')
            ->get();

        $items = [];

        foreach ($classes as $class) {
            foreach ($this->classLessonsOn($class, $date) as $lesson) {
                $items[] = $lesson;
            }
        }

        return $items;
    }

    /**
     * As aulas de uma turma num dia: as materializadas e as ocorrências do horário que ainda
     * não têm aula (a mesma correspondência do Painel: a mesma hora de início).
     *
     * @return list<array{kind: 'lesson', label: string, starts_at: string, ends_at: string}>
     */
    private function classLessonsOn(SchoolClass $class, string $date): array
    {
        $label = (string) __('Aula :class', ['class' => $class->label]);
        $items = [];
        $taken = [];

        $lessons = Lesson::query()
            ->where('class_id', $class->getKey())
            ->whereDate('starts_at', $date)
            ->orderBy('starts_at')
            ->get();

        foreach ($lessons as $lesson) {
            $start = $lesson->starts_at->format('H:i');
            $taken[$start] = true;
            $items[] = [
                'kind' => 'lesson',
                'label' => $label,
                'starts_at' => $start,
                'ends_at' => ($lesson->ends_at ?? $lesson->starts_at->copy()->addMinutes(50))->format('H:i'),
            ];
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'Europe/Lisbon');

        foreach ($day === false ? [] : $this->schedule->between($class, $day, $day, anyAudience: true) as $occurrence) {
            $start = $occurrence['starts_at']->format('H:i');

            if (isset($taken[$start])) {
                continue;
            }

            $taken[$start] = true;
            $items[] = [
                'kind' => 'lesson',
                'label' => $label,
                'starts_at' => $start,
                'ends_at' => $occurrence['ends_at']->format('H:i'),
            ];
        }

        usort($items, fn (array $a, array $b): int => $a['starts_at'] <=> $b['starts_at']);

        return $items;
    }
}
