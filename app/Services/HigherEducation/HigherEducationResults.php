<?php

namespace App\Services\HigherEducation;

use App\Domain\HigherEducation\ComponentInput;
use App\Domain\HigherEducation\ExamAttemptInput;
use App\Domain\HigherEducation\HigherEducationCalculator;
use App\Domain\HigherEducation\RegimeInput;
use App\Domain\HigherEducation\ScoreInput;
use App\Domain\HigherEducation\StudentInput;
use App\Domain\HigherEducation\StudentResult;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\SchoolClass;

/**
 * Os resultados de uma unidade curricular, calculados sempre da mesma maneira para a
 * página, para a pauta e para as ações que dependem deles (concluir o registo de
 * melhorias, decidir a tentativa de exame). O motor é puro; aqui só se carregam os dados.
 */
class HigherEducationResults
{
    public function __construct(
        private readonly HigherEducationCalculator $calculator,
        private readonly ScoreHistory $history,
    ) {}

    /**
     * @return array<int, StudentResult> Por enrollment_id.
     */
    public function forClass(SchoolClass $class, bool $withDecision = true): array
    {
        $regime = HigherEducationRegime::query()->where('class_id', $class->id)->with('components.scores')->first();
        if ($regime === null) {
            return [];
        }

        $regimeInput = $this->regimeInput($regime);
        $improvements = HigherEducationImprovement::query()->where('class_id', $class->id)->get()->keyBy('enrollment_id');
        $attempts = HigherEducationExamAttempt::query()->where('class_id', $class->id)->orderBy('id')->get()->groupBy('enrollment_id');
        $decisions = $withDecision ? $this->examDecisionsInForce($class) : [];
        $attemptUlids = HigherEducationExamAttempt::query()->where('class_id', $class->id)->pluck('ulid', 'id');

        $results = [];
        foreach ($class->enrollments()->notAnnulled()->get() as $enrollment) {
            $decision = $decisions[$enrollment->id] ?? null;
            $results[$enrollment->id] = $this->calculator->calculate($regimeInput, new StudentInput(
                $this->scoreInputs($regime, $enrollment),
                $improvements->get($enrollment->id)?->value,
                array_values($attempts->get($enrollment->id, collect())
                    ->map(fn (HigherEducationExamAttempt $attempt) => new ExamAttemptInput($attempt->ulid, $attempt->season, $attempt->score, $attempt->status))
                    ->all()),
                $decision === null ? null : $attemptUlids->get((int) $decision->exam_attempt_id),
            ));
        }

        return $results;
    }

    public function forEnrollment(SchoolClass $class, Enrollment $enrollment, bool $withDecision = true): ?StudentResult
    {
        return $this->forClass($class, $withDecision)[$enrollment->id] ?? null;
    }

    /**
     * Os estudantes elegíveis para o acréscimo de melhoria que ainda não têm decisão.
     *
     * @return array<string, Enrollment> Por ulid da inscrição.
     */
    public function pendingImprovementDecisions(SchoolClass $class): array
    {
        $results = $this->forClass($class);
        $pending = [];
        // Só inscrições ativas: um estudante retirado ou transferido não recebe decisões coletivas.
        foreach ($class->enrollments()->where('status', EnrollmentStatus::Active)->get() as $enrollment) {
            if (($results[$enrollment->id] ?? null)?->improvementState === 'pending') {
                $pending[$enrollment->ulid] = $enrollment;
            }
        }

        return $pending;
    }

