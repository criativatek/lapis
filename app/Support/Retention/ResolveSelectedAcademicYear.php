<?php

namespace App\Support\Retention;

use App\Models\AcademicYear;
use App\Models\EducationLevel;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class ResolveSelectedAcademicYear
{
    public function __construct(private readonly AcademicYearRetentionClassifier $classifier) {}

    /**
     * @param  Collection<int, AcademicYear>  $academicYears
     */
    public function for(Collection $academicYears, ?int $sessionSelectedId): ?AcademicYear
    {
        // O ano escolhido é sempre da escola: um ano do ensino superior (área `/superior`) nunca
        // é o «ano corrente» do chip nem de um ecrã da escola, venha ou não no que se passa. É só
        // a SELEÇÃO — a retenção (`AcademicYearRetentionClassifier`) continua a ver todos os anos.
        $academicYears = $academicYears->filter(
            fn (AcademicYear $academicYear): bool => $academicYear->education_level === EducationLevel::School
        )->values();

        if ($sessionSelectedId !== null) {
            $selectedAcademicYear = $academicYears->first(
                fn (AcademicYear $academicYear): bool => $academicYear->getKey() === $sessionSelectedId
            );

            if ($selectedAcademicYear !== null) {
                return $selectedAcademicYear;
            }
        }

        return $this->classifier->currentYearFor($academicYears);
    }

    /**
     * O MESMO ano que o chip da barra superior mostra: o do pedido, lido da
     * sessão. Um ano de outra organização (ou apagado) não está em
     * `$academicYears` — que já vem com o âmbito da organização — e cai no ano
     * em curso. É o único sítio onde o ano escolhido sai da sessão.
     *
     * @param  Collection<int, AcademicYear>  $academicYears
     */
    public function forRequest(Collection $academicYears, Request $request): ?AcademicYear
    {
        $sessionSelectedId = $request->hasSession() ? $request->session()->get('academic_year_id') : null;

        return $this->for($academicYears, is_int($sessionSelectedId) ? $sessionSelectedId : null);
    }
}
