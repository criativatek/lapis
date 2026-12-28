<?php

namespace App\Services\HigherEducation;

use App\Models\HigherEducationScoreEvent;
use App\Models\SchoolClass;
use App\Models\User;

/**
 * O histórico das classificações do Ensino Superior e as revisões que dele decorrem.
 *
 * A revisão de uma célula (prova × estudante, melhoria de um estudante ou tentativa de
 * exame) é o `id` da sua última linha de histórico, ou `null` se nunca foi alterada. É
 * monótona: apagar uma classificação e voltar a lançá-la nunca devolve uma revisão
 * antiga, por isso um pedido feito sobre o que se via antes é sempre detetado.
 */
class ScoreHistory
{
    /**
     * Revisões das provas de uma unidade, por "enrollment_id|component_id".
     *
     * @return array<string, int>
     */
    public function scoreRevisions(SchoolClass $class): array
    {
        $revisions = [];
        HigherEducationScoreEvent::query()
            ->where('class_id', $class->id)
            ->where('subject', HigherEducationScoreEvent::SUBJECT_SCORE)
            ->selectRaw('enrollment_id, component_id, MAX(id) as revision')
            ->groupBy('enrollment_id', 'component_id')
            ->toBase()
            ->get()
            ->each(function (object $row) use (&$revisions): void {
                $revisions[self::scoreKey((int) $row->enrollment_id, (int) $row->component_id)] = (int) $row->revision;
            });

        return $revisions;
    }

    /**
     * Revisões das melhorias de uma unidade, por enrollment_id.
     *
     * @return array<int, int>
     */
    public function improvementRevisions(SchoolClass $class): array
    {
        return HigherEducationScoreEvent::query()
            ->where('class_id', $class->id)
            ->where('subject', HigherEducationScoreEvent::SUBJECT_IMPROVEMENT)
            ->selectRaw('enrollment_id, MAX(id) as revision')
            ->groupBy('enrollment_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->enrollment_id => (int) $row->revision])
            ->all();
    }

    /**
     * Revisões das tentativas de exame de uma unidade, por exam_attempt_id.
     *
     * @return array<int, int>
     */
    public function examRevisions(SchoolClass $class): array
    {
        return HigherEducationScoreEvent::query()
            ->where('class_id', $class->id)
            ->where('subject', HigherEducationScoreEvent::SUBJECT_EXAM)
            ->whereNotNull('exam_attempt_id')
            ->selectRaw('exam_attempt_id, MAX(id) as revision')
            ->groupBy('exam_attempt_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->exam_attempt_id => (int) $row->revision])
            ->all();
    }

    /**
     * Revisões das decisões sobre a tentativa de exame que conta, por enrollment_id.
     *
     * @return array<int, int>
     */
    public function examDecisionRevisions(SchoolClass $class): array
    {
        return HigherEducationScoreEvent::query()
            ->where('class_id', $class->id)
            ->where('subject', HigherEducationScoreEvent::SUBJECT_EXAM_DECISION)
            ->selectRaw('enrollment_id, MAX(id) as revision')
            ->groupBy('enrollment_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->enrollment_id => (int) $row->revision])
            ->all();
    }

    public function operationAlreadyApplied(SchoolClass $class, ?string $operation): bool
    {
        return $operation !== null && HigherEducationScoreEvent::query()
            ->where('class_id', $class->id)
            ->where('operation_ulid', $operation)
            ->exists();
    }

    public function existFor(SchoolClass $class): bool
    {
        return HigherEducationScoreEvent::query()->where('class_id', $class->id)->exists();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function record(SchoolClass $class, User $recorder, ?string $operation, array $attributes): HigherEducationScoreEvent
    {
        return HigherEducationScoreEvent::create([
            ...$attributes,
            'class_id' => $class->id,
            'operation_ulid' => $operation,
            'recorded_by' => $recorder->id,
        ]);
    }

    /**
     * Várias linhas numa só inserção (a confirmação de uma grelha inteira). Os valores passam pelo
     * modelo, por isso os textos ficam cifrados como em `record()`.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function recordMany(SchoolClass $class, User $recorder, ?string $operation, array $rows): void
    {
        $now = now();
        $events = array_map(function (array $attributes) use ($class, $recorder, $operation, $now): array {
            $event = new HigherEducationScoreEvent([
                ...$attributes,
                'class_id' => $class->id,
                'operation_ulid' => $operation,
                'recorded_by' => $recorder->id,
            ]);
            $event->forceFill(['ulid' => $event->newUniqueId(), 'organization_id' => $class->organization_id, 'created_at' => $now]);

            // A mesma lista de colunas em todas as linhas: é uma só inserção.
            return $event->getAttributes() + array_fill_keys([
                'component_id', 'exam_attempt_id', 'previous_status', 'previous_value', 'previous_portfolio_points',
                'new_status', 'new_value', 'new_portfolio_points', 'max_score', 'justification', 'reason',
            ], null);
        }, $rows);

        foreach (array_chunk($events, 200) as $chunk) {
            HigherEducationScoreEvent::query()->insert(array_map(function (array $event): array {
                ksort($event);

                return $event;
            }, $chunk));
        }
    }

    public static function scoreKey(int $enrollmentId, int $componentId): string
    {
        return "{$enrollmentId}|{$componentId}";
    }
}
