<?php

namespace App\Http\Requests\HigherEducation;

use App\Models\EducationLevel;
use App\Support\HigherEducation\InstitutionKey;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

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
     * A designação é única por (nível, instituição, designação): dentro do Ensino Superior, a mesma
     * instituição (a chave normalizada, ver `InstitutionKey`) não repete a designação; outra
     * instituição pode usá-la, e a escola nunca colide com o superior. A regra é limitada à
     * organização atual e ao nível, e nunca um `unique:` nu.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'label' => [
                'required', 'string', 'max:'.self::LABEL_MAX_LENGTH,
                $this->uniqueLabelRule(),
            ],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after:starts_on'],
            'institution_name' => ['nullable', 'string', 'max:160'],
        ];
    }

    protected function uniqueLabelRule(): Unique
    {
        return Rule::unique('academic_years', 'label')
            ->where('organization_id', app(CurrentOrganization::class)->id())
            ->where('education_level', EducationLevel::Higher->value)
            ->where('institution_key', InstitutionKey::from($this->input('institution_name')));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'label.max' => __('A designação tem no máximo :max caracteres. O nome da instituição tem um campo próprio.'),
            'label.unique' => __('Já existe um ano letivo do Ensino Superior com esta designação para esta instituição. Escolha outra designação ou indique outra instituição.'),
        ];
    }
}
