<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\TimetableActivityKind;
use App\Models\TimetableActivityParticipant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * OS APOIOS QUE PODEM PASSAR NUMA REATRIBUIÇÃO (E13, EE19; docs/domain-model.md §10.19) — uma
 * regra, usada pelo formulário e pela ação (ReassignAccompaniment), para nunca divergirem.
 *
 * São as participações do aluno, ainda em vigor hoje ou por começar, em apoios a alunos
 * (`student_support`) DO PROFISSIONAL que sai — e só desses: nunca os apoios de outros
 * colegas, nunca outros alunos.
 *
 * O QUE O RESPONSÁVEL LÊ, no formulário: a modalidade, o dia e as horas (o que SUPPORTS_PLANNED
 * já declara como informação de organização) — nunca a designação, o local, os outros
 * participantes nem o diário. Não é um horário: é para escolher.
 */
final class ReassignableSupports
{
    private const WEEKDAYS = [1 => 'segunda-feira', 2 => 'terça-feira', 3 => 'quarta-feira', 4 => 'quinta-feira', 5 => 'sexta-feira', 6 => 'sábado', 7 => 'domingo'];

    /**
     * @return Builder<TimetableActivityParticipant>
     */
    public function query(Accompaniment $accompaniment, CarbonImmutable $today): Builder
    {
        $day = $today->toDateString();

        return TimetableActivityParticipant::query()
            ->where('student_id', $accompaniment->student_id)
            ->where(fn (Builder $open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day))
            ->whereHas('activity', fn (Builder $activities) => $activities
                ->where('user_id', $accompaniment->user_id)
                ->where('kind', TimetableActivityKind::StudentSupport->value)
                ->where(fn (Builder $open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day)));
    }

    /**
     * @return Collection<int, TimetableActivityParticipant>
     */
    public function for(Accompaniment $accompaniment, CarbonImmutable $today): Collection
    {
        return $this->query($accompaniment, $today)
            ->with('activity')
            ->orderBy('id')
            ->get()
            ->sortBy(fn (TimetableActivityParticipant $participant): string => $participant->activity->day_of_week.'|'.$participant->activity->starts_at.'|'.str_pad((string) $participant->getKey(), 12, '0', STR_PAD_LEFT))
            ->values();
    }

    /**
     * Para o formulário: o mínimo para escolher.
     *
     * @return list<array{ulid: string, modality_label: string, weekday_label: string, start_time: string, end_time: string, starts_on: string, ends_on: string|null}>
     */
    public function present(Accompaniment $accompaniment, CarbonImmutable $today): array
    {
        return array_values($this->for($accompaniment, $today)
            ->map(fn (TimetableActivityParticipant $participant): array => [
                'ulid' => $participant->ulid,
                'modality_label' => $participant->activity->modality?->label() ?? (string) __('Apoio'),
                'weekday_label' => self::WEEKDAYS[(int) $participant->activity->day_of_week] ?? '',
                'start_time' => substr($participant->activity->starts_at, 0, 5),
                'end_time' => substr($participant->activity->ends_at, 0, 5),
                'starts_on' => $participant->starts_on->toDateString(),
                'ends_on' => $participant->ends_on?->toDateString(),
            ])
            ->all());
    }
}
