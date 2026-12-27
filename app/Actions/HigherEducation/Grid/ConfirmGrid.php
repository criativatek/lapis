<?php

namespace App\Actions\HigherEducation\Grid;

use App\Actions\HigherEducation\SaveHigherEducationClassifications;
use App\Actions\HigherEducation\SaveHigherEducationExamAttempt;
use App\Models\Enrollment;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridStudent;
use App\Models\HigherEducationRegime;
use App\Models\User;
use App\Services\HigherEducation\Grid\GridReview;
use App\Services\HigherEducation\Grid\GridState;
use App\Services\HigherEducation\ScoreHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Transfere para a pauta as linhas que o docente escolheu na conferência, pelos MESMOS caminhos do
 * lançamento direto (revisões, histórico com o valor anterior, autor e data).
 *
 * Tudo ou nada: se a grelha ou a pauta mudaram depois da conferência, se uma linha está por
 * corrigir, ou se uma classificação lançada à mão não foi expressamente marcada para substituição,
 * nada se grava.
 */
class ConfirmGrid
{
    public function __construct(
        private readonly GridReview $review,
        private readonly GridState $state,
        private readonly ScoreHistory $history,
        private readonly SaveHigherEducationClassifications $saveClassifications,
        private readonly SaveHigherEducationExamAttempt $saveExam,
    ) {}

    /**
     * @param  list<array{enrollment: string, key: string, revision?: int|null, replace?: bool}>  $requested
     * @return int Quantas classificações passaram para a pauta.
     */
    public function execute(HigherEducationGrid $grid, array $requested, User $actor): int
    {
        return DB::transaction(function () use ($grid, $requested, $actor): int {
            // A mesma ordem de bloqueio das outras escritas: regime primeiro.
            HigherEducationRegime::query()->where('class_id', $grid->class_id)->lockForUpdate()->firstOrFail();
            $locked = HigherEducationGrid::query()->whereKey($grid->getKey())->lockForUpdate()->firstOrFail();
            $class = $locked->schoolClass;

            $closed = $this->state->closedReason($class);
            if ($closed !== null) {
                throw ValidationException::withMessages(['confirm' => $closed]);
            }

            $rows = collect($this->review->rows($locked))->keyBy('enrollment');
            $planned = [];
            foreach ($requested as $request) {
                $row = $rows->get($request['enrollment']);
                if ($row === null) {
                    throw ValidationException::withMessages(['confirm' => __('Um dos estudantes já não está inscrito nesta unidade. Atualize a conferência.')]);
                }
                if ($row['action'] === 'same') {
                    continue;
                }
                if ($row['action'] === 'none') {
                    throw ValidationException::withMessages(['confirm' => "{$row['name']}: {$row['reason']}"]);
                }
                if ($row['key'] !== $request['key'] || $row['revision'] !== (isset($request['revision']) ? (int) $request['revision'] : null)) {
                    throw ValidationException::withMessages(['confirm' => __(':name: a grelha ou a pauta mudaram depois desta conferência. Nada foi gravado; confira de novo.', ['name' => $row['name']])]);
                }
                if ($row['action'] === 'replace' && ! ($request['replace'] ?? false)) {
                    throw ValidationException::withMessages(['confirm' => __(':name: já tem uma classificação lançada à mão. Confirme expressamente a substituição.', ['name' => $row['name']])]);
                }
                $planned[] = $row;
            }

            if ($planned === []) {
                return 0;
            }

            $locked->isExam() ? $this->transferExam($locked, $planned, $actor) : $this->transferComponent($locked, $planned, $actor);
            $locked->update(['confirmed_at' => now(), 'confirmed_by' => $actor->getKey()]);

            return count($planned);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $planned
     */
    private function transferComponent(HigherEducationGrid $grid, array $planned, User $actor): void
    {
        $component = HigherEducationComponent::query()->whereKey($grid->component_id)->sole();
        $scores = [];
        $sources = [];

        foreach ($planned as $row) {
            $absent = $row['status'] === HigherEducationGridStudent::STATUS_ABSENT;
            $scores[] = [
                'enrollment' => $row['enrollment'],
                'component' => $component->ulid,
                'score' => $row['value'],
                'status' => $absent ? 'absent' : 'recorded',
                'portfolio_points' => $absent ? null : $row['portfolio_points'],
                'revision' => $row['revision'],
            ];
            $sources["{$row['enrollment']}|{$component->ulid}"] = [
                'raw_points' => $absent ? null : $row['obtained'],
                'raw_max' => $absent ? null : $row['applicable'],
                'reason' => $absent
                    ? __('Grelha de correção: faltou.')
                    : __('Grelha de correção: :obtained em :applicable pontos.', ['obtained' => str_replace('.', ',', $row['obtained']), 'applicable' => str_replace('.', ',', $row['applicable'])]),
            ];
        }

        $this->saveClassifications->execute($grid->schoolClass, $scores, [], $actor, (string) Str::ulid(), $sources);

        $revisions = $this->history->scoreRevisions($grid->schoolClass);
        foreach ($planned as $row) {
            $this->remember($grid, $row['enrollment_id'], ['transferred_event_id' => $revisions[ScoreHistory::scoreKey($row['enrollment_id'], $component->id)] ?? null]);
        }
    }

    /**
     * Cada grelha de exame é UMA tentativa da sua época: as das outras épocas não são tocadas.
     *
     * @param  list<array<string, mixed>>  $planned
     */
    private function transferExam(HigherEducationGrid $grid, array $planned, User $actor): void
    {
        foreach ($planned as $row) {
            $absent = $row['status'] === HigherEducationGridStudent::STATUS_ABSENT;
            $data = ['season' => $grid->season, 'score' => $row['value'], 'status' => $absent ? 'absent' : 'recorded'];
            if ($grid->applied_on !== null) {
                $data['taken_on'] = $grid->applied_on->toDateString();
            }
            $source = ['raw_points' => $absent ? null : $row['obtained'], 'raw_max' => $absent ? null : $row['applicable']];
            $enrollment = Enrollment::query()->whereKey($row['enrollment_id'])->sole();

            if ($row['attempt_id'] === null) {
                $attempt = $this->saveExam->create($grid->schoolClass, $enrollment, $data, $actor, $source);
            } else {
                $attempt = HigherEducationExamAttempt::query()->where('class_id', $grid->class_id)->whereKey($row['attempt_id'])->sole();
                $this->saveExam->update($grid->schoolClass, $attempt, [...$data, 'revision' => $row['revision']], $actor, $source);
            }

            $this->remember($grid, $row['enrollment_id'], ['transferred_attempt_id' => $attempt->id]);
        }
    }

    /**
     * @param  array<string, int|null>  $attributes
     */
    private function remember(HigherEducationGrid $grid, int $enrollmentId, array $attributes): void
    {
        HigherEducationGridStudent::query()->updateOrCreate(['grid_id' => $grid->id, 'enrollment_id' => $enrollmentId], $attributes);
    }
}
