<?php

namespace App\Actions\HigherEducation;

use App\Models\Enrollment;
use App\Models\HigherEducationCorrection;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\HigherEducation\StudentList\StudentListNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Corrige o nome e o número de um estudante a partir de uma unidade curricular. A ficha é uma só: a
 * correção aplica-se em todas as unidades em que está inscrito, por isso só quem escreve em todas elas
 * a pode fazer. O valor anterior fica no histórico (cifrado); a auditoria guarda só os campos mudados.
 */
class CorrectHigherEducationStudent
{
    public function __construct(
        private readonly StudentListNormalizer $normalizer,
        private readonly AuditLog $audit,
    ) {}

    public function execute(SchoolClass $class, Enrollment $enrollment, string $name, ?string $number, User $teacher): void
    {
        DB::transaction(function () use ($class, $enrollment, $name, $number, $teacher): void {
            HigherEducationRegime::lockForClassIfPresent($class);
            SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->first();

            $student = $enrollment->student;
            $identity = $student->identity;
            if ($identity === null) {
                throw ValidationException::withMessages(['name' => __('Este estudante não tem ficha para corrigir.')]);
            }

            $classIds = $student->enrollments()->pluck('class_id')->unique()->values()->all();
            $writable = SchoolClass::query()->whereKey($classIds)->writtenBy($teacher)->count();
            if ($writable !== count($classIds)) {
                throw ValidationException::withMessages(['name' => __('Este estudante está também numa turma ou unidade que não gere (ou arquivada): a correção não pode ser feita aqui.')]);
            }

            $previous = ['name' => $identity->display_name, 'number' => $identity->school_number];
            $new = ['name' => $name, 'number' => $number];
            if ($previous === $new) {
                return;
            }

            $numberKey = $this->normalizer->numberKey($number);
            if ($number !== null && $numberKey !== $this->normalizer->numberKey($previous['number'])) {
                $taken = Enrollment::query()->whereIn('class_id', $classIds)->where('student_id', '!=', $student->getKey())
                    ->with('student.identity')->get()
                    ->contains(fn (Enrollment $other): bool => $this->normalizer->numberKey($other->student?->identity?->school_number) === $numberKey);
                if ($taken) {
                    throw ValidationException::withMessages(['number' => __('O número :number já é de outro estudante numa unidade em que este está inscrito.', ['number' => $number])]);
                }
            }

            $identity->update(['display_name' => $name, 'school_number' => $number]);

            HigherEducationCorrection::create([
                'class_id' => $class->id,
                'enrollment_id' => $enrollment->id,
                'kind' => HigherEducationCorrection::KIND_STUDENT,
                'previous' => $previous,
                'new' => $new,
                'recorded_by' => $teacher->id,
            ]);
            $this->audit->record('higher_education.student_corrected', $student, $teacher, 'Correção dos dados de um estudante do Ensino Superior.', [
                'fields' => array_values(array_keys(array_filter(['name' => $previous['name'] !== $name, 'number' => $previous['number'] !== $number]))),
                'class_id' => $class->id,
            ]);
        });
    }
}
