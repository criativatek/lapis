<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\Accompaniment;
use App\Models\GoalIndicatorType;
use App\Models\GoalStatus;
use App\Models\Organization;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\StudentGoalReview;
use App\Models\TimetableActivitySession;
use App\Models\User;

/**
 * Escreve os `student_goals` que o plano classificou como `new` (schema v36), DEPOIS dos
 * acompanhamentos e das sessões das outras atividades. Só numa organização pessoal (o
 * plano já o garantiu) e sempre em nome da conta que confirma: autora, responsável
 * quando o ficheiro diz que o exportador o era, autora das observações e das revisões.
 *
 * O aluno é o do acompanhamento-âncora. Os textos leem-se do instantâneo canónico pelo
 * ulid (as linhas do plano, que chegam à pré-visualização, nunca os levam). Uma sessão do
 * diário liga-se se este restauro a escreveu, ou se o destino já a tem com esse ulid; senão a observação fica sem
 * ligação (a pré-visualização já o disse).
 */
class WriteStudentGoals
{
    use ResolvesWrittenReferences;

    /**
     * Schema v43 — the goals this restore wrote or found, by the FILE's ulid (also when they were
     * written under a fresh one): the references to the library resources point at them.
     *
     * @var array<string, int>
     */
    public array $writtenByUlid = [];

    /**
     * @param  array<int, array<string, mixed>>  $rows  the plan rows
     * @param  array<int, array<string, mixed>>  $canonical  the snapshot's goals
     * @param  array<string, int>  $accompanimentsByUlid  the accompaniments this restore wrote or found, by the file's ulid
     * @param  array<string, int>  $sessionsByUlid  the diary sessions this restore wrote or found, by the file's ulid
     */
    public function write(array $rows, array $canonical, array $accompanimentsByUlid, array $sessionsByUlid, Organization $organization, User $actor): int
    {
        $details = collect($canonical)->keyBy('ulid');
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] === 'existing' && isset($row['existing_id'])) {
                $this->writtenByUlid[(string) $row['ulid']] = (int) $row['existing_id'];
            }

            if ($row['classification'] !== 'new') {
                continue;
            }

            $detail = $details->get($row['ulid']);

            if ($detail === null) {
                continue;
            }

            $anchorId = $accompanimentsByUlid[(string) $row['accompaniment_ulid']]
                ?? Accompaniment::query()->where('ulid', $row['accompaniment_ulid'])->where('user_id', $actor->getKey())->value('id');
            $anchor = $anchorId === null ? null : Accompaniment::query()->whereKey((int) $anchorId)->first();

            if ($anchor === null) {
                continue;
            }

            $goal = new StudentGoal;
            $goal->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organization->getKey(),
                'student_id' => $anchor->student_id,
                'accompaniment_id' => $anchor->getKey(),
                'created_by' => $actor->getKey(),
                'area' => $detail['area'],
                'description' => $detail['description'],
                'initial_situation' => $detail['initial_situation'],
                'expected_outcome' => $detail['expected_outcome'],
                'starts_on' => $detail['starts_on'],
                'due_on' => $detail['due_on'],
                'strategies' => $detail['strategies'],
                'monitoring_criteria' => $detail['monitoring_criteria'],
                'indicator_type' => GoalIndicatorType::from($detail['indicator_type']),
                'indicator_unit' => $detail['indicator_unit'],
                'indicator_target' => $detail['indicator_target'],
                'status' => GoalStatus::from($detail['status']),
                'status_changed_on' => $detail['status_changed_on'],
                'status_changed_by' => $detail['status_changed_on'] === null ? null : $actor->getKey(),
                'share_with_class_teachers' => $detail['share_with_class_teachers'],
            ]);
            $goal->save();
            $this->writtenByUlid[(string) $row['ulid']] = (int) $goal->getKey();

            if ($detail['exporter_responsible']) {
                $goal->responsibles()->attach($actor->getKey());
            }

            foreach ($detail['observations'] as $observation) {
                $line = new StudentGoalObservation;
                $line->forceFill([
                    'ulid' => $this->freeUlid(StudentGoalObservation::class, (string) $observation['ulid']),
                    'organization_id' => $organization->getKey(),
                    'student_goal_id' => $goal->getKey(),
                    'observed_on' => $observation['observed_on'],
                    'value' => $observation['value'],
                    'scale_level' => $observation['scale_level'],
                    'autonomy_level' => $observation['autonomy_level'],
                    'performance' => $observation['performance'],
                    'note' => $observation['note'],
                    'timetable_activity_session_id' => $observation['occurrence_ulid'] === null
                        ? null
                        : ($sessionsByUlid[(string) $observation['occurrence_ulid']]
                            ?? TimetableActivitySession::query()->where('ulid', $observation['occurrence_ulid'])->value('id')),
                    'created_by' => $actor->getKey(),
                ])->save();
            }

            // Schema v37 — the sessions where the goal was worked: linked where they exist here.
            $worked = [];

            foreach ((array) ($detail['worked_in_occurrence_ulids'] ?? []) as $occurrenceUlid) {
                $sessionId = $sessionsByUlid[(string) $occurrenceUlid]
                    ?? TimetableActivitySession::query()->where('ulid', $occurrenceUlid)->where('user_id', $actor->getKey())->value('id');

                if ($sessionId !== null) {
                    $worked[] = (int) $sessionId;
                }
            }

            if ($worked !== []) {
                $goal->workedInSessions()->syncWithoutDetaching(array_values(array_unique($worked)));
            }

            foreach ($detail['reviews'] as $review) {
                $line = new StudentGoalReview;
                $line->forceFill([
                    'ulid' => $this->freeUlid(StudentGoalReview::class, (string) $review['ulid']),
                    'organization_id' => $organization->getKey(),
                    'student_goal_id' => $goal->getKey(),
                    'reviewed_on' => $review['reviewed_on'],
                    'decision' => $review['decision'],
                    'grounds' => $review['grounds'],
                    'reviewed_by' => $actor->getKey(),
                ])->save();
            }

            $created++;
        }

        return $created;
    }

    /**
     * O ulid do ficheiro quando ainda está livre em toda a aplicação; senão, um novo.
     *
     * @param  class-string<StudentGoalObservation|StudentGoalReview>  $model
     */
    private function freeUlid(string $model, string $ulid): ?string
    {
        return $model::query()->withoutGlobalScopes()->where('ulid', $ulid)->exists() ? null : $ulid;
    }
}
