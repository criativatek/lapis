<?php

namespace App\Http\Requests\Timetable;

use App\Models\TimetableActivity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Mover ou copiar uma «outra atividade» para outro dia e hora (0.276.0): o
 * arrastar da grelha, o «Mover…» e o «Copiar» + «Colar aqui» chegam todos aqui.
 *
 * Só o dono: a política responde 404 a quem não é (nem a existência se
 * confirma). A data de aplicação é OPCIONAL, nunca no passado — o que já
 * aconteceu não se reescreve — e por omissão é hoje.
 */
class PlaceTimetableActivityRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $activity = $this->route('timetableActivity');

        if ($user === null || ! $activity instanceof TimetableActivity) {
            return false;
        }

        Gate::forUser($user)->authorize('update', $activity);

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'day_of_week' => ['required', 'integer', 'between:1,7'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
            'effective_from' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'day_of_week' => 'dia',
            'starts_at' => 'início',
            'ends_at' => 'fim',
            'effective_from' => 'a partir de',
        ];
    }

    public function effectiveFrom(): ?string
    {
        $date = $this->validated('effective_from');

        return is_string($date) && $date !== '' ? $date : null;
    }

    /**
     * @return array{day_of_week: int, starts_at: string, ends_at: string}
     */
    public function target(): array
    {
        return [
            'day_of_week' => (int) $this->validated('day_of_week'),
            'starts_at' => (string) $this->validated('starts_at'),
            'ends_at' => (string) $this->validated('ends_at'),
        ];
    }
}
