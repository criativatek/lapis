<?php

namespace App\Actions\Accompaniments;

use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * Corrige a identificação de um aluno criado dentro de um acompanhamento (E13, D4):
 * só o pseudónimo, iniciais ou nome. O pseudónimo existe sempre; o nome nunca é
 * obrigatório.
 *
 * Passar para «só o pseudónimo» REMOVE a identidade guardada — o texto cifrado e o
 * índice cego saem com a linha —, em vez de a esvaziar. A auditoria diz só o tipo
 * escolhido, nunca o texto.
 *
 * A autorização (StudentPolicy::editIdentification) é do chamador.
 */
class UpdateStudentIdentification
{
    public function __construct(protected AuditLog $audit) {}

    public function update(Student $student, User $by, string $kind, ?string $text): void
    {
        $text = trim((string) $text);

        DB::transaction(function () use ($student, $by, $kind, $text): void {
            if ($kind === 'pseudonym' || $text === '') {
                $student->identity()->delete();
                $kind = 'pseudonym';
            } elseif ($student->identity === null) {
                $student->identity()->create(['organization_id' => $student->organization_id, 'display_name' => $text]);
            } else {
                // O índice cego acompanha o texto ao gravar (StudentIdentity::booted).
                $student->identity->update(['display_name' => $text]);
            }

            $student->unsetRelation('identity');

            $this->audit->record(
                'accompaniment.student_identification_updated',
                $student,
                causer: $by,
                summary: __('Identificação de aluno acompanhado alterada.'),
                properties: ['kind' => $kind],
            );
        });
    }
}
