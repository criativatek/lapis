<?php

namespace App\Actions\DataExports;

use App\Models\Enrollment;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationCorrection;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridCell;
use App\Models\HigherEducationGridItem;
use App\Models\HigherEducationGridStudent;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\SchoolClass;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Schema v55/v56 (Ensino Superior) — o regime de avaliação, as provas, as
 * classificações, as melhorias e as tentativas de exame das turmas que o exportador leciona.
 *
 * Levam-se SEMPRE que existam, esteja ou não ativa a capacidade `higher_education` da
 * organização: revogá-la fecha a área, mas os dados ficam, e a cópia de segurança tem de os levar.
 * Uma tentativa de exame nunca se apaga, por isso viajam todas, pela ordem em que foram
 * registadas, com as suas datas.
 *
 * Nunca leva `id`, `organization_id` nem ids de utilizadores: o regime aponta para a turma
 * (`class_ulid`), a prova para o regime, e cada classificação, melhoria ou tentativa para a prova
 * e/ou a inscrição, sempre por ulid. Quem registou viaja como email. Os valores DECIMAL viajam
 * como texto exato («9.50»), nunca como número de vírgula flutuante.
 */
class HigherEducationBackupRows
{
    /**
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, Enrollment>  $enrollments
     * @return array{regimes: list<array<string, mixed>>, components: list<array<string, mixed>>, scores: list<array<string, mixed>>, improvements: list<array<string, mixed>>, attempts: list<array<string, mixed>>, events: list<array<string, mixed>>, corrections: list<array<string, mixed>>, grids: list<array<string, mixed>>}
     */
    public function for(Collection $classes, Collection $enrollments): array
    {
        $classUlids = $classes->pluck('ulid', 'id');
        $enrollmentUlids = $enrollments->pluck('ulid', 'id');

        $regimes = HigherEducationRegime::query()->whereIn('class_id', $classUlids->keys())->orderBy('id')->get();
        $components = HigherEducationComponent::query()->whereIn('regime_id', $regimes->pluck('id'))->orderBy('regime_id')->orderBy('position')->orderBy('id')->get();
        $scores = HigherEducationComponentScore::query()->whereIn('component_id', $components->pluck('id'))->orderBy('id')->get();
        $improvements = HigherEducationImprovement::query()->whereIn('class_id', $classUlids->keys())->orderBy('id')->get();
        $attempts = HigherEducationExamAttempt::query()->whereIn('class_id', $classUlids->keys())->orderBy('id')->get();
        $events = HigherEducationScoreEvent::query()->whereIn('class_id', $classUlids->keys())->orderBy('id')->get();
        $corrections = HigherEducationCorrection::query()->whereIn('class_id', $classUlids->keys())->orderBy('id')->get();

        $recorderEmails = User::query()->withoutGlobalScopes()
            ->whereIn('id', $scores->pluck('recorded_by')->merge($improvements->pluck('recorded_by'))->merge($attempts->pluck('recorded_by'))->merge($events->pluck('recorded_by'))->merge($corrections->pluck('recorded_by'))->filter()->unique())
            ->pluck('email', 'id');
        $emailOf = fn (?int $userId): ?string => $userId === null ? null : $recorderEmails->get($userId);
        $moment = fn (?CarbonInterface $value): ?string => $value?->toIso8601String();

        $regimeUlids = $regimes->pluck('ulid', 'id');
        $componentUlids = $components->pluck('ulid', 'id');
        $attemptUlids = $attempts->pluck('ulid', 'id');

        $grids = $this->grids($classUlids, $enrollmentUlids, $componentUlids, $attemptUlids, $events->pluck('ulid', 'id'), $moment);

        return [
            'grids' => $grids,
            'regimes' => array_values($regimes->map(fn (HigherEducationRegime $regime): array => [
                'ulid' => $regime->ulid,
                'class_ulid' => $classUlids->get($regime->class_id),
                'global_minimum' => $regime->global_minimum,
                'improvement_max' => $regime->improvement_max,
                'exam_minimum' => $regime->exam_minimum,
                'exam_max_score' => $regime->exam_max_score,
                'portfolio_cap' => $regime->portfolio_cap,
                'criteria' => $regime->criteria,
                // Schema v56 — a revisão do regime: sobe a cada alteração gravada.
                'revision' => $regime->revision,
                'created_at' => $moment($regime->created_at),
                'updated_at' => $moment($regime->updated_at),
            ])->all()),
            'components' => array_values($components->map(fn (HigherEducationComponent $component): array => [
                'ulid' => $component->ulid,
                'regime_ulid' => $regimeUlids->get($component->regime_id),
                'label' => $component->label,
                'position' => $component->position,
                'weight' => $component->weight,
                'minimum_value' => $component->minimum_value,
                'minimum_base' => $component->minimum_base,
                'max_score' => $component->max_score,
                'allows_portfolio' => $component->allows_portfolio,
                'created_at' => $moment($component->created_at),
                'updated_at' => $moment($component->updated_at),
            ])->all()),
            'scores' => array_values($scores->filter(fn (HigherEducationComponentScore $score): bool => $enrollmentUlids->has($score->enrollment_id))
                ->map(fn (HigherEducationComponentScore $score): array => [
                    'component_ulid' => $componentUlids->get($score->component_id),
                    'enrollment_ulid' => $enrollmentUlids->get($score->enrollment_id),
                    'score' => $score->score,
                    // Schema v59 — a fração exata de uma classificação que veio de uma grelha.
                    'raw_points' => $score->raw_points,
                    'raw_max' => $score->raw_max,
                    'status' => $score->status,
                    'portfolio_points' => $score->portfolio_points,
                    'recorded_by_email' => $emailOf($score->recorded_by),
                    'created_at' => $moment($score->created_at),
                    'updated_at' => $moment($score->updated_at),
                ])->all()),
            'improvements' => array_values($improvements->filter(fn (HigherEducationImprovement $improvement): bool => $enrollmentUlids->has($improvement->enrollment_id))
                ->map(fn (HigherEducationImprovement $improvement): array => [
                    'class_ulid' => $classUlids->get($improvement->class_id),
                    'enrollment_ulid' => $enrollmentUlids->get($improvement->enrollment_id),
                    'value' => $improvement->value,
                    'justification' => $improvement->justification,
                    'recorded_by_email' => $emailOf($improvement->recorded_by),
                    'created_at' => $moment($improvement->created_at),
                    'updated_at' => $moment($improvement->updated_at),
                ])->all()),
            'attempts' => array_values($attempts->filter(fn (HigherEducationExamAttempt $attempt): bool => $enrollmentUlids->has($attempt->enrollment_id))
                ->map(fn (HigherEducationExamAttempt $attempt): array => [
                    'ulid' => $attempt->ulid,
                    'class_ulid' => $classUlids->get($attempt->class_id),
                    'enrollment_ulid' => $enrollmentUlids->get($attempt->enrollment_id),
                    'season' => $attempt->season,
                    'taken_on' => $attempt->taken_on?->toDateString(),
                    'score' => $attempt->score,
                    'raw_points' => $attempt->raw_points,
                    'raw_max' => $attempt->raw_max,
                    'status' => $attempt->status,
                    'recorded_by_email' => $emailOf($attempt->recorded_by),
                    'created_at' => $moment($attempt->created_at),
                    'updated_at' => $moment($attempt->updated_at),
                ])->all()),
            // Schema v56 — o histórico, pela ordem em que foi escrito (a revisão de uma célula é o último id).
            // Justificações e motivos viajam em claro, como as restantes colunas cifradas; só o ficheiro os vê.
            'events' => array_values($events->filter(fn (HigherEducationScoreEvent $event): bool => $enrollmentUlids->has($event->enrollment_id))
                ->map(fn (HigherEducationScoreEvent $event): array => [
                    'ulid' => $event->ulid,
                    'class_ulid' => $classUlids->get($event->class_id),
                    'enrollment_ulid' => $enrollmentUlids->get($event->enrollment_id),
                    'subject' => $event->subject,
                    'component_ulid' => $event->component_id === null ? null : $componentUlids->get($event->component_id),
                    'exam_attempt_ulid' => $event->exam_attempt_id === null ? null : $attemptUlids->get($event->exam_attempt_id),
                    'action' => $event->action,
                    'previous_status' => $event->previous_status,
                    'previous_value' => $event->previous_value,
                    'previous_portfolio_points' => $event->previous_portfolio_points,
                    'new_status' => $event->new_status,
                    'new_value' => $event->new_value,
                    'new_portfolio_points' => $event->new_portfolio_points,
                    'max_score' => $event->max_score,
                    'justification' => $event->justification,
                    'reason' => $event->reason,
                    'operation_ulid' => $event->operation_ulid,
                    'recorded_by_email' => $emailOf($event->recorded_by),
                    'created_at' => $moment($event->created_at),
                ])->all()),
            'corrections' => array_values($corrections
                ->filter(fn (HigherEducationCorrection $correction): bool => $correction->enrollment_id === null || $enrollmentUlids->has($correction->enrollment_id))
                ->map(fn (HigherEducationCorrection $correction): array => [
                    'ulid' => $correction->ulid,
                    'class_ulid' => $classUlids->get($correction->class_id),
                    'enrollment_ulid' => $correction->enrollment_id === null ? null : $enrollmentUlids->get($correction->enrollment_id),
                    'kind' => $correction->kind,
                    'previous' => $correction->previous,
                    'new' => $correction->new,
                    'reason' => $correction->reason,
                    'recorded_by_email' => $emailOf($correction->recorded_by),
                    'created_at' => $moment($correction->created_at),
                ])->all()),
        ];
    }

