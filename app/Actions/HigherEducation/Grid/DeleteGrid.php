<?php

namespace App\Actions\HigherEducation\Grid;

use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridCell;
use App\Models\HigherEducationGridStudent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Só se elimina uma grelha onde ainda nada foi corrigido nem transferido. */
class DeleteGrid
{
    public function execute(HigherEducationGrid $grid): void
    {
        DB::transaction(function () use ($grid): void {
            $locked = HigherEducationGrid::query()->whereKey($grid->getKey())->lockForUpdate()->firstOrFail();

            $corrected = $locked->cells()->where('state', '!=', HigherEducationGridCell::STATE_PENDING)->exists()
                || $locked->students()->where(fn ($query) => $query->where('status', '!=', HigherEducationGridStudent::STATUS_PENDING)
                    ->orWhereNotNull('transferred_event_id')->orWhereNotNull('transferred_attempt_id')->orWhereNotNull('comment'))->exists();
            if ($corrected) {
                throw ValidationException::withMessages(['grid' => __('Esta grelha já tem correção lançada e não pode ser eliminada.')]);
            }

            $locked->cells()->delete();
            $locked->students()->delete();
            $locked->items()->delete();
            $locked->delete();
        });
    }
}
