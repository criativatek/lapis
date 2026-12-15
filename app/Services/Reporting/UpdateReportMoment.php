<?php

namespace App\Services\Reporting;

use App\Models\AssessmentMomentStatus;
use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Reporting\ReportMomentException;
use Illuminate\Support\Facades\DB;

/**
 * «Atualizar para a versão em vigor» (M5, secção 6): um rascunho apoiado numa versão
 * substituída de um momento passa para a que está em vigor.
 *
 * SEMPRE UM ATO DO PROFESSOR, e só num rascunho. Troca a versão em que o relatório se
 * apoia (e o âmbito que a diz) e volta a compor as secções que o professor não
 * reescreveu — as que reescreveu mantêm o texto. Nada se reemite: um relatório
 * finalizado cria um novo através de DeriveReport.
 */
class UpdateReportMoment
{
    public function __construct(
        protected MomentReportBasis $moments,
        protected ComposeReport $composer,
        protected AuditLog $audit,
    ) {}

    public function update(Report $report, User $by): Report
    {
        $moment = $report->assessmentMoment;

        if (! $report->isDraft() || $report->scope_kind !== ReportScopeKind::Moment || $moment === null || $report->schoolClass === null) {
            throw ReportMomentException::withoutBase();
        }

        $latest = $this->moments->latest($moment);

        if ($latest->status === AssessmentMomentStatus::Annulled) {
            throw ReportMomentException::annulled();
        }

        if ($latest->getKey() === $moment->getKey()) {
            return $report;
        }

        $this->moments->guard($report->schoolClass, $latest, $report->enrollment_id === null ? null : (int) $report->enrollment_id);

        DB::transaction(function () use ($report, $latest): void {
            $report->forceFill([
                'assessment_moment_id' => $latest->getKey(),
                'academic_period_id' => $latest->academic_period_id,
                ...CreateReport::momentScope($latest),
            ])->save();
        });

        $this->composer->generate($report->refresh());

        $this->audit->record(
            'report.moment_updated',
            $report,
            $by,
            summary: "Relatório «{$report->title}» atualizado para a versão {$latest->version} do momento.",
            properties: ['from_version' => (int) $moment->version, 'to_version' => (int) $latest->version],
        );

        return $report->refresh();
    }
}
