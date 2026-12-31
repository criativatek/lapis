<?php

namespace App\Support\Interventions;

use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Intervention;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\SupportSessions\ReservedAreas;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * A REGRA ÚNICA das medidas ancoradas no aluno, num acompanhamento (E13,
 * incremento F; docs/domain-model.md §10.14). Quem as lê do lado da turma — a
 * página «Estratégias e Medidas», o Mapa de Medidas e o aviso das adaptações à
 * avaliação — pergunta AQUI, para nunca discordarem:
 *
 *  - VIVA: o acompanhamento a que está ancorada está em vigor hoje. Terminado o
 *    acompanhamento, a medida é história dele (lê-a quem acompanha hoje o aluno,
 *    nunca a turma) até um «Continuar esta medida» expresso;
 *  - ATIVA: «Planeada» ou «Em curso», com a vigência (`expected_end_on`) por
 *    terminar — o mesmo critério de AssessmentAdaptations e AccompaniedMeasures;
 *  - APLICÁVEL A UMA TURMA: o aluno tem inscrição ATIVA na turma, e a medida não
 *    restringe disciplinas, ou nomeia a da turma, ou nomeia como responsável quem
 *    lê (D7: «as medidas que lhes compete implementar»).
 *
 * UMA medida, muitos leitores: nada aqui copia uma medida para a turma.
 */
final class StudentAnchoredMeasures
{
    /**
     * @param  Builder<Intervention>  $query
     */
    public static function constrainLive(Builder $query, ?CarbonInterface $on = null): void
    {
        // Numa sessão de suporte, as medidas do acompanhamento não existem para quem lê (área
        // reservada): nem na página da turma, nem nas adaptações, nem nos mapas e nos PDF.
        if (! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->studentAnchored()
            ->whereIn($query->getModel()->qualifyColumn('accompaniment_id'), Accompaniment::query()->current($on)->select('id'));
    }

    /**
     * @param  Builder<Intervention>  $query
     */
    public static function constrainActive(Builder $query, CarbonInterface $today): void
    {
        AdaptationValidity::constrain($query, $today, started: false);
    }

    /**
     * As medidas vivas e ativas que se aplicam ao contexto desta turma.
     *
     * @param  Builder<Intervention>  $query
     */
    public static function constrainApplicableToClass(Builder $query, SchoolClass $class, ?User $viewer = null): void
    {
        $query->whereIn(
            $query->getModel()->qualifyColumn('student_id'),
            Enrollment::query()
                ->where('class_id', $class->getKey())
                ->where('status', EnrollmentStatus::Active)
                ->select('student_id'),
        )->where(function (Builder $applies) use ($class, $viewer): void {
            $applies->whereDoesntHave('subjects')
                ->orWhereHas('subjects', fn (Builder $subjects) => $subjects->whereKey($class->subject_id));

            if ($viewer !== null) {
                $applies->orWhereHas('responsibles', fn (Builder $users) => $users->whereKey($viewer->getKey()));
            }
        });
    }

    /**
     * As medidas ancoradas no aluno que a turma lê: vivas, ativas, aplicáveis.
     *
     * @return Builder<Intervention>
     */
    public static function forClass(SchoolClass $class, CarbonInterface $today, ?User $viewer = null): Builder
    {
        $query = Intervention::query();
        self::constrainLive($query, $today);
        self::constrainActive($query, $today);
        self::constrainApplicableToClass($query, $class, $viewer);

        return $query;
    }
}
