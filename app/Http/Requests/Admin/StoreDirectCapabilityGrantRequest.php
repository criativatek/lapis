<?php

namespace App\Http\Requests\Admin;

use App\Support\Entitlements\ExperimentalCapabilities;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreDirectCapabilityGrantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isPlatformAdmin() === true;
    }

    /**
     * Uma capacidade experimental (o Acompanhamento) sem duração indicada recebe a
     * indicativa, 90 dias (ExperimentalCapabilities). As restantes continuam a
     * exigir a duração.
     */
    protected function prepareForValidation(): void
    {
        $duration = $this->input('duration_days');

        if (($duration === null || $duration === '') && ExperimentalCapabilities::includesAny((array) $this->input('module_keys', []))) {
            $this->merge(['duration_days' => ExperimentalCapabilities::suggestedDays((array) $this->input('module_keys', []))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['module_keys' => ['required', 'array', 'min:1'], 'module_keys.*' => ['required', 'string', 'distinct', 'exists:modules,key'], 'duration_days' => ['required', 'integer', 'min:1', 'max:3650'], 'reason' => ['required', 'string', 'max:500', $this->notReservedForAnExperimentalArea(...)]];
    }

    /**
     * O motivo fixo de uma área experimental é o que reconhece as concessões dessa área: uma
     * atribuição manual com o mesmo motivo (mesmo com outras maiúsculas ou acentos) passaria por uma
     * delas.
     */
    private function notReservedForAnExperimentalArea(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && ExperimentalAreas::isReservedReason($value)) {
            $fail(__('Este motivo está reservado às concessões de uma área experimental. Escreva outro.'));
        }
    }
}
