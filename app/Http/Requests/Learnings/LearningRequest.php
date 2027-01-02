<?php

namespace App\Http\Requests\Learnings;

use App\Models\LearningKind;
use App\Models\LibraryEntryAlias;
use App\Models\ReportLibraryEntry;
use App\Models\Subject;
use App\Models\User;
use App\Rules\BelongsToCurrentOrganization;
use App\Services\Assessment\Descriptors\DescriptorTextGuard;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Uma aprendizagem da biblioteca pessoal, ao criar ou ao alterar: o tipo, a designação curta, o texto
 * integral (facultativo), a disciplina e o ano (facultativos, só para distinguir homónimas e ordenar o
 * seletor) e outras designações para a pesquisa. A autorização de alterar uma entrada é da política
 * (`updateLearning`), no controlador; aqui só se valida.
 *
 * A disciplina é da organização corrente (`BelongsToCurrentOrganization`, nunca um `exists:`). Um texto
 * com o nome de um aluno das turmas do autor é recusado: uma aprendizagem serve para vários alunos.
 */
class LearningRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $aliases = $this->input('aliases');

        $this->merge([
            'label' => $this->clean($this->input('label')),
            'body' => is_string($this->input('body')) ? (trim(str_replace(["\r\n", "\r"], "\n", $this->input('body'))) ?: null) : $this->input('body'),
            'grade_level' => is_string($this->input('grade_level')) ? ($this->clean($this->input('grade_level')) ?: null) : $this->input('grade_level'),
            'subject' => $this->input('subject') === '' ? null : $this->input('subject'),
            'aliases' => is_array($aliases) ? $this->distinctAliases($aliases) : ($aliases === null || $aliases === '' ? [] : $aliases),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(LearningKind::kinds())],
            'label' => ['required', 'string', 'max:'.ReportLibraryEntry::LEARNING_LABEL_MAX],
            'body' => ['nullable', 'string', 'max:'.ReportLibraryEntry::LEARNING_BODY_MAX],
            'subject' => ['nullable', 'string', new BelongsToCurrentOrganization(Subject::class, 'ulid')],
            'grade_level' => ['nullable', 'string', 'max:'.ReportLibraryEntry::LEARNING_GRADE_MAX],
            'aliases' => ['array', 'max:'.LibraryEntryAlias::PER_ENTRY_MAX],
            'aliases.*' => ['string', 'max:'.LibraryEntryAlias::TEXT_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'kind.required' => __('Escolha se é um conteúdo, uma competência ou uma aprendizagem essencial.'),
            'kind.in' => __('Escolha se é um conteúdo, uma competência ou uma aprendizagem essencial.'),
            'label.required' => __('Escreva a designação da aprendizagem.'),
            'label.max' => __('A designação tem no máximo :max caracteres: o texto completo vai na descrição.', ['max' => ReportLibraryEntry::LEARNING_LABEL_MAX]),
            'body.max' => __('A descrição tem no máximo :max caracteres.', ['max' => ReportLibraryEntry::LEARNING_BODY_MAX]),
            'grade_level.max' => __('O ano tem no máximo :max caracteres.', ['max' => ReportLibraryEntry::LEARNING_GRADE_MAX]),
            'aliases.max' => __('No máximo :max outras designações.', ['max' => LibraryEntryAlias::PER_ENTRY_MAX]),
            'aliases.*.max' => __('Cada outra designação tem no máximo :max caracteres.', ['max' => LibraryEntryAlias::TEXT_MAX]),
        ];
    }

    /**
     * @return list<\Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                /** @var User $user */
                $user = $this->user();
                $guard = app(DescriptorTextGuard::class)->remembering($user);
                $texts = ['label' => (string) $this->input('label'), 'body' => (string) $this->input('body')];

                foreach ((array) $this->input('aliases', []) as $index => $alias) {
                    $texts["aliases.{$index}"] = (string) $alias;
                }

                foreach ($texts as $field => $text) {
                    $match = $text === '' ? null : $guard->inspect($text, $user);

                    if ($match !== null && $match->strong) {
                        $validator->errors()->add($field, trans_choice(
                            '{1} O texto tem :words, que é o nome de um aluno. Uma aprendizagem serve para vários alunos: escreva-a sem nomes nem dados de alunos.|[2,*] O texto tem :words, que são nomes de alunos. Uma aprendizagem serve para vários alunos: escreva-a sem nomes nem dados de alunos.',
                            count($match->words),
                            ['words' => $match->quoted()],
                        ));
                    }
                }
            },
        ];
    }

    /**
     * @return array{kind: string, label: string, body: string|null, subject: string|null, grade_level: string|null, aliases: list<string>}
     */
    public function learning(): array
    {
        /** @var array{kind: string, label: string, body?: string|null, subject?: string|null, grade_level?: string|null, aliases?: list<string>} $data */
        $data = $this->validated();

        return [
            'kind' => $data['kind'],
            'label' => $data['label'],
            'body' => $data['body'] ?? null,
            'subject' => $data['subject'] ?? null,
            'grade_level' => $data['grade_level'] ?? null,
            'aliases' => $data['aliases'] ?? [],
        ];
    }

    /**
     * As outras designações sem repetidas (sem distinguir maiúsculas nem acentos) nem vazias. Um valor que
     * não é texto fica, para a validação o recusar.
     *
     * @param  array<array-key, mixed>  $aliases
     * @return list<mixed>
     */
    private function distinctAliases(array $aliases): array
    {
        $distinct = [];

        foreach ($aliases as $alias) {
            if (! is_string($alias)) {
                $distinct[] = $alias;

                continue;
            }

            $text = (string) $this->clean($alias);

            if ($text !== '') {
                $distinct[ReportLibraryEntry::aliasKey($text)] ??= $text;
            }
        }

        return array_values($distinct);
    }

    private function clean(mixed $value): mixed
    {
        return is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value) ?? '') : $value;
    }
}
