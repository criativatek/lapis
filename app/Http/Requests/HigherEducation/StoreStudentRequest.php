<?php

namespace App\Http\Requests\HigherEducation;

use App\Services\HigherEducation\StudentList\StudentListClassifier;
use Illuminate\Foundation\Http\FormRequest;

class StoreStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.StudentListClassifier::MAX_NAME_LENGTH],
            'number' => ['nullable', 'string', 'max:'.StudentListClassifier::MAX_NUMBER_LENGTH],
        ];
    }
}
