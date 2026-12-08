<?php

namespace App\Support\Retention;

use App\Models\AcademicYear;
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
