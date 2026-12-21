<?php

namespace App\Services\HigherEducation;

use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationImprovement;
use App\Models\SchoolClass;

/**
 * «Esta unidade curricular já tem classificações registadas?» — a resposta que
 * congela a estrutura do regime (provas, pesos, cotações e mínimos).
 */
class ClassificationRecords
{
    public function existFor(SchoolClass $class): bool
    {
        return HigherEducationComponentScore::query()
            ->whereHas('component.regime', fn ($regimes) => $regimes->where('class_id', $class->id))
            ->exists()
            || HigherEducationImprovement::query()->where('class_id', $class->id)->exists()
            || HigherEducationExamAttempt::query()->where('class_id', $class->id)->exists();
    }
}
