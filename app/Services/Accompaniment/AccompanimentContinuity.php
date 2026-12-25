<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\GoalStatus;
use App\Models\Intervention;
use App\Models\InterventionAdequacy;
use App\Models\InterventionImplementation;
use App\Models\InterventionReview;
use App\Models\Report;
use App\Models\ReportStatus;
use App\Models\ReportType;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\User;
use App\Support\Accompaniment\GoalTransition;
use App\Support\Accompaniment\MeasureTransition;
use App\Support\Interventions\PedagogicalText;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * O PAINEL «CONTINUIDADE» da ficha do aluno acompanhado (E13, EE19; docs/domain-model.md
 * §10.19): o que fica de acompanhamentos anteriores para quem o acompanha HOJE — objetivos
 * anteriores, medidas por rever na transição, estratégias úteis e a síntese de transição.
 *
 * NÃO ABRE NADA DE NOVO. Cada bloco lê pelas linhas que já existem em StudentReadingTable
 * (GOALS_HISTORY / GOALS_HISTORY_DETAIL, ANCHORED_MEASURE_HISTORY, ReportPolicy) e está
 * declarado nas linhas CONTINUITY_*. Quem chama já decidiu que o leitor acompanha hoje o
 * aluno (StudentPolicy::viewAccompanied); sem acompanhamentos terminados do aluno na
 * organização, de qualquer profissional, o painel não existe (null).
 *
 * NADA SE RENOVA SOZINHO: o painel mostra e oferece gestos expressos — continuar um objetivo
 * (cópia nova, o original não muda) e decidir uma medida (manter, ajustar, terminar) —, e
 * nenhum deles corre sem um pedido.
 *
 * CONSTANTE EM CONSULTAS: cada bloco carrega tudo de uma vez, seja qual for o número de
 * acompanhamentos, objetivos, medidas ou revisões.
 */
final class AccompanimentContinuity
{
    /** O máximo de linhas de cada bloco (os mais recentes). */
    public const MAX_ROWS = 50;

    public function __construct(private readonly StudentGoalReader $goals) {}

    /**
     * @return array<string, mixed>|null
     */
    public function forStudent(Student $student, User $viewer): ?array
    {
        /** @var Collection<int, Accompaniment> $ended */
        $ended = Accompaniment::query()
            ->ended()
            ->where('student_id', $student->getKey())
            ->with('professional:id,name')
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get()
            ->keyBy('id');

        if ($ended->isEmpty()) {
            return null;
        }

        $endedIds = array_values($ended->keys()->map(fn ($id): int => (int) $id)->all());

        $goals = $this->previousGoals($student, $viewer, $ended, $endedIds);
        $measures = $this->previousMeasures($student, $viewer, $ended, $endedIds);

        return [
            'previous' => $ended->values()->map(fn (Accompaniment $accompaniment): array => [
                'professional' => (int) $accompaniment->user_id === (int) $viewer->getKey() ? (string) $viewer->name : ($accompaniment->professional->name ?? ''),
                'responsibility_label' => $accompaniment->responsibilitiesLabel(),
                'starts_on' => $accompaniment->starts_on->toDateString(),
                'ends_on' => $accompaniment->lastDay()?->toDateString(),
            ])->take(self::MAX_ROWS)->all(),
            'goals' => $goals['rows'],
            'measures' => $measures['rows'],
            'strategies' => [...$measures['strategies'], ...$goals['strategies']],
            'synthesis' => $this->transitionSynthesis($student, $viewer),
            'decisionOptions' => MeasureTransition::options(),
            'implementationOptions' => InterventionImplementation::options(),
            'adequacyOptions' => InterventionAdequacy::options(),
        ];
    }

