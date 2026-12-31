<?php

namespace App\Services\Timetable;

use App\Models\AcademicYear;
use App\Support\Retention\ResolveSelectedAcademicYear;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\Request;

/**
 * A vigência que um horário ou uma atividade recorrente NOVOS propõem por
 * omissão (0.276.0): do início ao fim do ano letivo do contexto — o escolhido
 * no chip da barra superior, ou o em curso —, para que ninguém tenha de
 * escrever as duas datas à mão.
 *
 * A REGRA, a mais simples que respeita o que o domínio já impõe (uma ocorrência
 * nunca nasce antes da vigência, e o que já passou não se reescreve): o fim é
 * o último dia do ano letivo; o início é HOJE se o ano já começou e ainda não
 * acabou, senão o primeiro dia do ano. Uma atividade nova não reclama as semanas
 * que já decorreram. As duas datas são sempre editáveis, e vazias significam
 * «sem limite», como sempre.
 */
final class DefaultValidity
{
    public function __construct(
        private readonly ResolveSelectedAcademicYear $resolveYear,
        private readonly CurrentOrganization $currentOrganization,
    ) {}

    /**
     * @return array{starts_on: string, ends_on: string, label: string}|null `null` sem ano letivo
     */
    public function forRequest(Request $request): ?array
    {
        return $this->forYear($this->resolveYear->forRequest(AcademicYear::query()->forSchool()->orderByDesc('starts_on')->get(), $request));
    }

    /**
     * @return array{starts_on: string, ends_on: string, label: string}|null
     */
    public function forYear(?AcademicYear $year): ?array
    {
        if ($year === null) {
            return null;
        }

        $today = $this->currentOrganization->get()->today()->toDateString();
        $first = $year->starts_on->toDateString();
        $last = $year->ends_on->toDateString();

        return [
            'starts_on' => $today > $first && $today <= $last ? $today : $first,
            'ends_on' => $last,
            'label' => $year->label,
        ];
    }

    /**
     * Sem ano letivo: só o início, HOJE, e o fim em aberto. Para os apoios de quem só acompanha alunos
     * (sem turmas nem ano letivo), que de outro modo nasceriam «sem limite» e reclamariam as semanas
     * anteriores à sua criação.
     *
     * @return array{starts_on: string, ends_on: string, label: string}
     */
    public function fromToday(): array
    {
        return [
            'starts_on' => $this->currentOrganization->get()->today()->toDateString(),
            'ends_on' => '',
            'label' => '',
        ];
    }
}