    /**
     * Schema v59 — as grelhas de correção por questões, cada uma com as suas questões, células e
     * estados lá dentro: uma grelha só se restaura inteira.
     *
     * @param  Collection<int|string, string>  $classUlids
     * @param  Collection<int|string, string>  $enrollmentUlids
     * @param  Collection<int|string, string>  $componentUlids
     * @param  Collection<int|string, string>  $attemptUlids
     * @param  Collection<int|string, string>  $eventUlids
     * @param  \Closure(?CarbonInterface): ?string  $moment
     * @return list<array<string, mixed>>
     */
    private function grids(Collection $classUlids, Collection $enrollmentUlids, Collection $componentUlids, Collection $attemptUlids, Collection $eventUlids, \Closure $moment): array
    {
        $grids = HigherEducationGrid::query()->whereIn('class_id', $classUlids->keys())->with(['items', 'cells', 'students'])->orderBy('id')->get();
        $emails = User::query()->withoutGlobalScopes()
            ->whereIn('id', $grids->flatMap(fn (HigherEducationGrid $grid) => $grid->cells->pluck('updated_by')->merge($grid->students->pluck('updated_by'))->push($grid->confirmed_by))->filter()->unique())
            ->pluck('email', 'id');

        return array_values($grids->map(function (HigherEducationGrid $grid) use ($classUlids, $enrollmentUlids, $componentUlids, $attemptUlids, $eventUlids, $emails, $moment): array {
            $itemUlids = $grid->items->pluck('ulid', 'id');

            return [
                'ulid' => $grid->ulid,
                'class_ulid' => $classUlids->get($grid->class_id),
                'component_ulid' => $grid->component_id === null ? null : $componentUlids->get($grid->component_id),
                'season' => $grid->season,
                'applied_on' => $grid->applied_on?->toDateString(),
                'revision' => $grid->revision,
                'confirmed_at' => $moment($grid->confirmed_at),
                'confirmed_by_email' => $grid->confirmed_by === null ? null : $emails->get($grid->confirmed_by),
                'created_at' => $moment($grid->created_at),
                'updated_at' => $moment($grid->updated_at),
                'items' => array_values($grid->items->map(fn (HigherEducationGridItem $item): array => [
                    'ulid' => $item->ulid,
                    'position' => $item->position,
                    'group_label' => $item->group_label,
                    'label' => $item->label,
                    'max_points' => $item->max_points,
                    'criterion_note' => $item->criterion_note,
                ])->all()),
                'cells' => array_values($grid->cells->filter(fn (HigherEducationGridCell $cell): bool => $enrollmentUlids->has($cell->enrollment_id))
                    ->map(fn (HigherEducationGridCell $cell): array => [
                        'item_ulid' => $itemUlids->get($cell->item_id),
                        'enrollment_ulid' => $enrollmentUlids->get($cell->enrollment_id),
                        'state' => $cell->state,
                        'points' => $cell->points,
                        'version' => $cell->version,
                        'updated_by_email' => $cell->updated_by === null ? null : $emails->get($cell->updated_by),
                    ])->all()),
                'students' => array_values($grid->students->filter(fn (HigherEducationGridStudent $student): bool => $enrollmentUlids->has($student->enrollment_id))
                    ->map(fn (HigherEducationGridStudent $student): array => [
                        'enrollment_ulid' => $enrollmentUlids->get($student->enrollment_id),
                        'status' => $student->status,
                        'comment' => $student->comment,
                        'comment_version' => $student->comment_version,
                        'version' => $student->version,
                        'transferred_event_ulid' => $student->transferred_event_id === null ? null : $eventUlids->get($student->transferred_event_id),
                        'transferred_attempt_ulid' => $student->transferred_attempt_id === null ? null : $attemptUlids->get($student->transferred_attempt_id),
                        'updated_by_email' => $student->updated_by === null ? null : $emails->get($student->updated_by),
                    ])->all()),
            ];
        })->all());
    }
}
