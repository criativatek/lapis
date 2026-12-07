<?php

namespace App\Actions\Enrollments;

use App\Models\Enrollment;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regista (ou corrige) a data em que um aluno deixou a turma (E09).
 *
 * É um facto, não uma exceção: não pede justificação nem altera o estado da
 * inscrição. Serve para provar que um elemento de avaliação foi aplicado antes
 * da saída (`Enrollment::scoreRefusalFor`). Nunca se deduz nem se preenche por
 * omissão. Quem chama já verificou `grantEnrollmentExceptions`.
 */
class RecordEnrollmentExitDate
{
    public function __construct(private readonly AuditLog $audit) {}

    public function execute(Enrollment $enrollment, User $actor, CarbonInterface $leftOn): void
    {
        DB::transaction(function () use ($enrollment, $actor, $leftOn): void {
            /** @var Enrollment $locked */
            $locked = Enrollment::query()->whereKey($enrollment->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status->isCurrent()) {
                throw ValidationException::withMessages([
                    'enrollment' => __('Este aluno frequenta a turma: não tem data de saída.'),
                ]);
            }

            $previous = $locked->left_on?->toDateString();
            $new = $leftOn->toDateString();

            // The final state is the one asked for: nothing to write or audit.
            if ($previous === $new) {
                return;
            }

            $locked->forceFill(['left_on' => $new])->save();

            $this->audit->record(
                'enrollment.exit_date_recorded',
                $locked,
                $actor,
                'Data de saída do aluno registada.',
                [
                    'class_id' => $locked->class_id,
                    'previous_left_on' => $previous,
                    'left_on' => $new,
                ],
            );
        });
    }
}
