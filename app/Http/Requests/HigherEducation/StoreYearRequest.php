<?php

namespace App\Http\Requests\HigherEducation;

use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreYearRequest extends FormRequest
{
    /** O tamanho da coluna `academic_years.label`. */
    public const LABEL_MAX_LENGTH = 32;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * A designação cabe na coluna (`academic_years.label`, 32 caracteres): o limite é o mesmo do
     * ano letivo da escola, e um valor maior é recusado com uma mensagem, nunca cortado nem levado
     * até à base de dados (onde, em modo estrito, seria um erro 500). O nome da instituição tem o
     * seu próprio campo e não entra na designação.
     *
     * A designação é única na organização, entre TODOS os anos (os da escola e os do superior
     * partilham a mesma tabela e o mesmo índice único). A regra é limitada à organização atual,
     * como a do ano letivo da escola, e nunca um `unique:` nu.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'label' => [
                'required', 'string', 'max:'.self::LABEL_MAX_LENGTH,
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
            'label.max' => __('A designação tem no máximo :max caracteres. O nome da instituição tem um campo próprio.'),
            'label.unique' => __('Já existe um ano letivo com esta designação nesta conta, da escola ou do Ensino Superior. Escolha outra designação.'),
        ];
    }
}
