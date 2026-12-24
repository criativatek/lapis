<?php

namespace App\Http\Requests\HigherEducation\Concerns;

/**
 * Os campos comuns da pré-visualização e da confirmação de uma lista colada.
 *
 * O texto colado lê-se do corpo JSON TAL COMO FOI ENVIADO: o middleware de
 * aparar espaços tiraria a tabulação inicial de uma primeira linha sem a
 * primeira coluna, e com ela deslocava as colunas todas.
 */
trait ReadsPastedStudentList
{
    /**
     * @return array<string, mixed>
     */
    protected function listRules(): array
    {
        return [
            'text' => ['required', 'string'],
            'column_roles' => ['nullable', 'array', 'max:60'],
            'column_roles.*' => ['required', 'string', 'in:name,number,ignore'],
            'first_row_is_header' => ['nullable', 'boolean'],
            'decisions' => ['nullable', 'array', 'max:600'],
            'decisions.*' => ['array'],
            'decisions.*.confirm_association' => ['nullable', 'boolean'],
            'decisions.*.is_other_person' => ['nullable', 'boolean'],
            'decisions.*.is_same_enrolled' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function listMessages(): array
    {
        return [
            'text.required' => 'Cole a lista de estudantes.',
            'column_roles.*.in' => 'Papel de coluna desconhecido.',
            'decisions.*.array' => 'Decisão inválida.',
        ];
    }

    public function pastedText(): string
    {
        if ($this->isJson()) {
            $raw = json_decode($this->getContent(), true);
            if (is_array($raw) && is_string($raw['text'] ?? null)) {
                return $raw['text'];
            }
        }

        return (string) $this->input('text', '');
    }

    /** @return list<string>|null */
    public function columnRoles(): ?array
    {
        $roles = $this->validated('column_roles');

        return is_array($roles) ? array_values($roles) : null;
    }

    public function firstRowIsHeader(): ?bool
    {
        $value = $this->validated('first_row_is_header');

        return $value === null ? null : (bool) $value;
    }

    /** @return array<int|string, array<string, mixed>> */
    public function decisions(): array
    {
        return $this->validated('decisions') ?? [];
    }
}
