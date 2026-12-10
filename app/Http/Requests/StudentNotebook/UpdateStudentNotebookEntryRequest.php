<?php

namespace App\Http\Requests\StudentNotebook;

use App\Models\Student;
use App\Models\StudentNotebookEntry;
use Illuminate\Support\Facades\Gate;

/**
 * Editar um registo da caderneta pedagógica (docs/domain-model.md §10.21). A porta, por esta
 * ordem e ANTES das regras: abrir a caderneta do aluno (StudentPolicy::openStudentNotebook), o
 * registo ser deste aluno e ser do próprio (StudentNotebookEntryPolicy::update) — 404 em
 * qualquer falha, sem eco. O que o autor pode mudar sem trabalhar hoje com o aluno (só
 * estreitar a partilha) decide-o o controlador.
 */
class UpdateStudentNotebookEntryRequest extends StoreStudentNotebookEntryRequest
{
    public function authorize(): bool
    {
        /** @var Student $student */
        $student = $this->route('student');
        /** @var StudentNotebookEntry $entry */
        $entry = $this->route('studentNotebookEntry');

        Gate::authorize('openStudentNotebook', $student);
        abort_if((int) $entry->student_id !== (int) $student->getKey(), 404);
        Gate::authorize('update', $entry);

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::contentRules() + [
            'lock_version' => ['required', 'integer', 'min:0'],
        ];
    }
}
