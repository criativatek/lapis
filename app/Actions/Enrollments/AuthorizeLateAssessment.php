<?php

namespace App\Actions\Enrollments;

use App\Models\Enrollment;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Autorização excecional (E09, product-direction §4.3): lançar avaliações a um
 * aluno que já não frequenta a turma.
 *
 * A inscrição NÃO muda de estado nem de data de saída: o aluno continua a ter
 * saído, e é isso que o resto da aplicação lê. Fica apenas escrito quem
 * autorizou, quando e porquê. Não autoriza nada: quem chama já verificou a
 * política `grantEnrollmentExceptions` da turma.
 */
class AuthorizeLateAssessment
{
    public function __construct(private readonly AuditLog $audit) {}

    public function execute(Enrollment $enrollment, User $actor, string $reason): void
    {
        DB::transaction(function () use ($enrollment, $actor, $reason): void {
            // Re-read under a lock: two tabs must not both succeed and the
            // second must see the first one's authorization.
            /** @var Enrollment $locked */
            $locked = Enrollment::query()->whereKey($enrollment->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status->isCurrent()) {
                throw ValidationException::withMessages([
                    'enrollment' => __('Este aluno frequenta a turma: não precisa de autorização excecional.'),
                ]);
            }

            if ($locked->late_assessment_authorized_at !== null) {
                throw ValidationException::withMessages([
                    'enrollment' => __('Já existe uma autorização excecional para este aluno.'),
                ]);
            }

            // forceFill: these columns are not mass-assignable on purpose, so
            // that no request payload can ever reach them.
            $locked->forceFill([
                'late_assessment_authorized_at' => now(),
                'late_assessment_authorized_by' => $actor->getKey(),
                'late_assessment_reason' => $reason,
            ])->save();

            $this->audit->record(
                'enrollment.late_assessment_authorized',
                $locked,
                $actor,
                'Avaliações após a saída do aluno autorizadas.',
                [
                    'class_id' => $locked->class_id,
                    'status' => $locked->status->value,
                    'reason' => $reason,
                ],
            );
        });
    }
}
