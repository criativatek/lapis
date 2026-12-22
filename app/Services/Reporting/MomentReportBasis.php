<?php

namespace App\Services\Reporting;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentStatus;
use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\SchoolClass;
use App\Support\Reporting\ReportMomentException;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonInterface;

/**
 * O QUE UM MOMENTO CONSOLIDADO DEIXA OU NÃO DEIXA SERVIR DE BASE a um relatório (M5), e o
 * que um relatório apoiado nele tem para dizer ao ecrã quando o momento mudou depois.
 *
 * NADA SE ESCREVE AQUI e nada se calcula: lê o cabeçalho do momento, o hash da leitura
 * que ele guardou e a cadeia das suas versões. A UMA só regra de «pode servir de base»
 * está em `refusal()`, e é a que o formulário, o `CreateReport`, a atualização e a
 * finalização todos usam — para nunca discordarem.
 *
 * AS NOTAS DE RETIFICAÇÃO E DE ANULAÇÃO VIVEM SÓ NO ECRÃ (D5). Um documento finalizado
 * nunca as leva: foi o que foi emitido.
 */
class MomentReportBasis
{
    public const NO_STATISTICS_LABEL = 'Sem leitura estatística guardada: consolidado antes desta versão.';

    /**
     * Os momentos EM VIGOR da turma, pela ordem do histórico (data de referência, depois
     * ordem de criação), com o que o formulário precisa para os oferecer ou os desativar.
     *
     * @return list<array<string, mixed>>
     */
    public function optionsFor(SchoolClass $class, bool $forStudent = false): array
    {
        $moments = AssessmentMoment::query()
            ->where('class_id', $class->id)
            ->where('status', AssessmentMomentStatus::Valid->value)
            // Um relatório individual não parte de uma avaliação intercalar (não tem esse caminho).
            ->when($forStudent, fn ($query) => $query->whereNull('interim_assessment_id'))
            ->orderBy('reference_date')
            ->orderBy('id')
            ->get()
            ->map(function (AssessmentMoment $moment): array {
                $interim = $moment->isInterim();
                $disabled = $interim ? null : $this->refusalLabel($moment);

                return [
                    'ulid' => $moment->ulid,
                    'label' => $moment->label,
                    'kind' => $moment->kind->value,
                    'kind_label' => $moment->kind->label(),
                    'reference_date' => $moment->reference_date->toDateString(),
                    'version' => (int) $moment->version,
                    // Um intercalar abre o relatório intercalar que já existe (interim_assessment_id).
                    'interim_assessment_id' => $moment->interim_assessment_id,
                    'usable' => $disabled === null,
                    'unavailable' => $disabled,
                ];
            });

        return array_values($moments->all());
    }

    /**
     * Porque é que este momento NÃO serve de base, ou null se serve.
     */
    public function refusal(AssessmentMoment $moment): ?ReportMomentException
    {
        return match (true) {
            $moment->status === AssessmentMomentStatus::Annulled => ReportMomentException::annulled(),
            $moment->status === AssessmentMomentStatus::Superseded => ReportMomentException::superseded(),
            ! $moment->hasStatistics() => ReportMomentException::noStatistics(),
            ! $moment->statisticsAreIntact() => ReportMomentException::notIntact(),
            default => null,
        };
    }

    /**
     * O mesmo, para um enrolment: um aluno que não consta da leitura guardada não tem
     * relatório histórico sobre ele.
     */
    public function refusalForEnrollment(AssessmentMoment $moment, int $enrollmentId): ?ReportMomentException
    {
        $refusal = $this->refusal($moment);

        if ($refusal !== null) {
            return $refusal;
        }

        foreach ((array) ($moment->statistics['students'] ?? []) as $student) {
            if (is_array($student) && (int) ($student['enrollment_id'] ?? 0) === $enrollmentId) {
                return null;
            }
        }

        return ReportMomentException::studentNotInMoment();
    }

    /**
     * Um momento só serve de base a um relatório desta turma se for dela, estiver em vigor,
     * tiver a leitura guardada e intacta e (num relatório individual) o aluno constar dela.
     * Um intercalar não passa aqui: abre o relatório intercalar que já existe.
     *
     * @throws ReportMomentException
     */
    public function guard(SchoolClass $class, AssessmentMoment $moment, ?int $enrollmentId = null): void
    {
        if ((int) $moment->class_id !== (int) $class->id) {
            throw ReportMomentException::otherClass();
        }

        if ($moment->isInterim()) {
            throw ReportMomentException::interimHasItsOwnPath();
        }

        $refusal = $enrollmentId === null
            ? $this->refusal($moment)
            : $this->refusalForEnrollment($moment, $enrollmentId);

        if ($refusal !== null) {
            throw $refusal;
        }
    }

    private function refusalLabel(AssessmentMoment $moment): ?string
    {
        $refusal = $this->refusal($moment);

        return match (true) {
            $refusal === null => null,
            ! $moment->hasStatistics() => self::NO_STATISTICS_LABEL,
            default => $refusal->getMessage(),
        };
    }

