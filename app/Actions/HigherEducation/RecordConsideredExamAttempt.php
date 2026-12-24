<?php

namespace App\Actions\HigherEducation;

use App\Models\Enrollment;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\HigherEducation\HigherEducationResults;
use App\Services\HigherEducation\ScoreHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regista qual a tentativa de exame que conta, quando a regra da UC não o determina:
 * várias tentativas aprovadas com notas diferentes. Só nesse caso — nunca há escolha
 * livre quando uma regra decide — e só entre as tentativas aprovadas.
 *
 * A decisão é uma linha do histórico (nunca editada nem apagada) com o motivo, quem e
 * quando; mudar de decisão é uma linha nova, sobre a revisão que o docente via.
 */
class RecordConsideredExamAttempt
{
    public function __construct(
        private readonly ScoreHistory $history,
        private readonly HigherEducationResults $results,
    ) {}

    public function execute(SchoolClass $class, Enrollment $enrollment, HigherEducationExamAttempt $attempt, string $reason, ?int $revision, User $recorder): void
    {
        DB::transaction(function () use ($class, $enrollment, $attempt, $reason, $revision, $recorder): void {
            HigherEducationRegime::query()->where('class_id', $class->id)->lockForUpdate()->firstOrFail();

            if ($attempt->enrollment_id !== $enrollment->id || $attempt->class_id !== $class->id) {
                throw ValidationException::withMessages(['attempt' => __('Esta tentativa não é deste estudante nesta unidade.')]);
            }

            $current = $this->history->examDecisionRevisions($class)[$enrollment->id] ?? null;
            if ($revision !== $current) {
                throw ValidationException::withMessages(['conflicts.exam_decision' => __('A decisão sobre a tentativa foi alterada noutra janela depois de abrir esta página. Atualize a página.')]);
            }

            // A decisão só existe quando a regra não decide: calcula-se sem decisão nenhuma.
            $result = $this->results->forEnrollment($class, $enrollment, withDecision: false);
            if ($result === null || $result->examState !== 'teacher_decision') {
                throw ValidationException::withMessages(['attempt' => __('A regra da unidade já determina o resultado do exame: não há tentativa a escolher.')]);
            }
            $eligible = collect($result->examAttempts)->firstWhere('ulid', $attempt->ulid);
            if ($eligible === null || $eligible['rounded'] === null) {
                throw ValidationException::withMessages(['attempt' => __('Só pode considerar uma tentativa aprovada.')]);
            }

            $this->history->record($class, $recorder, null, [
                'subject' => HigherEducationScoreEvent::SUBJECT_EXAM_DECISION,
                'enrollment_id' => $enrollment->id,
                'exam_attempt_id' => $attempt->id,
                'action' => 'exam_considered',
                'new_value' => $attempt->score,
                'reason' => $reason,
            ]);
        });
    }
}
