<?php

namespace App\Actions\HigherEducation\Grid;

use App\Models\HigherEducationComponent;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cria (ou devolve) a grelha de uma prova do regime ou de uma época de exame. A designação, a
 * unidade, o ano e os estudantes vêm do que já existe; não se pedem outra vez.
 */
class CreateGrid
{
    public function execute(SchoolClass $class, ?string $componentUlid, ?string $season, ?string $appliedOn): HigherEducationGrid
    {
        return DB::transaction(function () use ($class, $componentUlid, $season, $appliedOn): HigherEducationGrid {
            $regime = HigherEducationRegime::query()->where('class_id', $class->id)->lockForUpdate()->first();
            if ($regime === null) {
                throw ValidationException::withMessages(['grid' => __('Defina primeiro o regime de avaliação desta unidade.')]);
            }

            $component = null;
            if ($componentUlid !== null) {
                $component = HigherEducationComponent::query()->where('regime_id', $regime->id)->where('ulid', $componentUlid)->first();
                if ($component === null) {
                    throw ValidationException::withMessages(['grid' => __('Essa prova já não existe nesta unidade. Atualize a página.')]);
                }
            }

            $existing = HigherEducationGrid::query()->where('class_id', $class->id)
                ->when($component !== null, fn ($query) => $query->where('component_id', $component?->id), fn ($query) => $query->where('season', $season))
                ->first();

            return $existing ?? HigherEducationGrid::create([
                'class_id' => $class->id,
                'component_id' => $component?->id,
                'season' => $component === null ? $season : null,
                'applied_on' => $appliedOn,
            ]);
        });
    }
}