    /**
     * O intervalo a que se limitam os registos, as medidas, a assiduidade e as aulas (D3):
     * do início do intervalo do momento até à sua data de referência.
     *
     * O FINAL DO ANO fala do ano letivo inteiro. O momento `year_final` nasce com o intervalo
     * da última unidade (é o mesmo fecho dela); usá-lo aqui faria a assiduidade, os registos,
     * as aulas e as medidas de um relatório anual contarem só o último período, apresentados
     * como se fossem o ano. Por isso a janela começa no início do ano letivo. Os relatórios
     * finalizados não mudam: o seu conteúdo foi congelado quando se finalizaram.
     *
     * @return array{0: string, 1: string}
     */
    public function window(AssessmentMoment $moment): array
    {
        $startsOn = $moment->kind === AssessmentMomentKind::YearFinal
            ? $moment->academicPeriod?->academicYear?->starts_on ?? $moment->interval_starts_on
            : $moment->interval_starts_on;

        return [$startsOn->toDateString(), $moment->reference_date->toDateString()];
    }

    /** A versão mais recente da cadeia do momento (em vigor, ou a anulada que a fechou). */
    public function latest(AssessmentMoment $moment): AssessmentMoment
    {
        return AssessmentMoment::query()->inChainOf($moment)->orderByDesc('version')->first() ?? $moment;
    }

    /**
     * O QUE O ECRÃ DE UM RELATÓRIO SOBRE UM MOMENTO TEM A DIZER, ou null se o relatório não
     * se apoia num momento (ou se o momento continua em vigor e intacto).
     *
     * `blocks_finalizing` é o que FinalizeReport recusa; `can_update` diz se há uma
     * versão em vigor com leitura intacta para onde atualizar.
     *
     * @return array<string, mixed>|null
     */
    public function stateFor(Report $report): ?array
    {
        if ($report->scope_kind !== ReportScopeKind::Moment) {
            return null;
        }

        $finalized = $report->isFinalized();
        $moment = $report->assessmentMoment;

        if ($moment === null) {
            return [
                'kind' => 'missing',
                'finalized' => $finalized,
                'message' => 'O momento consolidado em que este relatório se apoiava não está disponível nesta conta.',
                'blocks_finalizing' => ! $finalized,
                'can_update' => false,
                'can_derive' => false,
                'reason' => null,
                'date' => null,
            ];
        }

        $latest = $this->latest($moment);
        $version = (int) $moment->version;

        if ($latest->status === AssessmentMomentStatus::Annulled) {
            $date = $this->day($latest->annulled_at ?? $latest->confirmed_at);

            return [
                'kind' => 'annulled',
                'finalized' => $finalized,
                'message' => $finalized
                    ? "Emitido com base na versão {$version}, entretanto anulada a {$date}."
                    : "O momento foi anulado a {$date}. Este relatório não se pode finalizar: escolha outra base ou elimine o rascunho.",
                'reason' => $latest->annulment_reason,
                'date' => $date,
                'blocks_finalizing' => ! $finalized,
                'can_update' => false,
                'can_derive' => false,
            ];
        }

        if ($latest->getKey() !== $moment->getKey() && $latest->status === AssessmentMomentStatus::Valid) {
            $date = $this->day($latest->confirmed_at);
            $usable = $this->refusal($latest) === null;

            return [
                'kind' => 'superseded',
                'finalized' => $finalized,
                'message' => $finalized
                    ? "Emitido com base na versão {$version}, entretanto retificada a {$date}."
                    : "O momento foi retificado a {$date}. Este relatório usa a versão {$version}.",
                'reason' => $latest->rectification_reason,
                'date' => $date,
                'current_version' => (int) $latest->version,
                'blocks_finalizing' => false,
                'can_update' => ! $finalized && $usable,
                'can_derive' => $finalized && $usable,
                'current_moment_ulid' => $latest->ulid,
            ];
        }

        $refusal = $this->refusal($moment);

        if ($refusal !== null && ! $finalized) {
            return [
                'kind' => 'unusable',
                'finalized' => false,
                'message' => $refusal->getMessage(),
                'reason' => null,
                'date' => null,
                'blocks_finalizing' => true,
                'can_update' => false,
                'can_derive' => false,
            ];
        }

        return null;
    }

    /** O que impede FinalizeReport, ou null. */
    public function finalizingRefusal(Report $report): ?ReportMomentException
    {
        if ($report->scope_kind !== ReportScopeKind::Moment) {
            return null;
        }

        $moment = $report->assessmentMoment;

        if ($moment === null) {
            return ReportMomentException::withoutBase();
        }

        if ($this->latest($moment)->status === AssessmentMomentStatus::Annulled) {
            return ReportMomentException::annulled();
        }

        // Substituída mas intacta: um rascunho pode finalizar com a versão que usa (o aviso diz-lho).
        if ($moment->status === AssessmentMomentStatus::Superseded) {
            return $moment->hasStatistics() && $moment->statisticsAreIntact() ? null : ($moment->hasStatistics() ? ReportMomentException::notIntact() : ReportMomentException::noStatistics());
        }

        return $this->refusal($moment);
    }

    private function day(CarbonInterface $moment): string
    {
        return $moment->copy()->setTimezone(app(CurrentOrganization::class)->get()->today()->getTimezone())->format('d/m/Y');
    }
}
