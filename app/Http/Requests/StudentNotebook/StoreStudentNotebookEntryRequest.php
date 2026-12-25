<?php

namespace App\Http\Requests\StudentNotebook;

use App\Models\StudentNotebookEntry;
use App\Models\StudentNotebookEntryKind;
use App\Models\StudentNotebookScope;
use App\Services\Accompaniment\StudentNotebookReader;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Um registo novo na caderneta pedagógica (docs/domain-model.md §10.22). A autorização é da
 * política (StudentPolicy::writeStudentNotebook), pedida em `authorize` ANTES das regras: um
 * pedido de quem não trabalha hoje com o aluno é um 404, nunca um erro de validação que
 * confirmasse que o aluno existe.
 *
 * A data é a do acontecimento: por omissão hoje (o hoje da organização), editável, nunca no
 * futuro. O contexto é um dos contextos autorizados de quem escreve (o controlador resolve-o).
 */
class StoreStudentNotebookEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('writeStudentNotebook', $this->route('student'));

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::contentRules();
    }

    /**
     * As regras do conteúdo, as mesmas na criação e na edição.
     *
     * @return array<string, mixed>
     */
    public static function contentRules(): array
    {
        $today = app(StudentNotebookReader::class)->today();

        return [
            'kind' => ['required', 'string', Rule::enum(StudentNotebookEntryKind::class)],
            'body' => ['required', 'string', 'max:'.StudentNotebookEntry::BODY_MAX_LENGTH],
            'occurred_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.$today],
            'context' => ['required', 'string', 'max:40'],
            'scope' => ['required', 'string', Rule::enum(StudentNotebookScope::class)],
        ];
    }

    /**
     * Um texto só com espaços é vazio (os invisíveis incluídos).
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $body = $this->input('body');

                if (is_string($body) && self::isBlank($body)) {
                    $validator->errors()->add('body', (string) __('Falta escrever o que foi observado.'));
                }
            },
        ];
    }

    public static function isBlank(string $body): bool
    {
        $visible = preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', $body);

        return $visible === null || $visible === '';
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::contentMessages();
    }

    /**
     * @return array<string, string>
     */
    public static function contentMessages(): array
    {
        return [
            'kind.required' => (string) __('É preciso escolher o tipo de registo.'),
            'kind.enum' => (string) __('É preciso escolher o tipo de registo.'),
            'body.required' => (string) __('Falta escrever o que foi observado.'),
            'body.max' => (string) __('O registo tem no máximo :max carateres.'),
            'occurred_on.required' => (string) __('Falta indicar a data.'),
            'occurred_on.date_format' => (string) __('Falta indicar a data.'),
            'occurred_on.before_or_equal' => (string) __('A data não pode ser no futuro.'),
            'occurred_on.after_or_equal' => (string) __('A data indicada não é válida.'),
            'scope.required' => (string) __('É preciso escolher com quem partilhar.'),
            'scope.enum' => (string) __('É preciso escolher com quem partilhar.'),
        ];
    }
}
