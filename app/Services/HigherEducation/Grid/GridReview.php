<?php

namespace App\Services\HigherEducation\Grid;

use App\Domain\HigherEducation\GridFraction;
use App\Domain\HigherEducation\GridTally;
use App\Models\Enrollment;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridStudent;
use App\Models\HigherEducationRegime;
use App\Models\User;
use App\Services\HigherEducation\ScoreHistory;
use Illuminate\Support\Collection;

/**
 * A conferência: para cada estudante, o que a grelha dá, o que está na pauta (e de onde veio) e o
 * que a confirmação faria. É também o que a confirmação volta a calcular antes de gravar.
 *
 * Ações: `create` (não há classificação), `update` (a que lá está veio desta grelha), `replace` (foi
 * lançada à mão) e `relaunch` (foi apagada à mão) — estas duas só com confirmação expressa —, `same` (já coincidem) e `none` (nada a transferir).
 */
class GridReview
{
    public function __construct(private readonly GridState $state, private readonly ScoreHistory $history) {}

    /**
     * A escala em que a classificação é registada: a cotação da prova no regime, ou a do exame.
     *
     * @return numeric-string
     */
    public function scale(HigherEducationGrid $grid): string
    {
        if ($grid->isExam()) {
            return HigherEducationRegime::query()->where('class_id', $grid->class_id)->sole()->exam_max_score;
        }

        return HigherEducationComponent::query()->whereKey($grid->component_id)->sole()->max_score;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(HigherEducationGrid $grid): array
    {
        $grid->loadMissing('items', 'schoolClass');
        $enrollments = $this->state->enrollments($grid->schoolClass);
        $maxima = $this->state->maxima($grid);
        $cells = $this->state->cells($grid);
        $students = $this->state->students($grid);
        $scale = $this->scale($grid);
        $current = $grid->isExam() ? $this->examRecords($grid) : $this->componentRecords($grid);
        // Uma classificação apagada deixa revisão: a confirmação tem de partir dela.
        $revisions = $grid->isExam() ? [] : $this->history->scoreRevisions($grid->schoolClass);
        $names = User::query()->whereIn('id', collect($current)->flatten(1)->pluck('recorded_by')->filter()->unique())->pluck('name', 'id');

        return array_values($enrollments->map(function (Enrollment $enrollment) use ($grid, $maxima, $cells, $students, $scale, $current, $names, $revisions): array {
            $student = $students->get($enrollment->id);
            $tally = $this->state->tally($maxima, $cells[$enrollment->id] ?? []);
            $status = $student->status ?? HigherEducationGridStudent::STATUS_PENDING;
            $grade = $this->grade($status, $tally, $scale);
            $records = collect($current[$enrollment->id] ?? []);
            $record = $this->recordFor($grid, $student, $records);
            $revision = $record === null
                ? ($grid->isExam() ? null : $revisions[ScoreHistory::scoreKey($enrollment->id, (int) $grid->component_id)] ?? null)
                : $record['revision'];
            [$action, $reason] = $this->action($grid, $grade, $tally, $record, $records, $student, $scale);
            // Sem classificação mas com histórico: alguém a apagou. Não volta a entrar sem ser marcada.
            if ($action === 'create' && $revision !== null) {
                $action = 'relaunch';
            }

            return [
                'enrollment' => $enrollment->ulid,
                'enrollment_id' => $enrollment->id,
                'name' => $enrollment->student->identity->display_name ?? '',
                'number' => $enrollment->student->identity?->school_number,
                'status' => $grade['status'],
                'obtained' => $tally->obtained,
                'applicable' => $tally->applicable,
                'corrected' => $tally->corrected,
                'pending' => $tally->pending(),
                'percent' => $tally->provisionalPercent(),
                'value' => $grade['value'],
                // Tudo o que o docente viu: se o valor ou a escala mudarem, a confirmação é recusada.
                'key' => "{$grade['status']}:{$tally->obtained}/{$tally->applicable}:{$grade['value']}:{$scale}",
                'current' => $record === null ? null : [
                    'status' => $record['status'],
                    'value' => $record['score'],
                    'origin' => $record['from_grid'] ? 'grid' : 'manual',
                    'by' => $names->get($record['recorded_by']),
                    'at' => $record['at'],
                ],
                'revision' => $revision,
                'attempt_id' => $record['attempt_id'] ?? null,
                'portfolio_points' => $record['portfolio_points'] ?? null,
                'action' => $action,
                'reason' => $reason,
                // Várias tentativas válidas e nenhuma desta grelha: nenhuma delas é «a» da pauta.
                'ambiguous' => $ambiguous = $grid->isExam() && $records->count() > 1 && ($record === null || $student?->transferred_attempt_id === null),
                // O que se diz estar na pauta: se a tentativa desta grelha foi anulada e resta uma válida, é essa.
                'on_sheet' => $ambiguous ? null : ($record ?? $records->first()),
            ];
        })->all());
    }

    /**
     * @param  numeric-string  $scale
     * @return array{status: string, value: numeric-string|null}
     */
    private function grade(string $status, GridTally $tally, string $scale): array
    {
        if ($status !== HigherEducationGridStudent::STATUS_PENDING) {
            return ['status' => $status, 'value' => null];
        }
        if ($tally->isComplete()) {
            return ['status' => 'complete', 'value' => $tally->onScale($scale)];
        }

        return ['status' => $tally->isStarted() ? 'incomplete' : 'not_started', 'value' => null];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $records
     * @return array<string, mixed>|null
     */
    private function recordFor(HigherEducationGrid $grid, ?HigherEducationGridStudent $student, Collection $records): ?array
    {
        if ($grid->isExam() && $student?->transferred_attempt_id !== null) {
            return $records->firstWhere('attempt_id', $student->transferred_attempt_id);
        }

        return $records->first();
    }

    /**
     * @param  array{status: string, value: numeric-string|null}  $grade
     * @param  array<string, mixed>|null  $record
     * @param  Collection<int, array<string, mixed>>  $records
     * @param  numeric-string  $scale
     * @return array{0: string, 1: string|null}
     */
    private function action(HigherEducationGrid $grid, array $grade, GridTally $tally, ?array $record, Collection $records, ?HigherEducationGridStudent $student, string $scale): array
    {
        if ($grade['status'] === HigherEducationGridStudent::STATUS_EXCUSED) {
            return ['none', $record === null
                ? __('Dispensado: o regime não define dispensa numa prova. Nada é transferido.')
                : __('Dispensado: a classificação que já está na pauta mantém-se. Se não deve contar, altere-a na unidade.')];
        }
        if ($grade['status'] === 'incomplete' || $grade['status'] === 'not_started') {
            return ['none', $record === null
                ? __('Falta corrigir: nada é transferido.')
                : __('Falta corrigir: a pauta mantém o que lá está.')];
        }
        // A tentativa que esta grelha criou foi entretanto anulada: repõe-se na unidade, não aqui.
        if ($grid->isExam() && $student?->transferred_attempt_id !== null && $record === null) {
            return ['none', __('A tentativa registada por esta grelha foi anulada. Reponha-a na unidade antes de confirmar.')];
        }
        if ($grid->isExam() && $student?->transferred_attempt_id === null && $records->count() > 1) {
            return ['none', __('Há várias tentativas nesta época. Resolva-as na unidade antes de confirmar.')];
        }
        if ($record === null) {
            return ['create', null];
        }
        if ($this->matches($grade, $tally, $record, $scale)) {
            return ['same', null];
        }
        // Os pontos de carteira já lançados não podem passar da classificação: a gravação recusaria o lote.
        $portfolio = $record['portfolio_points'];
        if ($grade['value'] !== null && $portfolio !== null && bccomp($portfolio, $grade['value'], 2) > 0) {
            return ['none', __('Tem :points pontos de carteira, mais do que a classificação da grelha (:value). Ajuste a carteira na unidade antes de confirmar.', [
                'points' => str_replace('.', ',', $portfolio), 'value' => str_replace('.', ',', $grade['value']),
            ])];
        }

        return [$record['from_grid'] ? 'update' : 'replace', null];
    }

    /**
     * @param  array{status: string, value: numeric-string|null}  $grade
     * @param  array<string, mixed>  $record
     * @param  numeric-string  $scale
     */
    private function matches(array $grade, GridTally $tally, array $record, string $scale): bool
    {
        if ($grade['status'] === HigherEducationGridStudent::STATUS_ABSENT) {
            return $record['status'] === 'absent';
        }
        if ($record['status'] !== 'recorded' || $record['score'] === null) {
            return false;
        }
        if (GridFraction::applies($record['score'], $record['raw_points'], $record['raw_max'], $scale)) {
            // Mesma fração: obtido × base registada = registado × aplicável.
            return bccomp(bcmul($tally->obtained, $record['raw_max'], 4), bcmul($record['raw_points'], $tally->applicable, 4), 4) === 0;
        }

        return bccomp(bcmul($record['score'], $tally->applicable, 4), bcmul($tally->obtained, $scale, 4), 4) === 0;
    }

    /**
     * A classificação da prova de cada estudante. É «da grelha» quando a última linha do histórico
     * dessa célula é a que a confirmação escreveu; qualquer alteração posterior torna-a manual.
     *
     * @return array<int|string, list<array<string, mixed>>> Por enrollment_id.
     */
    private function componentRecords(HigherEducationGrid $grid): array
    {
        $revisions = $this->history->scoreRevisions($grid->schoolClass);
        $transferred = $grid->students()->whereNotNull('transferred_event_id')->pluck('transferred_event_id', 'enrollment_id');

        return HigherEducationComponentScore::query()->where('component_id', $grid->component_id)->get()
            ->keyBy('enrollment_id')
            ->map(function (HigherEducationComponentScore $score) use ($grid, $revisions, $transferred): array {
                $revision = $revisions[ScoreHistory::scoreKey($score->enrollment_id, (int) $grid->component_id)] ?? null;

                return [[
                    'status' => $score->status,
                    'score' => $score->score,
                    'raw_points' => $score->raw_points,
                    'raw_max' => $score->raw_max,
                    'portfolio_points' => $score->portfolio_points,
                    'recorded_by' => $score->recorded_by,
                    'at' => $score->updated_at?->toIso8601String(),
                    'revision' => $revision,
                    'attempt_id' => null,
                    'from_grid' => $revision !== null && (int) $transferred->get($score->enrollment_id) === $revision,
                ]];
            })->all();
    }

    /**
     * As tentativas não anuladas da época desta grelha.
     *
     * @return array<int|string, list<array<string, mixed>>> Por enrollment_id.
     */
    private function examRecords(HigherEducationGrid $grid): array
    {
        $revisions = $this->history->examRevisions($grid->schoolClass);
        $transferred = $grid->students()->whereNotNull('transferred_attempt_id')->get()->keyBy('enrollment_id');

        return HigherEducationExamAttempt::query()->where('class_id', $grid->class_id)->where('season', $grid->season)
            ->where('status', '!=', HigherEducationExamAttempt::STATUS_ANNULLED)->orderBy('id')->get()
            ->groupBy('enrollment_id')
            ->map(fn (Collection $attempts): array => array_values($attempts->map(fn (HigherEducationExamAttempt $attempt): array => [
                'status' => $attempt->status,
                'score' => $attempt->score,
                'raw_points' => $attempt->raw_points,
                'raw_max' => $attempt->raw_max,
                'portfolio_points' => null,
                'recorded_by' => $attempt->recorded_by,
                'at' => $attempt->updated_at?->toIso8601String(),
                'revision' => $revisions[$attempt->id] ?? null,
                'attempt_id' => $attempt->id,
                // «Da grelha» só enquanto a última linha do histórico for a que a confirmação escreveu,
                // tal como na prova: uma falta marcada à mão também é manual.
                'from_grid' => $transferred->get($attempt->enrollment_id)?->transferred_attempt_id === $attempt->id
                    && isset($revisions[$attempt->id])
                    && $transferred->get($attempt->enrollment_id)->transferred_event_id === $revisions[$attempt->id],
            ])->all()))->all();
    }
}
