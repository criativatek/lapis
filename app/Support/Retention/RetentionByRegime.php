<?php

namespace App\Support\Retention;

use App\Models\AcademicYear;
use App\Models\EducationLevel;
use Illuminate\Support\Collection;

/**
 * Aplica o AcademicYearRetentionClassifier a cada regime à parte (escola e ensino superior).
 *
 * A janela de conservação (ano corrente + N anteriores) conta-se dentro de cada regime: um ano do
 * superior nunca é o «ano corrente» da escola nem ocupa um lugar na sua janela, e vice-versa. O
 * mesmo N serve os dois regimes (por agora). O classificador não muda e continua a ser só de
 * leitura: nada aqui apaga nem arquiva.
 *
 * Numa organização só com anos de um regime o resultado é idêntico ao de classificar todos juntos.
 */
final class RetentionByRegime
{
    /**
     * @param  Collection<int, AcademicYear>  $academicYears
     * @return Collection<int, array{year: AcademicYear, within_retention: bool}> a escola primeiro, depois o superior
     */
    public static function classify(AcademicYearRetentionClassifier $classifier, Collection $academicYears): Collection
    {
        $classified = collect();

        foreach ([EducationLevel::School, EducationLevel::Higher] as $level) {
            $years = $academicYears->filter(fn (AcademicYear $academicYear): bool => $academicYear->education_level === $level)->values();
            $current = $classifier->currentYearFor($years);

            if ($current !== null) {
                $classified = $classified->concat($classifier->classify($years, $current));
            }
        }

        return $classified->values();
    }
}
