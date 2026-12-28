<?php

namespace App\Actions\HigherEducation\Grid;

use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridCell;
use App\Models\HigherEducationGridItem;
use App\Models\HigherEducationGridStudent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A gravação automática da grelha: só as células e os estados que mudaram, cada um com a versão que
 * o docente via.
 *
 * Cada célula responde por si (uma pontuação inválida não impede as outras):
 *  - acima da cotação ou negativa → erro, nada se grava nessa célula;
 *  - igual ao que já está → aceite (um reenvio depois de uma ligação que falhou não é um conflito);
 *  - versão diferente da atual → conflito: outra janela ou outro aparelho gravou primeiro, e o
 *    valor mais recente nunca é substituído por um rascunho antigo.
 *
 * Gravar uma célula não classifica ninguém: a pauta só muda com a confirmação.
 */
class SaveGridCells
{
    /** Até duas casas; o sinal é aceite para poder dizer «negativa» em vez de «inválida». */
    private const POINTS = '/^-?\d{1,4}(?:[.,]\d{1,2})?$/';

    /**
     * @param  list<array{enrollment: string, item: string, state: string, points?: string|int|float|null, version?: int|null}>  $cells
     * @param  list<array{enrollment: string, status: string, version?: int|null}>  $students
     * @return array{cells: list<array<string, mixed>>, students: list<array<string, mixed>>}
     */
    public function execute(HigherEducationGrid $grid, array $cells, array $students, User $actor): array
    {
        return DB::transaction(function () use ($grid, $cells, $students, $actor): array {
            // Um lote de cada vez por grelha.
            $locked = HigherEducationGrid::query()->whereKey($grid->getKey())->lockForUpdate()->firstOrFail();
            $enrollmentIds = $locked->schoolClass->enrollments()->notAnnulled()->pluck('id', 'ulid');
            $items = $locked->items()->get()->keyBy('ulid');

            $requested = array_values(array_filter(array_map(fn (array $cell) => $enrollmentIds->get($cell['enrollment']), $cells)));
            $current = [];
            foreach (HigherEducationGridCell::query()->where('grid_id', $locked->id)->whereIn('enrollment_id', $requested)->get() as $stored) {
                $current[$stored->enrollment_id][$stored->item_id] = $stored;
            }

            $cellResults = [];
            foreach ($cells as $cell) {
                $enrollmentId = $enrollmentIds->get($cell['enrollment']);
                $item = $items->get($cell['item']);
                $key = ['enrollment' => $cell['enrollment'], 'item' => $cell['item']];

                if ($enrollmentId === null || ! $item instanceof HigherEducationGridItem) {
                    $cellResults[] = [...$key, 'result' => 'error', 'message' => __('O estudante ou a questão já não existe nesta grelha. Atualize a página.')];

                    continue;
                }

                [$points, $problem] = $this->points($cell, $item);
                if ($problem !== null) {
                    $cellResults[] = [...$key, 'result' => 'error', 'message' => $problem];

                    continue;
                }

                $stored = $current[$enrollmentId][$item->id] ?? null;
                $state = $cell['state'];
                $same = ($stored->state ?? HigherEducationGridCell::STATE_PENDING) === $state
                    && ($points === null ? $stored?->points === null : $stored?->points !== null && bccomp($stored->points, $points, 2) === 0);

                if (! $same && (int) ($cell['version'] ?? 0) !== ($stored->version ?? 0)) {
                    $cellResults[] = [...$key, 'result' => 'conflict', 'state' => $stored->state ?? HigherEducationGridCell::STATE_PENDING, 'points' => $stored?->points, 'version' => $stored->version ?? 0];

                    continue;
                }

                if (! $same) {
                    $stored ??= new HigherEducationGridCell(['grid_id' => $locked->id, 'item_id' => $item->id, 'enrollment_id' => $enrollmentId, 'version' => 0]);
                    $stored->fill(['state' => $state, 'points' => $points, 'version' => $stored->version + 1, 'updated_by' => $actor->getKey()])->save();
                    $current[$enrollmentId][$item->id] = $stored;
                }

                $cellResults[] = [...$key, 'result' => 'saved', 'state' => $state, 'points' => $points, 'version' => $stored->version ?? 0];
            }

            $studentResults = [];
            foreach ($students as $student) {
                $enrollmentId = $enrollmentIds->get($student['enrollment']);
                $key = ['enrollment' => $student['enrollment']];
                if ($enrollmentId === null) {
                    $studentResults[] = [...$key, 'result' => 'error', 'message' => __('O estudante já não está inscrito nesta unidade. Atualize a página.')];

                    continue;
                }

                $stored = HigherEducationGridStudent::query()->where('grid_id', $locked->id)->where('enrollment_id', $enrollmentId)->first();
                $same = ($stored->status ?? HigherEducationGridStudent::STATUS_PENDING) === $student['status'];
                if (! $same && (int) ($student['version'] ?? 0) !== ($stored->version ?? 0)) {
                    $studentResults[] = [...$key, 'result' => 'conflict', 'status' => $stored->status ?? HigherEducationGridStudent::STATUS_PENDING, 'version' => $stored->version ?? 0];

                    continue;
                }
                if (! $same) {
                    $stored ??= new HigherEducationGridStudent(['grid_id' => $locked->id, 'enrollment_id' => $enrollmentId, 'version' => 0]);
                    $stored->fill(['status' => $student['status'], 'version' => $stored->version + 1, 'updated_by' => $actor->getKey()])->save();
                }
                $studentResults[] = [...$key, 'result' => 'saved', 'status' => $student['status'], 'version' => $stored->version ?? 0];
            }

            return ['cells' => $cellResults, 'students' => $studentResults];
        });
    }

    /**
     * @param  array{state: string, points?: string|int|float|null}  $cell
     * @return array{0: numeric-string|null, 1: string|null} A pontuação a gravar, ou o problema.
     */
    private function points(array $cell, HigherEducationGridItem $item): array
    {
        if ($cell['state'] !== HigherEducationGridCell::STATE_SCORED) {
            return [null, null];
        }

        $text = trim((string) ($cell['points'] ?? ''));
        if (preg_match(self::POINTS, $text) !== 1) {
            return [null, __('Escreva uma pontuação com um máximo de duas casas decimais.')];
        }

        /** @var numeric-string $points */
        $points = str_replace(',', '.', $text);
        if (bccomp($points, '0', 2) < 0) {
            return [null, __('A pontuação não pode ser negativa.')];
        }
        if (bccomp($points, $item->max_points, 2) > 0) {
            return [null, __('A pontuação excede a cotação da questão (:max).', ['max' => str_replace('.', ',', $item->max_points)])];
        }

        return [bcadd($points, '0', 2), null];
    }
}
