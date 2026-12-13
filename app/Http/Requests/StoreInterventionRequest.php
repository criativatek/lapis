<?php

namespace App\Http\Requests;

use App\Support\Interventions\CataloguePick;
use Illuminate\Foundation\Http\FormRequest;

class StoreInterventionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('intervention_types') && $this->filled('intervention_type')) {
            $this->merge(['intervention_types' => [$this->input('intervention_type')]]);
            ($this->isJson() ? $this->json() : $this->request)->remove('intervention_type');
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'intervention_types' => ['required', 'array', 'min:1', 'max:10'],
            // A pedagogical type, or an entry for a measure or adaptation no
            // type stands for (CataloguePick). Whether the wording of the date
            // names it is checked with the rest of the payload.
            'intervention_types.*' => ['required', 'string', 'distinct', function (string $attribute, mixed $value, \Closure $fail): void {
                if (CataloguePick::tryFrom($value) === null) {
                    $fail(__('validation.enum', ['attribute' => __('tipo')]));
                }
            }],
        ];
    }
}
