<?php

namespace App\Actions\Enrollments;

use App\Models\Enrollment;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * Retira a autorização excecional de lançar avaliações após a saída (E09).
 *
 * Nada do que já foi lançado ao abrigo dela se apaga: só deixa de ser possível
 * lançar mais. Retirar não exige justificação.
 */
class RevokeLateAssessment
{
    public function __construct(private readonly AuditLog $audit) {}

    public function execute(Enrollment $enrollment, User $actor): void
    {
        DB::transaction(function () use ($enrollment, $actor): void {
            /** @var Enrollment $locked */
            $locked = Enrollment::query()->whereKey($enrollment->getKey())->lockForUpdate()->firstOrFail();

            // Already without authorization: the final state is the one asked
            // for, so there is nothing to write and nothing to audit.
            if ($locked->late_assessment_authorized_at === null) {
                return;
            }

            $locked->forceFill([
                'late_assessment_authorized_at' => null,
                'late_assessment_authorized_by' => null,
                'late_assessment_reason' => null,
            ])->save();

            $this->audit->record(
                'enrollment.late_assessment_revoked',
                $locked,
                $actor,
                'Autorização de avaliações após a saída retirada.',
                ['class_id' => $locked->class_id, 'status' => $locked->status->value],
            );
        });
    }
}
