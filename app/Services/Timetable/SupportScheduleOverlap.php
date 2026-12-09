<?php

namespace App\Services\Timetable;

use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Os tempos de aula do PRÓPRIO professor que um apoio cobre (E13, EE08).
 *
 * É UM AVISO, nunca uma recusa: um apoio em contexto de sala coincide, por
 * natureza, com uma aula. Só olha para os tempos de aula das turmas que o
 * professor leciona — não há deteção de conflitos entre professores nem com o
 * horário de um aluno. Só conta as turmas que o professor leciona SEM ser como observador
 * (decisão do responsável do produto). A sobreposição entre duas atividades continua a ser
 * recusada pela própria validação do bloco.
 */
final class SupportScheduleOverlap
{
    /**
     * @return list<array{class: string, day_of_week: int, starts_at: string, ends_at: string}>
     */
    public function lessonsOverlapping(User $teacher, int $dayOfWeek, string $startsAt, string $endsAt, ?string $startsOn, ?string $endsOn): array
    {
        $slots = RecurringLessonSlot::query()
            ->where('day_of_week', $dayOfWeek)
            ->where('starts_at', '<', $this->seconds($endsAt))
            ->where('ends_at', '>', $this->seconds($startsAt))
            ->whereHas('schoolClass.teachers', fn (Builder $teachers) => $teachers->whereKey($teacher->getKey())->where('class_teachers.role', '!=', 'observer'))
            ->when($endsOn !== null, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->whereNull('starts_on')->orWhere('starts_on', '<=', $endsOn),
            ))
            ->when($startsOn !== null, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->whereNull('ends_on')->orWhere('ends_on', '>=', $startsOn),
            ))
            ->with('schoolClass')
            ->orderBy('starts_at')
            ->get();

        return array_values($slots->map(fn (RecurringLessonSlot $slot): array => [
            'class' => $slot->schoolClass instanceof SchoolClass ? $slot->schoolClass->label : '',
            'day_of_week' => $slot->day_of_week,
            'starts_at' => substr($slot->starts_at, 0, 5),
            'ends_at' => substr($slot->ends_at, 0, 5),
        ])->all());
    }

    /**
     * A frase do aviso (sem nomes de alunos: só turmas e horas), ou `null`.
     *
     * @param  list<array{class: string, day_of_week: int, starts_at: string, ends_at: string}>  $overlaps
     */
    public function notice(string $title, array $overlaps): ?string
    {
        if ($overlaps === []) {
            return null;
        }

        $parts = array_map(
            fn (array $overlap): string => sprintf('%s (%s–%s)', $overlap['class'], $overlap['starts_at'], $overlap['ends_at']),
            $overlaps,
        );

        return sprintf(
            '«%s» foi guardado, e coincide com uma aula tua: %s. Fica como está — um apoio em contexto de sala pode ocorrer durante a aula.',
            $title,
            implode('; ', $parts),
        );
    }

    private function seconds(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }
}
