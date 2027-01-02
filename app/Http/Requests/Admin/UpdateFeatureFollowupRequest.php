<?php

namespace App\Http\Requests\Admin;

use App\Models\FeatureFollowup;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * O acompanhamento manual de uma funcionalidade. `authorize()` é verdadeiro porque a rota já passa
 * por `platform-admin`.
 */
class UpdateFeatureFollowupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'decision_state' => ['required', Rule::in(array_keys(FeatureFollowup::DECISIONS))],
            'reason_category' => ['nullable', Rule::in(array_keys(FeatureFollowup::REASONS))],
            // Suspender ou abandonar é uma decisão explícita: pede a justificação.
            'reason' => ['nullable', 'required_if:decision_state,suspended,abandoned', 'string', 'max:1000'],
            'owner_label' => ['nullable', 'string', 'max:120'],
            'priority' => ['nullable', Rule::in(array_keys(FeatureFollowup::PRIORITIES))],
            'next_step' => ['nullable', 'string', 'max:500'],
            'review_on' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reason.required_if' => 'Para suspender ou abandonar, escreva a justificação.',
            'review_on.date_format' => 'Indique a data de reapreciação completa.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'decision_state' => 'situação',
            'reason_category' => 'tipo de motivo',
            'reason' => 'justificação',
            'owner_label' => 'responsável',
            'priority' => 'prioridade',
            'next_step' => 'próximo passo',
            'review_on' => 'data de reapreciação',
            'notes' => 'notas',
        ];
    }
}
