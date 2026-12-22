<?php

namespace App\Http\Requests\HigherEducation;

use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreYearRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * A designação é única na organização, entre TODOS os anos (os da escola e os do superior
     * partilham a mesma tabela e o mesmo índice único): sem esta regra, repetir o nome de um ano
     * da escola acabava num erro de base de dados. A regra é limitada à organização atual, como a
     * do ano letivo da escola, e nunca um `unique:` nu.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'label' => [
                'required', 'string', 'max:64',
                Rule::unique('academic_years', 'label')->where('organization_id', app(CurrentOrganization::class)->id()),
            ],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after:starts_on'],
            'institution_name' => ['nullable', 'string', 'max:160'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'label.unique' => __('Já existe um ano letivo com esta designação. Acrescente a instituição, por exemplo «2026/2027 · Politécnico».'),
        ];
    }
}