    /**
     * OBJETIVOS ANTERIORES (CONTINUITY_PREVIOUS_GOALS): os de acompanhamentos terminados, pela
     * regra de StudentGoalReader — de outro autor só a existência, a área, o período, o estado,
     * o autor e o partilhado; do próprio, também o texto e a última observação.
     *
     * @param  Collection<int, Accompaniment>  $ended
     * @param  list<int>  $endedIds
     * @return array{rows: list<array<string, mixed>>, strategies: list<array<string, string>>}
     */
    private function previousGoals(Student $student, User $viewer, Collection $ended, array $endedIds): array
    {
        $goals = StudentGoal::query()
            ->where('student_id', $student->getKey())
            ->whereIn('accompaniment_id', $endedIds)
            ->with('author:id,name')
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->limit(self::MAX_ROWS)
            ->get();

        if ($goals->isEmpty()) {
            return ['rows' => [], 'strategies' => []];
        }

        foreach ($goals as $goal) {
            $goal->setRelation('accompaniment', $ended->get((int) $goal->accompaniment_id));
        }

        $goalIds = $goals->modelKeys();
        $ownIds = $goals->filter(fn (StudentGoal $goal): bool => $this->ownGoal($goal, $viewer))->modelKeys();

        // A última observação, só dos objetivos que quem lê escreveu (GOALS_HISTORY_DETAIL).
        $latest = $ownIds === [] ? collect() : StudentGoalObservation::query()
            ->whereIn('student_goal_id', $ownIds)
            ->with(['author:id,name', 'session:id,occurs_on'])
            ->orderByDesc('observed_on')
            ->orderByDesc('id')
            ->get()
            ->unique('student_goal_id')
            ->keyBy('student_goal_id');

        // Já continuados: o objetivo novo que continua cada um (o mais recente).
        $continuations = StudentGoal::query()
            ->whereIn('continued_from_goal_id', $goalIds)
            ->orderByDesc('id')
            ->get(['id', 'ulid', 'continued_from_goal_id'])
            ->unique('continued_from_goal_id')
            ->keyBy('continued_from_goal_id');

        $rows = [];
        $strategies = [];

        foreach ($goals as $goal) {
            $own = $this->ownGoal($goal, $viewer);
            $legible = $own || $goal->share_with_class_teachers;
            $continuation = $continuations->get((int) $goal->getKey());
            $observation = $latest->get((int) $goal->getKey());
            $toReview = GoalTransition::toReview($goal, $goal->accompaniment, $continuation !== null);

            $rows[] = [
                'ulid' => $goal->ulid,
                'href' => route('accompaniment.goals.show', $goal->ulid),
                'full' => $own,
                'area_label' => $goal->area?->label(),
                'description' => $legible ? $goal->description : null,
                'strategies' => $legible ? $goal->strategies : null,
                'expected_outcome' => $own ? $goal->expected_outcome : null,
                'status' => $goal->status->value,
                'status_label' => $goal->status->label(),
                // «Por rever» (GoalTransition): em curso quando a âncora terminou, por continuar.
                'to_review' => $toReview,
                'starts_on' => $goal->starts_on->toDateString(),
                'ended_on' => $goal->accompaniment->lastDay()?->toDateString(),
                'author' => $own ? (string) $viewer->name : ($goal->author->name ?? ''),
                'last_observation' => $observation instanceof StudentGoalObservation ? $this->goals->observationForReading($goal, $observation, $viewer) : null,
                'continued' => $continuation === null ? null : [
                    'ulid' => $continuation->ulid,
                    'href' => route('accompaniment.goals.show', $continuation->ulid),
                ],
                // Continuar copia o texto: só quando quem continua o pode ler.
                'can_continue' => $continuation === null && $legible && trim((string) $goal->description) !== '',
            ];

            if ($legible && in_array($goal->status, [GoalStatus::Achieved, GoalStatus::PartiallyAchieved], true)) {
                $text = PedagogicalText::meaningful($goal->strategies);

                if ($text !== null) {
                    $strategies[] = [
                        'text' => $text,
                        'source' => 'goal',
                        'source_label' => (string) __('Objetivo :status', ['status' => mb_strtolower($goal->status->label())]),
                        'context' => (string) ($goal->area?->label() ?? ''),
                    ];
                }
            }
        }

        // Por rever primeiro; depois a ordem de sempre (mais recentes primeiro).
        usort($rows, fn (array $a, array $b): int => ($b['to_review'] <=> $a['to_review']));

        return ['rows' => $rows, 'strategies' => $strategies];
    }

