<?php

namespace App\Http\Requests\HigherEducation;

use App\Services\HigherEducation\StudentList\StudentListClassifier;
use App\Services\HigherEducation\StudentList\StudentListNormalizer;
use Illuminate\Foundation\Http\FormRequest;

class StoreStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * O nome e o número são validados já aparados, com o mesmo normalizador da importação por lista
     * (espaços, NBSP e BOM nas pontas): um nome só com NBSP falta, e o limite conta só o que fica gravado.
     */
    protected function prepareForValidation(): void
    {
        $normalizer = app(StudentListNormalizer::class);
        $trimmed = [];

        foreach (['name', 'number'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $value = $normalizer->trim($value);
                $trimmed[$field] = $value === '' ? null : $value;
            }
        }

        $this->merge($trimmed);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.StudentListClassifier::MAX_NAME_LENGTH],
            'number' => ['nullable', 'string', 'max:'.StudentListClassifier::MAX_NUMBER_LENGTH],
            'resolution' => ['nullable', 'in:same,other'],
        ];
    }
}
