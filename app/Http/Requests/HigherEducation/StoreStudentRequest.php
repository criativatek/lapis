<?php

namespace App\Http\Requests\HigherEducation;

use Illuminate\Foundation\Http\FormRequest;

class StoreStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:120'], 'number' => ['nullable', 'string', 'max:30']];
    }
}
