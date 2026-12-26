<?php

namespace App\Actions\HigherEducation;

use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\EnrollmentStatusReason;
use App\Models\HigherEducationCorrection;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\HigherEducation\StudentList\StudentListNormalizer;
use App\Services\StudentEnrollmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Anula uma inscrição feita por engano numa unidade curricular, e repõe-na. Anular não é apagar: a
 * inscrição, as classificações, os acréscimos e os exames ficam guardados; apenas deixam de aparecer
 * e de contar. Repor traz tudo de volta. Pode, no mesmo passo, inscrever o estudante na unidade certa.
 */
class AnnulHigherEducationEnrollment
{
    public function __construct(
        private readonly StudentEnrollmentService $enrollments,
        private readonly StudentListNormalizer $normalizer,
        private readonly AuditLog $audit,
    ) {}

    public function annul(SchoolClass $class, Enrollment $enrollment, User $teacher, ?SchoolClass $target = null): void
    {
        DB::transaction(function () use ($class, $enrollment, $teacher, $target): void {
            $this->lock($class);
            $enrollment = $this->locked($enrollment);
            if ($enrollment->isAnnulled()) {
                return;
            }

            $this->apply($class, $enrollment, $teacher, EnrollmentStatus::Left, EnrollmentStatusReason::AnnulledByMistake, 'higher_education.enrollment_annulled', 'Anulação de uma inscrição feita por engano no Ensino Superior.');

            if ($target !== null) {
                $this->refuseOtherInstitution($class, $target);
                $this->enrollIn($target, $enrollment->student, $teacher);
            }
        });
    }

    public function restore(SchoolClass $class, Enrollment $enrollment, User $teacher): void
    {
        DB::transaction(function () use ($class, $enrollment, $teacher): void {
            $this->lock($class);
            $enrollment = $this->locked($enrollment);
            if (! $enrollment->isAnnulled()) {
                return;
            }
            $this->refuseTakenNumber($class, $enrollment->student, __('Outro estudante desta unidade tem agora o mesmo número. Corrija um dos números antes de repor.'));
            $this->enrollments->assertRoomToReactivate($enrollment);
            $this->apply($class, $enrollment, $teacher, EnrollmentStatus::Active, null, 'higher_education.enrollment_restored', 'Reposição de uma inscrição anulada no Ensino Superior.');
        });
    }

    /** Na unidade certa: repõe a inscrição anulada que lá exista, ou cria uma sobre a mesma ficha. */
    private function enrollIn(SchoolClass $target, Student $student, User $teacher): void
    {
        $this->lock($target);
        $existing = $target->enrollments()->where('student_id', $student->getKey())->lockForUpdate()->first();

        if ($existing === null) {
            $this->refuseTakenNumber($target, $student, __('Já está inscrito nessa unidade outro estudante com o mesmo número.'));
            $this->enrollments->enrollExisting($target, $student);

            return;
        }
        if (! $existing->isAnnulled()) {
            throw ValidationException::withMessages(['target' => __('O estudante já está inscrito nessa unidade curricular.')]);
        }
        $this->restore($target, $existing, $teacher);
    }

    private function lock(SchoolClass $class): void
    {
        HigherEducationRegime::lockForClassIfPresent($class);
        SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->first();
    }

    private function apply(SchoolClass $class, Enrollment $enrollment, User $teacher, EnrollmentStatus $status, ?EnrollmentStatusReason $reason, string $event, string $summary): void
    {
        $previous = ['status' => $enrollment->status->value, 'status_reason' => $enrollment->status_reason?->value];
        $enrollment->update(['status' => $status, 'status_reason' => $reason]);

        HigherEducationCorrection::create([
            'class_id' => $class->id,
            'enrollment_id' => $enrollment->id,
            'kind' => HigherEducationCorrection::KIND_ENROLLMENT,
            'previous' => $previous,
            'new' => ['status' => $status->value, 'status_reason' => $reason?->value],
            'recorded_by' => $teacher->id,
        ]);
        $this->audit->record($event, $enrollment->student, $teacher, $summary, ['class_id' => $class->id]);
    }

    private function locked(Enrollment $enrollment): Enrollment
    {
        return Enrollment::query()->whereKey($enrollment->getKey())->lockForUpdate()->firstOrFail();
    }

    /** A ficha não passa de uma instituição para outra: a mesma regra de comparação da lista colada. */
    private function refuseOtherInstitution(SchoolClass $class, SchoolClass $target): void
    {
        if ($this->normalizer->nameKey($class->academicYear->institution_name) !== $this->normalizer->nameKey($target->academicYear->institution_name)) {
            throw ValidationException::withMessages(['target' => __('Essa unidade curricular é de outra instituição: a ficha não passa de uma para outra. Anule aqui e inscreva lá o estudante.')]);
        }
    }

    private function refuseTakenNumber(SchoolClass $class, Student $student, string $message): void
    {
        $key = $this->normalizer->numberKey($student->identity?->school_number);
        if ($key === '') {
            return;
        }
        $taken = $class->enrollments()->notAnnulled()->where('student_id', '!=', $student->getKey())->with('student.identity')->lockForUpdate()->get()
            ->contains(fn (Enrollment $other): bool => $this->normalizer->numberKey($other->student?->identity?->school_number) === $key);
        if ($taken) {
            throw ValidationException::withMessages(['target' => $message]);
        }
    }
}
