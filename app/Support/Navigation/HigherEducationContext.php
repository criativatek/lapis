<?php

namespace App\Support\Navigation;

use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\SchoolClass;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Em que contexto está a interface: o da escola ou o do ensino superior.
 *
 * NÃO HÁ «REGIME ATIVO» GUARDADO (D2/D3). O contexto deriva do ano selecionado: se o ano que
 * está na sessão é do ensino superior — e a conta tem a capacidade `higher_education` — a
 * interface é a do superior; em qualquer outro caso é a da escola, exatamente como sempre foi.
 * Uma página de `/superior/*` aberta diretamente (um atalho, uma ligação) também está no
 * contexto do superior, mesmo que a sessão ainda não tenha um ano dele: aí o ano mostrado é o
 * da unidade em vista, ou o ano ativo mais recente.
 *
 * Sem a capacidade, `isAvailable()` é falso e nada do superior é consultado nem partilhado.
 * Autorização: os anos vêm da consulta já limitada à organização (o âmbito global), e um id de
 * sessão que já não aponte para um ano acessível cai de volta na escola.
 */
class HigherEducationContext
{
    /**
     * O ano do superior escolhido, na sessão. Separado de `academic_year_id` (o da escola) para
     * que um docente nos dois níveis não perca o ano da escola ao passar pelo superior.
     */
    public const SESSION_KEY = 'higher_education_academic_year_id';

    public function __construct(
        protected Entitlements $entitlements,
        protected CurrentOrganization $currentOrganization,
    ) {}

    public function isAvailable(): bool
    {
        return $this->currentOrganization->isResolved() && $this->entitlements->canRead('higher_education');
    }

    /**
     * Os anos do superior da organização, do mais recente para o mais antigo.
     *
     * @return Collection<int, AcademicYear>
     */
    public function years(): Collection
    {
        return AcademicYear::query()->forHigherEducation()->orderByDesc('starts_on')->orderByDesc('id')->get();
    }

    /**
     * @param  Collection<int, AcademicYear>  $years  `years()`
     * @return array{active: bool, year: AcademicYear|null}
     */
    public function resolve(Request $request, Collection $years): array
    {
        $sessionId = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        $remembered = is_int($sessionId) ? $years->first(fn (AcademicYear $year): bool => $year->getKey() === $sessionId) : null;

        // Numa rota de uma unidade, o ano da UNIDADE prevalece sobre o lembrado: o chip, o seletor
        // e a página dizem o mesmo ano, e esse passa a ser o lembrado.
        $ofUnit = $request->routeIs('higher-education.*') ? $this->yearOfUnit($request, $years) : null;

        if ($ofUnit !== null) {
            $this->remember($request, $ofUnit);

            return ['active' => true, 'year' => $ofUnit];
        }

        if ($remembered !== null) {
            return ['active' => true, 'year' => $remembered];
        }

        if ($request->routeIs('higher-education.*')) {
            $year = $this->yearInView($request, $years);

            // Entrar em `/superior` escolhe o ano: sem isto, a página seguinte (as
            // Configurações, a Ajuda) voltava ao menu da escola.
            if ($year !== null) {
                $this->remember($request, $year);
            }

            return ['active' => true, 'year' => $year];
        }

        return ['active' => false, 'year' => null];
    }

    /**
     * As opções do seletor de ano no contexto do superior: só anos do superior, cada um com a
     * instituição (o nome do ano pode repetir-se entre instituições).
     *
     * @param  Collection<int, AcademicYear>  $years
     * @return list<array{ulid: string, label: string, is_current: bool, institution: string|null}>
     */
    public function selectorOptions(Collection $years, ?AcademicYear $selected): array
    {
        return array_values($years
            ->take(6)
            ->map(fn (AcademicYear $year): array => [
                'ulid' => $year->ulid,
                'label' => $year->label,
                'is_current' => $selected !== null && $year->is($selected),
                'institution' => $year->institution_name,
            ])
            ->all());
    }

    private function remember(Request $request, AcademicYear $year): void
    {
        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $year->getKey());
        }
    }

    /**
     * O ano da unidade (`{class}`) da rota, quando é um ano do superior acessível.
     *
     * @param  Collection<int, AcademicYear>  $years
     */
    private function yearOfUnit(Request $request, Collection $years): ?AcademicYear
    {
        $class = $request->route('class');

        return $class instanceof SchoolClass
            ? $years->first(fn (AcademicYear $year): bool => $year->getKey() === $class->academic_year_id)
            : null;
    }

    /**
     * @param  Collection<int, AcademicYear>  $years
     */
    private function yearInView(Request $request, Collection $years): ?AcademicYear
    {
        $ofUnit = $this->yearOfUnit($request, $years);

        if ($ofUnit !== null) {
            return $ofUnit;
        }

        return $years->first(fn (AcademicYear $year): bool => $year->status === AcademicYearStatus::Active) ?? $years->first();
    }
}
