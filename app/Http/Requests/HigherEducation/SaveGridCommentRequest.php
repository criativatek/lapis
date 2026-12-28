<?php

namespace App\Http\Requests\HigherEducation;

use App\Models\InstrumentStudentComment;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/** O comentário sobre um estudante numa grelha: os mesmos limites dos comentários do básico. */
class SaveGridCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('comment'))) {
            $this->merge(['comment' => InstrumentStudentComment::normalizeBody($this->input('comment'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'enrollment' => ['required', 'string', 'max:26'],
            'version' => ['required', 'integer', 'min:0'],
            'comment' => ['present', 'nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && InstrumentStudentComment::bodyLimitViolation($value) !== null) {
                    $fail(__('O comentário é demasiado longo.'));
                }
            }],
        ];
    }
}
