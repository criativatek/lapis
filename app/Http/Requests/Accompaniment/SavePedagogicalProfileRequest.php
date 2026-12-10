<?php

namespace App\Http\Requests\Accompaniment;

use App\Models\ExternalActivityKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A forma de uma gravação do perfil pedagógico (docs/domain-model.md §10.20). A
 * autorização é da política (StudentPolicy::keepPedagogicalProfile), pedida em `authorize`
 * antes das regras — um pedido de quem não tem relação com o aluno é um 404, nunca um erro
 * de validação que confirmasse que o aluno existe.
 *
 * O TIPO DE ATIVIDADE só aceita `extracurricular`: terapias e intervenções técnicas não se
 * registam (o tipo reservado `technical_intervention` recusa-se aqui e no CHECK da base).
 */
class SavePedagogicalProfileRequest extends FormRequest
{
    public const MAX_ACTIVITIES = 12;

    /**
     * A porta ANTES da validação: quem não tem relação com o aluno recebe 404 (a política),
     * nunca os erros de um formulário.
     */
    public function authorize(): bool
    {
        Gate::authorize('keepPedagogicalProfile', $this->route('student'));

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'interests' => ['nullable', 'string', 'max:2000'],
            'strengths' => ['nullable', 'string', 'max:2000'],
            'activities' => ['nullable', 'array', 'max:'.self::MAX_ACTIVITIES],
            'activities.*' => ['array'],
            'activities.*.ulid' => ['nullable', 'string', 'max:26'],
            'activities.*.kind' => ['nullable', 'string', Rule::enum(ExternalActivityKind::class)],
            'activities.*.label' => ['required', 'string', 'max:120'],
            'activities.*.weekday' => ['nullable', 'integer', 'between:1,7'],
            'activities.*.starts_at' => ['nullable', 'date_format:H:i'],
            'activities.*.ends_at' => ['nullable', 'date_format:H:i'],
            'activities.*.note' => ['nullable', 'string', 'max:300'],
            'lock_version' => ['required', 'integer', 'min:0'],
        ];
    }

    /**
     * As horas vêm juntas, com o dia, e o fim depois do início.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $activities = $this->input('activities');

                if (! is_array($activities)) {
                    return;
                }

                foreach ($activities as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $startsAt = is_string($row['starts_at'] ?? null) ? $row['starts_at'] : null;
                    $endsAt = is_string($row['ends_at'] ?? null) ? $row['ends_at'] : null;
                    $weekday = $row['weekday'] ?? null;

                    if (($startsAt === null) !== ($endsAt === null)) {
                        $validator->errors()->add("activities.{$index}.ends_at", (string) __('Indique a hora de início e a hora de fim, ou nenhuma.'));

                        continue;
                    }

                    if ($startsAt !== null && ($weekday === null || $weekday === '')) {
                        $validator->errors()->add("activities.{$index}.weekday", (string) __('Com horas, indique também o dia da semana.'));
                    }

                    if ($startsAt !== null && $endsAt !== null && preg_match('/^\d{2}:\d{2}$/', $startsAt) === 1 && preg_match('/^\d{2}:\d{2}$/', $endsAt) === 1 && $endsAt <= $startsAt) {
                        $validator->errors()->add("activities.{$index}.ends_at", (string) __('A hora de fim tem de ser depois da hora de início.'));
                    }
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'activities.max' => (string) __('No máximo :max atividades.'),
            'activities.*.kind.enum' => (string) __('Só se registam atividades extraescolares. Terapias e intervenções técnicas não se registam aqui.'),
            'activities.*.label.required' => (string) __('Indique a atividade.'),
            'activities.*.label.max' => (string) __('O nome da atividade tem no máximo :max caracteres.'),
            'activities.*.weekday.between' => (string) __('Escolha um dia da semana.'),
            'activities.*.starts_at.date_format' => (string) __('Indique a hora no formato HH:MM.'),
            'activities.*.ends_at.date_format' => (string) __('Indique a hora no formato HH:MM.'),
            'activities.*.note.max' => (string) __('A nota tem no máximo :max caracteres.'),
            'lock_version.required' => (string) __('Recarregue a página e tente outra vez.'),
            'lock_version.integer' => (string) __('Recarregue a página e tente outra vez.'),
            'lock_version.min' => (string) __('Recarregue a página e tente outra vez.'),
        ];
    }
}