    /**
     * MEDIDAS ANTERIORES (CONTINUITY_MEASURES_TO_REVIEW): as ancoradas no aluno em
     * acompanhamentos terminados, com a última revisão e a decisão de transição, se houver.
     *
     * @param  Collection<int, Accompaniment>  $ended
     * @param  list<int>  $endedIds
     * @return array{rows: list<array<string, mixed>>, strategies: list<array<string, string>>}
     */
    private function previousMeasures(Student $student, User $viewer, Collection $ended, array $endedIds): array
    {
        $measures = Intervention::query()
            ->studentAnchored()
            ->where('student_id', $student->getKey())
            ->whereIn('accompaniment_id', $endedIds)
            ->with(['reviews.reviewer:id,name', 'creator:id,name'])
            ->orderByDesc('started_on')
            ->orderByDesc('id')
            ->limit(self::MAX_ROWS)
            ->get();

        $rows = [];
        $strategies = [];

        foreach ($measures as $measure) {
            /** @var Accompaniment $anchor */
            $anchor = $ended->get((int) $measure->accompaniment_id);
            $measure->setRelation('accompaniment', $anchor);

            $last = $measure->reviews->first();
            $decision = MeasureTransition::decisionFor($measure, $anchor);
            $toReview = MeasureTransition::needsDecision($measure, $anchor);

            $rows[] = [
                'ulid' => $measure->ulid,
                'title' => $measure->pedagogicalTitle() ?? $measure->typeLabel(),
                'type_label' => $measure->typeLabel(),
                'status' => $measure->status->value,
                'status_label' => $measure->status->label(),
                'started_on' => $measure->started_on->toDateString(),
                'expected_end_on' => $measure->expected_end_on?->toDateString(),
                'strategy' => PedagogicalText::meaningful($measure->strategy_label),
                'author' => (int) $measure->created_by === (int) $viewer->getKey() ? (string) $viewer->name : ($measure->creator->name ?? ''),
                'anchor_professional' => (int) $anchor->user_id === (int) $viewer->getKey() ? (string) $viewer->name : ($anchor->professional->name ?? ''),
                'anchor_ended_on' => $anchor->lastDay()?->toDateString(),
                'last_review' => $last instanceof InterventionReview ? $this->reviewRow($last, $viewer, transition: false) : null,
                'transition_decision' => $decision instanceof InterventionReview ? $this->reviewRow($decision, $viewer, transition: true) : null,
                'to_review' => $toReview,
                'can_decide' => $toReview,
            ];

            // «Adequada» e «Adequada em parte» contam como potencialmente úteis (decisão de produto,
            // §10.19); a segunda leva o rótulo e as limitações escritas nessa revisão, que quem
            // acompanha hoje o aluno já lê (ANCHORED_MEASURE_DETAIL).
            $adequacy = $last instanceof InterventionReview ? $last->adequacy : null;

            if ($adequacy === InterventionAdequacy::Adequate || $adequacy === InterventionAdequacy::PartlyAdequate) {
                $text = PedagogicalText::meaningful($measure->strategy_label);

                if ($text !== null) {
                    $partly = $adequacy === InterventionAdequacy::PartlyAdequate;
                    $strategies[] = [
                        'text' => $text,
                        'source' => 'measure',
                        'adequacy' => $adequacy->value,
                        'source_label' => $partly ? (string) __('Medida adequada em parte') : (string) __('Medida que continua adequada'),
                        'context' => (string) ($measure->typeLabel() ?? ''),
                        'limitations' => $partly ? PedagogicalText::meaningful($last->notes) : null,
                    ];
                }
            }
        }

        // As adequadas primeiro; as adequadas em parte depois, pela mesma ordem (usort é estável).
        usort($strategies, fn (array $a, array $b): int => ($a['adequacy'] === InterventionAdequacy::PartlyAdequate->value) <=> ($b['adequacy'] === InterventionAdequacy::PartlyAdequate->value));

        // Por rever primeiro; depois a ordem de sempre (mais recentes primeiro).
        usort($rows, fn (array $a, array $b): int => ($b['to_review'] <=> $a['to_review']));

        return ['rows' => $rows, 'strategies' => $strategies];
    }

    /**
     * SÍNTESE DE TRANSIÇÃO (CONTINUITY_TRANSITION_SYNTHESIS): a última FINALIZADA do aluno que
     * quem lê pode abrir (ReportPolicy::view — quem acompanha hoje abre as finalizadas).
     *
     * @return array<string, mixed>|null
     */
    private function transitionSynthesis(Student $student, User $viewer): ?array
    {
        $report = Report::query()
            ->where('type', ReportType::AccompanimentSynthesis->value)
            ->where('student_id', $student->getKey())
            ->where('status', ReportStatus::Finalized->value)
            ->with('author:id,name')
            ->orderByDesc('finalized_at')
            ->orderByDesc('id')
            ->first();

        if (! $report instanceof Report || ! Gate::forUser($viewer)->allows('view', $report)) {
            return null;
        }

        return [
            'ulid' => $report->ulid,
            'href' => route('accompaniment.syntheses.show', $report->ulid),
            'starts_on' => $report->starts_on?->toDateString(),
            'ends_on' => $report->ends_on?->toDateString(),
            'author' => (int) $report->created_by === (int) $viewer->getKey() ? (string) $viewer->name : ($report->author->name ?? ''),
            'finalized_on' => $report->finalized_at?->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewRow(InterventionReview $review, User $viewer, bool $transition): array
    {
        return [
            'reviewed_on' => $review->reviewed_on->toDateString(),
            'implementation_label' => $review->implementation?->label(),
            'adequacy_label' => $review->adequacy?->label(),
            'effectiveness_label' => $review->effectiveness?->label(),
            'decision_label' => $review->decision === null ? null : ($transition ? MeasureTransition::label($review->decision) : $review->decision->label()),
            'reviewer' => (int) $review->reviewed_by === (int) $viewer->getKey() ? (string) $viewer->name : ($review->reviewer->name ?? ''),
        ];
    }

    private function ownGoal(StudentGoal $goal, User $viewer): bool
    {
        return (int) $goal->created_by === (int) $viewer->getKey();
    }
}
