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
    public function __construct(private readonly ScoreHistory $history) {}

    /**
     * Também conta o que já foi registado e entretanto apagado: uma prova que teve uma
     * classificação ficou iniciada, e a cotação passa a dar significado ao histórico.
     */
    public function existFor(SchoolClass $class): bool
    {
        return $this->history->existFor($class)
            || HigherEducationComponentScore::query()
                ->whereHas('component.regime', fn ($regimes) => $regimes->where('class_id', $class->id))
                ->exists()
            || HigherEducationImprovement::query()->where('class_id', $class->id)->exists()
            || HigherEducationExamAttempt::query()->where('class_id', $class->id)->exists();
    }
}
