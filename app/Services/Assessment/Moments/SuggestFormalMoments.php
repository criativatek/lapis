<?php

namespace App\Services\Assessment\Moments;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentStatus;
use App\Models\FormalMomentState;
use App\Models\ResultState;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\StudentItemScore;
use App\Services\Assessment\CaptureEvaluationSheet;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * OS MOMENTOS FORMAIS DO ANO LETIVO DE UMA TURMA, e o estado de cada um
 * (product-direction §3.2.2 e §3.2.3).
 *
 * Para cada unidade temporal do calendário — semestre, período, módulo: o que a
 * escola configurou, nunca uma palavra escrita aqui — há o INTERCALAR e o FINAL;
 * depois da última há o FINAL DO ANO LETIVO. Esta classe só LÊ: diz quais já
 * estão consolidados, quais estão por consolidar e quais ainda não chegaram.
 *
 * SUGERE, NUNCA CONSOLIDA. Não escreve nada, não é chamada por nenhum comando
 * agendado nem observador, e nenhuma leitura de página cria momentos por causa
 * dela. Quem consolida é o professor, ao guardar a Pauta.
 *
 * AS DATAS SÃO AS DO PROJETO. Qual dos dois momentos uma data está a preparar —
 * e portanto se a unidade já «fechou» — é a regra que a Pauta e a grelha do
 * Inovar já usam (`SheetMomentKind::closes`, que lê `InovarLevelOption`); não há
 * aqui um «ponto médio» inventado. Uma unidade que fechou sem intercalar não
 * fica eternamente «por consolidar»: passa a «não realizado».
 *
 * SÓ CONTA A VERSÃO VÁLIDA. Uma versão substituída não consolida nada; a sua
 * retificação (a versão válida da cadeia) é que conta.
 *
 * SEM SUGESTÃO quando não há nada a consolidar: turma sem perfil de avaliação,
 * arquivada, ou sem resultados avaliados até à unidade em causa.
 */
class SuggestFormalMoments
{
    public function __construct(protected CaptureEvaluationSheet $sheets) {}

