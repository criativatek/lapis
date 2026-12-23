<?php

namespace App\Http\Requests\HigherEducation;

use App\Http\Requests\HigherEducation\Concerns\ReadsPastedStudentList;
use Illuminate\Foundation\Http\FormRequest;

class PreviewStudentListRequest extends FormRequest
{
    use ReadsPastedStudentList;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->listRules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->listMessages();
    }
}