    /**
     * Uma representação estável de tudo o que pesa na decisão coletiva sobre as melhorias: as regras do
     * regime e, para cada inscrição, as classificações, faltas, o acréscimo registado, as tentativas de
     * exame e o resultado calculado. Calcula-se sempre no servidor; se mudar entre a pré-visualização e a
     * confirmação, a confirmação é recusada.
     */
    public function improvementClosingFingerprint(SchoolClass $class): string
    {
        $regime = HigherEducationRegime::query()->where('class_id', $class->id)->with('components')->first();
        $results = $this->forClass($class);
        $improvements = HigherEducationImprovement::query()->where('class_id', $class->id)->get()->keyBy('enrollment_id');
        $state = [
            'regime' => $regime === null ? null : [
                $regime->global_minimum, $regime->improvement_max, $regime->exam_minimum, $regime->exam_max_score, $regime->portfolio_cap,
                $regime->components->map(fn (HigherEducationComponent $component) => [$component->ulid, $component->weight, $component->minimum_value, $component->minimum_base, $component->max_score])->all(),
            ],
            'students' => [],
        ];
        foreach ($class->enrollments()->notAnnulled()->orderBy('ulid')->get() as $enrollment) {
            $result = $results[$enrollment->id] ?? null;
            $improvement = $improvements->get($enrollment->id);
            $state['students'][] = [
                $enrollment->ulid,
                $enrollment->status->value,
                $improvement === null ? null : [$improvement->value, $improvement->justification],
                $result === null ? null : [
                    $result->components, $result->average, $result->adjusted, $result->periodicState, $result->reasons,
                    $result->periodicFinal, $result->examAttempts, $result->examState, $result->simulatedFinal,
                    $result->improvementState, $result->improvementApplied, $result->consideredAttempt,
                ],
            ];
        }

        return hash('sha256', (string) json_encode($state, JSON_THROW_ON_ERROR));
    }

    /**
     * As decisões sobre a tentativa que conta que continuam válidas: uma decisão tomada antes de uma
     * tentativa ter sido registada ou corrigida está desatualizada e deixa de se aplicar — o docente
     * volta a decidir, com as tentativas que agora existem.
     *
     * @return array<int, HigherEducationScoreEvent> Por enrollment_id.
     */
    public function examDecisionsInForce(SchoolClass $class): array
    {
        $lastExamChange = $this->lastExamChanges($class);

        return array_filter(
            $this->examDecisions($class),
            fn (HigherEducationScoreEvent $decision): bool => $decision->id > ($lastExamChange[$decision->enrollment_id] ?? 0),
        );
    }

    public function examDecisionIsStale(SchoolClass $class, HigherEducationScoreEvent $decision): bool
    {
        return $decision->id < ($this->lastExamChanges($class)[$decision->enrollment_id] ?? 0);
    }

    /**
     * @return array<int, int> A última alteração de tentativas de exame, por enrollment_id.
     */
    private function lastExamChanges(SchoolClass $class): array
    {
        return HigherEducationScoreEvent::query()
            ->where('class_id', $class->id)
            ->where('subject', HigherEducationScoreEvent::SUBJECT_EXAM)
            ->selectRaw('enrollment_id, MAX(id) as last_change')
            ->groupBy('enrollment_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->enrollment_id => (int) $row->last_change])
            ->all();
    }

    /**
     * A decisão em vigor sobre a tentativa de exame que conta: a mais recente de cada estudante.
     *
     * @return array<int, HigherEducationScoreEvent> Por enrollment_id.
     */
    public function examDecisions(SchoolClass $class): array
    {
        $revisions = $this->history->examDecisionRevisions($class);
        if ($revisions === []) {
            return [];
        }

        return HigherEducationScoreEvent::query()
            ->whereIn('id', array_values($revisions))
            ->with('recorder:id,name')
            ->get()
            ->keyBy('enrollment_id')
            ->all();
    }

    private function regimeInput(HigherEducationRegime $regime): RegimeInput
    {
        return new RegimeInput(
            $regime->global_minimum,
            $regime->exam_minimum,
            $regime->exam_max_score,
            array_values($regime->components->map(fn (HigherEducationComponent $component) => new ComponentInput(
                $component->ulid,
                $component->label,
                $component->weight,
                $component->minimum_value,
                $component->minimum_base,
                $component->max_score,
            ))->all()),
            $regime->improvement_max,
        );
    }

    /**
     * @return array<string, ScoreInput>
     */
    private function scoreInputs(HigherEducationRegime $regime, Enrollment $enrollment): array
    {
        $scoreInputs = [];
        foreach ($regime->components as $component) {
            $record = $component->scores->first(fn ($score) => $score->enrollment_id === $enrollment->id);
            $scoreInputs[$component->ulid] = $record === null
                ? new ScoreInput(null, 'recorded')
                : new ScoreInput($record->score, $record->status);
        }

        return $scoreInputs;
    }
}