    /**
     * @return list<array<string, mixed>> chave, tipo, unidade, título, estado, momento válido e ligação (ver `item()`)
     */
    public function for(SchoolClass $class, CarbonInterface $now): array
    {
        if ($class->assessment_profile_version_id === null || $class->isArchived()) {
            return [];
        }

        /** @var Collection<int, AcademicPeriod> $periods */
        $periods = AcademicPeriod::query()
            ->where('academic_year_id', $class->academic_year_id)
            ->orderBy('sequence')
            ->get();

        if ($periods->isEmpty()) {
            return [];
        }

        $withResults = $this->periodsWithResults($class);

        if ($withResults === []) {
            return [];
        }

        $valid = $this->validMoments($class, $periods);
        $items = [];
        $last = $periods->last();

        foreach ($periods as $period) {
            $started = ! $now->copy()->startOfDay()->lessThan($period->starts_on->copy()->startOfDay());
            $closed = SheetMomentKind::Final->closes($period, $now);
            $hasResults = $this->hasResultsUpTo($period, $periods, $withResults);

            $interim = $valid->get('interim:'.$period->id);

            $interimState = match (true) {
                $interim !== null => FormalMomentState::Consolidated,
                ! $started => FormalMomentState::NotYet,
                ! $closed => FormalMomentState::ToConsolidate,
                default => FormalMomentState::NotDone,
            };

            $final = $valid->get('period_final:'.$period->id);

            $finalState = match (true) {
                $final !== null => FormalMomentState::Consolidated,
                $closed => FormalMomentState::ToConsolidate,
                default => FormalMomentState::NotYet,
            };

            foreach ([
                [AssessmentMomentKind::Interim, SheetMomentKind::Interim, $interimState, $interim],
                [AssessmentMomentKind::PeriodFinal, SheetMomentKind::Final, $finalState, $final],
            ] as [$type, $tab, $state, $moment]) {
                // Sem resultados avaliados não há nada a consolidar, nem a dar
                // por não realizado — mas um momento já consolidado continua a ver-se.
                if (! $hasResults && in_array($state, [FormalMomentState::ToConsolidate, FormalMomentState::NotDone], true)) {
                    continue;
                }

                $items[] = $this->item($class, $type, $tab, $period, $this->sheets->suggestedLabel($period, $tab), $state, $moment);
            }
        }

        $yearFinal = $valid->first(fn (AssessmentMoment $moment): bool => $moment->kind === AssessmentMomentKind::YearFinal);
        $yearState = match (true) {
            $yearFinal !== null => FormalMomentState::Consolidated,
            SheetMomentKind::Final->closes($last, $now) => FormalMomentState::ToConsolidate,
            default => FormalMomentState::NotYet,
        };

        $items[] = $this->item(
            $class,
            AssessmentMomentKind::YearFinal,
            SheetMomentKind::Final,
            $last,
            $this->sheets->yearFinalTitle($class->academicYear),
            $yearState,
            $yearFinal,
        );

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    protected function item(
        SchoolClass $class,
        AssessmentMomentKind $type,
        SheetMomentKind $tab,
        AcademicPeriod $period,
        string $title,
        FormalMomentState $state,
        ?AssessmentMoment $moment,
    ): array {
        return [
            'key' => $type->value.':'.$period->ulid,
            'type' => $type->value,
            'type_label' => $type->label(),
            // O separador da Pauta onde se consolida.
            'moment' => $tab->value,
            'period_ulid' => $period->ulid,
            'unit_label' => (string) $period->label,
            'title' => $title,
            'state' => $state->value,
            'state_label' => $state->label(),
            'moment_ulid' => $moment?->ulid,
            // Para onde ir consolidá-lo: a Pauta certa, já no separador certo
            // e com o diálogo «Guardar» aberto no título estrutural. Só
            // existe quando há algo a consolidar.
            'href' => $state === FormalMomentState::ToConsolidate ? $this->href($class, $type, $tab, $period) : null,
            'starts_on' => $period->starts_on->toDateString(),
            'ends_on' => $period->ends_on->toDateString(),
        ];
    }

    protected function href(SchoolClass $class, AssessmentMomentKind $type, SheetMomentKind $tab, AcademicPeriod $period): string
    {
        $query = array_filter([
            // O momento final é o por omissão e leva o endereço limpo.
            'momento' => $tab === SheetMomentKind::Interim ? $tab->value : null,
            // O intercalar já se resolve pelo separador; os finais dizem o título.
            'consolidar' => $type === AssessmentMomentKind::Interim ? null : $type->value,
        ]);

        return route('evaluation-sheets.show', [$class->ulid, $period->ulid, ...$query], false);
    }

    /**
     * Os momentos VÁLIDOS da turma, por «tipo:período». Substituídos ficam fora.
     *
     * @param  Collection<int, AcademicPeriod>  $periods
     * @return Collection<string, AssessmentMoment>
     */
    protected function validMoments(SchoolClass $class, Collection $periods): Collection
    {
        return AssessmentMoment::query()
            ->where('class_id', $class->id)
            ->whereIn('academic_period_id', $periods->pluck('id'))
            ->where('status', AssessmentMomentStatus::Valid)
            ->whereIn('kind', [AssessmentMomentKind::Interim, AssessmentMomentKind::PeriodFinal, AssessmentMomentKind::YearFinal])
            ->orderBy('id')
            ->get()
            ->keyBy(fn (AssessmentMoment $moment): string => $moment->kind->value.':'.$moment->academic_period_id);
    }

    /**
     * Os períodos onde a turma tem pelo menos um resultado avaliado.
     *
     * @return array<int, int>
     */
    protected function periodsWithResults(SchoolClass $class): array
    {
        return StudentItemScore::query()
            ->join('instruments', 'instruments.id', '=', 'student_item_scores.instrument_id')
            ->where('instruments.class_id', $class->id)
            ->where('student_item_scores.result_state', ResultState::Assessed->value)
            ->distinct()
            ->pluck('instruments.academic_period_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Há resultados nesta unidade ou numa anterior — a leitura acumulada
     * também os conta.
     *
     * @param  Collection<int, AcademicPeriod>  $periods
     * @param  array<int, int>  $withResults
     */
    protected function hasResultsUpTo(AcademicPeriod $period, Collection $periods, array $withResults): bool
    {
        return $periods
            ->filter(fn (AcademicPeriod $candidate): bool => $candidate->sequence <= $period->sequence)
            ->contains(fn (AcademicPeriod $candidate): bool => in_array($candidate->id, $withResults, true));
    }
}
