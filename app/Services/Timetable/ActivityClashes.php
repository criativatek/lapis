<?php

namespace App\Services\Timetable;

use App\Models\TimetableActivity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Duas atividades do MESMO professor não se pisam: mesmo dia, horas que se
 * cruzam e vigências que se cruzam. É a regra que o pedido do bloco sempre
 * aplicou, escrita uma vez para que criar, editar, copiar e mover (0.276.0) a
 * partilhem. Contra aulas não se verifica nada: isso é um aviso, e vive em
 * `SupportScheduleOverlap`.
 */
final class ActivityClashes
{
    /**
     * @param  string  $startsAt  `H:i`
     * @param  string  $endsAt  `H:i`
     * @param  string|null  $startsOn  `Y-m-d`, `null` = aberto
     * @param  string|null  $endsOn  `Y-m-d`, `null` = aberto
     * @param  int|null  $ignoring  a atividade que se está a editar ou a mover
     */
    public function find(User $teacher, int $dayOfWeek, string $startsAt, string $endsAt, ?string $startsOn, ?string $endsOn, ?int $ignoring = null): ?TimetableActivity
    {
        return TimetableActivity::query()
            ->where('user_id', $teacher->getKey())
            ->where('day_of_week', $dayOfWeek)
            ->when($ignoring !== null, fn (Builder $query) => $query->whereKeyNot($ignoring))
            ->where('starts_at', '<', $endsAt.':00')
            ->where('ends_at', '>', $startsAt.':00')
            ->when($endsOn !== null, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->whereNull('starts_on')->orWhere('starts_on', '<=', $endsOn),
            ))
            ->when($startsOn !== null, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->whereNull('ends_on')->orWhere('ends_on', '>=', $startsOn),
            ))
            ->first();
    }

    public function message(TimetableActivity $clash): string
    {
        return __('Já tens a atividade «:title» (:start–:end) neste dia, em vigor no mesmo período.', [
            'title' => $clash->title,
            'start' => substr($clash->starts_at, 0, 5),
            'end' => substr($clash->ends_at, 0, 5),
        ]);
    }
}
