<?php

namespace App\Actions\Enrollments;

use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\StudentEnrollmentService;
use App\Support\HigherEducation\ExperimentalStudentLimit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reativação expressa de uma inscrição que já não está ativa (E09,
 * product-direction §4.3).
 *
 * A MESMA inscrição volta a ativa: nada se cria nem se apaga. `enrolled_on`,
 * `class_number` e tudo o que pende da inscrição (avaliações, classificações,
 * registos) ficam exatamente como estavam; só o estado administrativo da saída
 * se limpa. Conta para o limite de alunos ativos do plano, pela mesma regra do
 * reimport de relação (StudentEnrollmentService::assertRoomToReactivate).
 */
class ReactivateEnrollment
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly StudentEnrollmentService $enrollments,
        private readonly ExperimentalStudentLimit $experimentalLimit,
    ) {}

    /**
     * @throws ValidationException when the enrolment is already active or the plan's limit is reached
     */
    public function execute(Enrollment $enrollment, User $actor, string $reason): void
    {
        DB::transaction(function () use ($enrollment, $actor, $reason): void {
            /** @var Enrollment $locked */
            $locked = Enrollment::query()->whereKey($enrollment->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status->isCurrent()) {
                throw ValidationException::withMessages([
                    'enrollment' => __('Este aluno já frequenta a turma.'),
                ]);
            }

            $this->experimentalLimit->assertRoom($locked->schoolClass, (int) $locked->student_id);
            $this->enrollments->assertRoomToReactivate($locked);

            $previous = [
                'previous_status' => $locked->status->value,
                'previous_status_reason' => $locked->status_reason?->value,
                'previous_left_on' => $locked->left_on?->toDateString(),
            ];

            $locked->forceFill([
                'status' => EnrollmentStatus::Active,
                'status_reason' => null,
                'left_on' => null,
                // The exception was for a student who had left; once back it
                // has nothing left to authorize.
                'late_assessment_authorized_at' => null,
                'late_assessment_authorized_by' => null,
                'late_assessment_reason' => null,
            ])->save();

            $this->audit->record(
                'enrollment.reactivated',
                $locked,
                $actor,
                'Inscrição reativada.',
                ['class_id' => $locked->class_id, ...$previous, 'reason' => $reason],
            );
        });
    }
}
