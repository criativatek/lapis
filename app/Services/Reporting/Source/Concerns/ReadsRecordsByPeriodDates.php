<?php

namespace App\Services\Reporting\Source\Concerns;

use App\Models\AcademicPeriod;
use App\Models\EvidenceRecord;
use App\Models\Report;
use Illuminate\Database\Eloquent\Builder;

/**
 * O PERÍODO DE UM RELATÓRIO, NOS REGISTOS, LÊ-SE PELA DATA DA OCORRÊNCIA (V1).
 *
 * `evidence_records.academic_period_id` nunca foi preenchido pela interface: o formulário e a grelha
 * de TPC gravam-no a null. O filtro antigo por essa coluna deixava todos os relatórios de período sem
 * registos. Agora decide só a data (`EvidenceRecord::inPeriod`, os dois limites incluídos), seja o
 * registo antigo, retroativo, importado ou com a coluna preenchida.
 *
 * SÓ O RAMO DO PERÍODO. Os relatórios sobre um momento continuam a usar a janela do momento
 * (`MomentReportBasis::window`), que não muda, e os documentos finalizados nunca são recompostos.
 */
trait ReadsRecordsByPeriodDates
{
    /**
     * @param  Builder<EvidenceRecord>  $query
     */
    protected function limitRecordsToPeriod(Builder $query, Report $report): void
    {
        $period = $this->reportPeriod($report);

        if ($period !== null) {
            $query->inPeriod($period);

            return;
        }

        // O período do relatório já não existe: sem datas, nada se pode atribuir-lhe. Mantém-se a
        // leitura antiga, que nesse caso só encontra o que tiver a coluna preenchida.
        $query->where('academic_period_id', $report->academic_period_id);
    }

    /**
     * Quantos registos do MESMO âmbito têm data fora de todos os períodos do ano (interrupções
     * letivas, dias antes do primeiro período). Não entram em nenhum relatório de período, e o
     * relatório di-lo em vez de os deixar desaparecer em silêncio.
     *
     * @param  Builder<EvidenceRecord>  $scope  a consulta ANTES do filtro do período
     */
    protected function recordsOutsidePeriods(Builder $scope, Report $report): ?int
    {
        $period = $this->reportPeriod($report);

        if ($period === null) {
            return null;
        }

        $periods = AcademicPeriod::query()
            ->where('academic_year_id', $period->academic_year_id)
            ->get(['id', 'academic_year_id', 'starts_on', 'ends_on']);

        return (clone $scope)->outsidePeriods($periods)->count();
    }

    protected function reportPeriod(Report $report): ?AcademicPeriod
    {
        if ($report->academic_period_id === null) {
            return null;
        }

        return $report->academicPeriod;
    }
}
