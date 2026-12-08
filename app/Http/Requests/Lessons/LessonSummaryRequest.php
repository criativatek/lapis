<?php

namespace App\Http\Requests\Lessons;

use App\Http\Requests\Lessons\Concerns\ValidatesLessonNumber;
use App\Models\Lesson;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class LessonSummaryRequest extends FormRequest
{
    use ValidatesLessonNumber;

    public function authorize(): bool|Response
    {
        $lesson = $this->route('lesson');

        return $lesson instanceof Lesson && $this->user() !== null
            ? Gate::forUser($this->user())->inspect('update', $lesson)
            : false;
    }

    protected function prepareForValidation(): void
    {
        $this->blankNumberFieldsToNull(['lesson_number', 'lesson_number_end']);

        foreach (['content', 'private_notes', 'resources', 'homework'] as $field) {
            if (! is_string($this->input($field))) {
                continue;
            }

            $value = trim($this->string($field)->toString());
            $this->merge([$field => $field === 'content' || $value !== '' ? $value : null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // A caixa vazia só é recusada numa aula lecionada (0.194.2): numa
            // aula aberta é «limpar» — ver SaveLessonSummary::clearContent().
            'content' => [Rule::requiredIf(fn (): bool => $this->lessonIsTaught()), 'nullable', 'string', 'max:16000'],
            'private_notes' => ['nullable', 'string', 'max:16000'],
            'resources' => ['nullable', 'string', 'max:16000'],
            'homework' => ['nullable', 'string', 'max:16000'],
            // A versão do sumário que a página viu ao abrir: sem ela, uma
            // página antiga gravava por cima de um texto mais novo sem aviso.
            'summary_version' => ['required', 'integer', 'min:0'],
            'absent' => ['sometimes', 'array', 'max:200'],
            'absent.*' => ['string', 'ulid', 'distinct'],
            // O número da lição indicado pelo professor (0.169.0): tudo
            // opcional. Sem nenhuma destas chaves a numeração não se toca.
            ...$this->lessonNumberRules('lesson_number', 'lesson_number_end'),
            'lesson_number_automatic' => ['sometimes', 'boolean'],
            'lesson_number_confirmation' => ['nullable', 'string', 'max:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'content.required' => __('Escreve o sumário desta aula.'),
            ...$this->lessonNumberMessages('lesson_number', 'lesson_number_end'),
        ];
    }

    private function lessonIsTaught(): bool
    {
        $lesson = $this->route('lesson');

        return $lesson instanceof Lesson && $lesson->isTaught();
    }

    /**
     * @return list<string>|null
     */
    public function absentStudentUlids(): ?array
    {
        if (! $this->has('absent')) {
            return null;
        }

        /** @var list<string> $ulids */
        $ulids = $this->validated('absent', []);

        return $ulids;
    }
}
