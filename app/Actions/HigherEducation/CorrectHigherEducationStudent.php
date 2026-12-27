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

    /** @param  array{name: string, number: string|null}  $seen  o que o docente via quando abriu a correção */
    public function execute(SchoolClass $class, Enrollment $enrollment, string $name, ?string $number, array $seen, User $teacher): void
    {
        DB::transaction(function () use ($class, $enrollment, $name, $number, $seen, $teacher): void {
            HigherEducationRegime::lockForClassIfPresent($class);
            SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->first();

            $student = $enrollment->student;
            $identity = $student->identity()->lockForUpdate()->first();
            if ($identity === null) {
                throw ValidationException::withMessages(['name' => __('Este estudante não tem ficha para corrigir.')]);
            }

            $classIds = $student->enrollments()->pluck('class_id')->unique()->values()->all();
            // Uma turma arquivada é só de consulta: a ficha não muda por fora dela.
            $writable = SchoolClass::query()->whereKey($classIds)->writtenBy($teacher)->notArchived()->count();
            if ($writable !== count($classIds)) {
                throw ValidationException::withMessages(['name' => __('Este estudante está também numa turma ou unidade arquivada ou que não gere: a correção não pode ser feita aqui.')]);
            }

            $previous = ['name' => $identity->display_name, 'number' => $identity->school_number];
            $new = ['name' => $name, 'number' => $number];
            // O pedido chega aparado (TrimStrings); um nome guardado com espaços nas pontas também se compara aparado.
            $trimmed = fn (array $data): array => array_map(fn (?string $value): string => $this->normalizer->trim($value ?? ''), $data);
            if ($previous !== $new && $trimmed($previous) !== $trimmed($seen)) {
                throw ValidationException::withMessages(['name' => __('Os dados deste estudante foram alterados noutra janela. Feche e volte a abrir a correção.')]);
            }
            if ($previous === $new) {
                return;
            }

            $numberKey = $this->normalizer->numberKey($number);
            if ($number !== null && $numberKey !== $this->normalizer->numberKey($previous['number'])) {
                $taken = Enrollment::query()->whereIn('class_id', $classIds)->where('student_id', '!=', $student->getKey())
                    ->notAnnulled()->with('student.identity')->get()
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
                'fields' => array_keys(array_filter(['name' => $previous['name'] !== $name, 'number' => $previous['number'] !== $number])),
                'class_id' => $class->id,
            ]);
        });
    }
}
