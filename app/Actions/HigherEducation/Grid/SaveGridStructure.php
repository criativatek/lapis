<?php

namespace App\Actions\HigherEducation\Grid;

use App\Domain\HigherEducation\DecimalString;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridCell;
use App\Models\HigherEducationGridItem;
use App\Models\InstrumentItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Grava as questões de uma grelha (grupo, designação, cotação) e a data da prova.
 *
 * Nada do que já foi corrigido se perde em silêncio: uma questão com pontuações não se remove, e a
 * cotação não desce abaixo de uma pontuação já lançada.
 */
class SaveGridStructure
{
    /**
     * @param  list<array{ulid?: string|null, group?: string|null, label: string, max_points: string|int|float, criterion?: string|null}>  $items
     */
    public function execute(HigherEducationGrid $grid, int $revision, array $items, ?string $appliedOn): void
    {
        DB::transaction(function () use ($grid, $revision, $items, $appliedOn): void {
            $locked = HigherEducationGrid::query()->whereKey($grid->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->revision !== $revision) {
                throw ValidationException::withMessages(['items' => __('As questões foram alteradas noutra janela. Atualize a página e volte a fazer a alteração.')]);
            }

            $existing = $locked->items()->get()->keyBy('ulid');
            $kept = [];
            $changed = false;

            foreach ($items as $index => $data) {
                $item = isset($data['ulid']) ? $existing->get($data['ulid']) : null;
                $attributes = [
                    'position' => $index + 1,
                    'group_label' => filled($data['group'] ?? null) ? trim((string) $data['group']) : null,
                    'label' => trim($data['label']),
                    'max_points' => bcadd(DecimalString::from($data['max_points']), '0', 2),
                ];
                // Um pedido sem a chave (uma janela aberta antes de os critérios existirem) não apaga o que lá está.
                if (array_key_exists('criterion', $data)) {
                    $note = InstrumentItem::normalizeNote((string) $data['criterion']);
                    $attributes['criterion_note'] = $note === '' ? null : $note;
                }

                if (! $item instanceof HigherEducationGridItem) {
                    $locked->items()->create($attributes);
                    $changed = true;

                    continue;
                }

                if (bccomp($attributes['max_points'], $item->max_points, 2) < 0) {
                    $above = HigherEducationGridCell::query()->where('item_id', $item->id)->where('state', HigherEducationGridCell::STATE_SCORED)
                        ->where('points', '>', $attributes['max_points'])->count();
                    if ($above > 0) {
                        throw ValidationException::withMessages(["items.{$index}.max_points" => __('Há :count pontuações em «:label» acima da nova cotação. Corrija-as primeiro na grelha.', ['count' => $above, 'label' => $item->label])]);
                    }
                }

                $item->fill($attributes);
                $changed = $changed || $item->isDirty();
                $item->save();
                $kept[] = $item->id;
            }

            foreach ($existing->reject(fn (HigherEducationGridItem $item): bool => in_array($item->id, $kept, true)) as $removed) {
                if (HigherEducationGridCell::query()->where('item_id', $removed->id)->where('state', '!=', HigherEducationGridCell::STATE_PENDING)->exists()) {
                    throw ValidationException::withMessages(['items' => __('A questão «:label» já tem correção lançada e não pode ser removida.', ['label' => $removed->label])]);
                }
                HigherEducationGridCell::query()->where('item_id', $removed->id)->delete();
                $removed->delete();
                $changed = true;
            }

            $locked->fill(['applied_on' => $appliedOn]);
            if ($changed || $locked->isDirty()) {
                $locked->revision++;
                $locked->save();
            }
        });
    }
}
