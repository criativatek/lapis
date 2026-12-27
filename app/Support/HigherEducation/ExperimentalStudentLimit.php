<?php

namespace App\Support\HigherEducation;

use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * O limite próprio do ensino superior na fase experimental: quantos estudantes distintos, com
 * inscrição ativa em unidades curriculares de anos por encerrar, cabem numa organização.
 *
 * EXCLUSÃO SEMPRE; LIMITE PRÓPRIO SÓ NA ATIVAÇÃO AUTÓNOMA. Os estudantes do superior ficam
 * fora do limite de alunos do plano em todas as organizações (C01-S); este limite aplica-se só a
 * quem tem o superior por ativação autónoma — o acesso dado pela administração não ganha um
 * limite novo. Não depende da chave. Configurável (0 = sem limite); não altera planos.
 */
final class ExperimentalStudentLimit
{
    /**
     * A chamar antes de uma inscrição numa unidade curricular passar a ativa, dentro da
     * transação que a grava.
     *
     * @throws ValidationException
     */
    public function assertRoom(SchoolClass $class, ?int $studentId = null): void
    {
        $limit = $this->limit();

        if ($limit <= 0 || ! $class->academicYear?->isHigherEducation()) {
            return;
        }

        // O bloqueio da organização serializa duas inscrições em simultâneo. As contagens são
        // leituras BLOQUEANTES: em MySQL, uma leitura comum veria a fotografia do início da
        // transação e não o que a outra acabou de gravar.
        Organization::query()->whereKey($class->organization_id)->lockForUpdate()->firstOrFail();

        if (! Activation::accessIsSelfService((int) $class->organization_id)) {
            return;
        }

        $students = $this->activeStudents((int) $class->organization_id)->lockForUpdate()->pluck('student_id')->unique();

        // Quem já está noutra unidade curricular não conta duas vezes.
        if (($studentId !== null && $students->contains($studentId)) || $students->count() < $limit) {
            return;
        }

        throw ValidationException::withMessages(['limit' => __(
            'Atingiu o limite de :limit estudantes do ensino superior na fase experimental. Os dados existentes são mantidos.',
            ['limit' => $limit],
        )]);
    }

    /**
     * Para a pré-visualização: o que dizer quando uma lista não cabe inteira (a confirmação é
     * atómica e recusaria tudo). `null` quando cabe.
     *
     * @param  list<int>  $existingStudentIds  fichas já existentes que a lista vai inscrever
     */
    public function shortage(SchoolClass $class, int $newStudents, array $existingStudentIds): ?string
    {
        $limit = $this->limit();

        if ($limit <= 0 || ! $class->academicYear?->isHigherEducation()
            || ! Activation::accessIsSelfService((int) $class->organization_id)) {
            return null;
        }

        $students = $this->activeStudents((int) $class->organization_id);
        $current = (clone $students)->distinct()->count('student_id');
        $alreadyCounted = $existingStudentIds === [] ? 0
            : (clone $students)->whereIn('student_id', $existingStudentIds)->distinct()->count('student_id');
        $adding = $newStudents + count(array_unique($existingStudentIds)) - $alreadyCounted;
        $room = max(0, $limit - $current);

        if ($adding <= $room) {
            return null;
        }

        return __(
            'A lista acrescenta :adding estudantes, mas só há lugar para :room (limite de :limit estudantes do ensino superior na fase experimental). Retire linhas da lista.',
            ['adding' => $adding, 'room' => $room, 'limit' => $limit],
        );
    }

    private function limit(): int
    {
        return (int) config('lapis.higher_education.experimental_student_limit');
    }

    /** @return Builder<Enrollment> */
    private function activeStudents(int $organizationId): Builder
    {
        return Enrollment::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->active()
            ->whereIn('class_id', DB::table('classes')
                ->join('academic_years', 'academic_years.id', '=', 'classes.academic_year_id')
                ->where('classes.organization_id', $organizationId)
                ->where('academic_years.education_level', 'higher')
                ->whereNotIn('academic_years.status', ['closed', 'archived'])
                ->select('classes.id'));
    }
}
