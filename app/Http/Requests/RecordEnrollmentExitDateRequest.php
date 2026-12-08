<?php

namespace App\Http\Requests;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * The date a student left the class (E09). A fact, not an exception: no
 * justification, but the same door as the exceptions
 * (`grantEnrollmentExceptions` on the class), because it decides whether the
 * scores of older assessments may still be entered.
 */
class RecordEnrollmentExitDateRequest extends FormRequest
{
    public function authorize(): bool|Response
    {
        $class = $this->route('class');

        // `inspect` devolve a razão («turma arquivada…») que o 403 então mostra.
        return $class instanceof SchoolClass && $this->user() !== null
            ? Gate::forUser($this->user())->inspect('grantEnrollmentExceptions', $class)
            : false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        $enrollment = $this->route('enrollment');

        return [
            'left_on' => array_values(array_filter([
                'required',
                'date',
                // Never before the student joined, never in the future: the date
                // is a fact about the past, and `today` is the application's
                // own timezone.
                $enrollment instanceof Enrollment ? 'after_or_equal:'.$enrollment->enrolled_on->toDateString() : null,
                'before_or_equal:today',
            ])),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'left_on.required' => 'Indique a data de saída.',
            'left_on.date' => 'Indique uma data válida.',
            'left_on.after_or_equal' => 'A data de saída não pode ser anterior à entrada do aluno na turma.',
            'left_on.before_or_equal' => 'A data de saída não pode ser futura.',
        ];
    }
}
