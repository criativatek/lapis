<?php

namespace App\Http\Requests\Lessons;

use App\Http\Requests\Lessons\Concerns\ValidatesLessonNumber;
use App\Models\Lesson;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Editar SÓ o texto do sumário — o cartão da semana e a vista da turma.
 *
 * Aceita `content`, a versão que o ecrã viu e — opcionalmente — o número da
 * lição (0.169.0), e mais nada: notas privadas,
 * recursos, TPC e faltas têm o seu próprio ecrã, e um pedido que os trouxesse
 * (por engano ou à mão) seria ignorado em vez de os sobrescrever. A autorização
 * é a de LessonSummaryRequest.
 */
class LessonSummaryContentRequest extends FormRequest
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

        if (is_string($this->input('content'))) {
            $this->merge(['content' => trim($this->string('content')->toString())]);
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
            'summary_version' => ['required', 'integer', 'min:0'],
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
}
