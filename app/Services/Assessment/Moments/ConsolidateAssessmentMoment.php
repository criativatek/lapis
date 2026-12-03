<?php

namespace App\Services\Assessment\Moments;

use App\Domain\Export\GeneratedExportFile;
use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentOrigin;
use App\Models\AssessmentMomentStatus;
use App\Models\ClassificationScope;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Audit\AuditLog;
use App\Support\Assessment\AssessmentMomentException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Faz de um fluxo de confirmação que já existe um MOMENTO de consolidação.
 *
 * SEM SEGUNDA OPERAÇÃO (product-direction §3.2.5). Guardar a pauta, exportar a
 * grelha do Inovar ou guardar uma avaliação intercalar já são a confirmação do
 * professor; este serviço só acrescenta o cabeçalho que as junta.
 *
 * AS DUAS LEITURAS. O professor guarda a pauta no âmbito que escolheu; aqui
 * captura-se a COMPANHEIRA no outro âmbito, pelo mesmo `CaptureEvaluationSheet`,
 * com o mesmo título, data e autor. Cada momento preserva assim a leitura
 * circunscrita ao período e a acumulada (§3.3), sem um segundo motor.
 *
 * ATOMICIDADE. Os chamadores abrem a transação à volta da captura que fazem e
 * desta chamada; aqui abre-se outra, que se junta a essa. Se a companheira
 * falhar, falha tudo e nada fica a meio.
 *
 * NÃO FECHA NADA. Nenhum bloqueio é escrito: a pauta viva, as classificações e
 * os elementos continuam exatamente como estavam (§3.4).
 */
class ConsolidateAssessmentMoment
{
    public function __construct(
        protected CaptureEvaluationSheet $sheets,
        protected AssessmentMomentBasis $basis,
        protected AuditLog $audit,
    ) {}

    /**
     * O CAMINHO DOS FLUXOS: captura as duas pautas e cria o cabeçalho, tudo
     * numa transação.
     *
     * A COMPANHEIRA CAPTURA-SE PRIMEIRO e a pauta que o professor pediu a
     * seguir, de modo que a pauta pedida continua a ser a de `id` mais alto:
     * é o que o resto do produto sempre assumiu de «a que acabei de guardar»,
     * e o que os registos de utilização e as leituras por data e `id` leem.
     *
     * Os argumentos são os de `CaptureEvaluationSheet::capture()`: a pauta
     * pedida é capturada pelo MESMO serviço, com o ficheiro e os avisos que a
     * ocasião acrescenta (a grelha do Inovar).
     *
     * @param  list<string>  $extraWarnings
     * @return array{0: EvaluationSheetExport, 1: AssessmentMoment} a pauta pedida e o momento
     */
    public function captureAndConsolidate(
        SchoolClass $class,
        AcademicPeriod $period,
        ClassificationScope $scope,
        string $momentLabel,
        Carbon $effectiveAt,
        User $author,
        SheetMomentKind $moment,
        AssessmentMomentOrigin $origin,
        string $adapter = 'snapshot',
        array $extraWarnings = [],
        ?GeneratedExportFile $file = null,
    ): array {
        return DB::transaction(function () use ($class, $period, $scope, $momentLabel, $effectiveAt, $author, $moment, $origin, $adapter, $extraWarnings, $file): array {
            $companion = $this->sheets->capture(
                $class,
                $period,
                $this->otherScope($scope),
                $momentLabel,
                $effectiveAt,
                $author,
                moment: $moment,
            );

            $primary = $this->sheets->capture(
                $class,
                $period,
                $scope,
                $momentLabel,
                $effectiveAt,
                $author,
                adapter: $adapter,
                extraWarnings: $extraWarnings,
                file: $file,
                moment: $moment,
            );

            return [$primary, $this->header($primary, $companion, $moment, $origin, $author)];
        });
    }

    /**
     * Para uma pauta que JÁ foi guardada: captura a companheira no outro
     * âmbito (mesmo título, data e autor) e cria o cabeçalho.
     *
     * @param  EvaluationSheetExport  $primary  a pauta já guardada, no âmbito escolhido
     */
    public function fromEvaluationSheet(
        EvaluationSheetExport $primary,
        SheetMomentKind $moment,
        AssessmentMomentOrigin $origin,
        User $author,
    ): AssessmentMoment {
        return DB::transaction(function () use ($primary, $moment, $origin, $author): AssessmentMoment {
            $companion = $this->sheets->capture(
                $primary->schoolClass,
                $primary->academicPeriod,
                $this->otherScope($primary->scope),
                $primary->moment_label,
                Carbon::parse($primary->effective_at->toDateString()),
                $author,
                moment: $moment,
            );

            return $this->header($primary, $companion, $moment, $origin, $author);
        });
    }

    /**
     * PUBLICAR AS CLASSIFICAÇÕES de um período é uma confirmação formal do
     * professor (§3.2.5): se o final desse período ainda não está consolidado,
     * consolida-se aqui, sem segunda operação.
     *
     * Título estrutural do período, data de referência por omissão, âmbito do
     * período como pauta pedida e a acumulada como companheira. Se já existe um
     * momento VÁLIDO de final de período para a turma e o período, não faz
     * nada: o professor retifica quando quiser.
     *
     * NUNCA IMPEDE NEM REVERTE A PUBLICAÇÃO. Chama-se DEPOIS de a transação da
     * publicação ter sido confirmada, tem a sua própria transação (a captura das
     * duas pautas e o cabeçalho nascem juntos ou não nascem) e engole qualquer
     * falha — uma data que não cabe no período, uma turma sem perfil, um erro
     * inesperado —, que fica só no registo técnico. O professor publicou; o
     * momento fica por consolidar e continua a ser sugerido.
     *
     * @return AssessmentMoment|null o momento criado; null se já havia um válido ou não foi possível
     */
    public function onClassificationsPublished(SchoolClass $class, AcademicPeriod $period, User $author): ?AssessmentMoment
    {
        try {
            if ($class->assessment_profile_version_id === null) {
                return null;
            }

            $already = AssessmentMoment::query()
                ->where('class_id', $class->id)
                ->where('academic_period_id', $period->id)
                ->where('kind', AssessmentMomentKind::PeriodFinal)
                ->where('status', AssessmentMomentStatus::Valid)
                ->exists();

            if ($already) {
                return null;
            }

            [, $moment] = $this->captureAndConsolidate(
                $class,
                $period,
                ClassificationScope::Period,
                $this->sheets->suggestedLabel($period, SheetMomentKind::Final),
                Carbon::parse($this->sheets->defaultEffectiveDate($period)->toDateString()),
                $author,
                SheetMomentKind::Final,
                AssessmentMomentOrigin::ClassificationPublish,
            );

            return $moment;
        } catch (Throwable $exception) {
            // Sem nomes nem dados de alunos: só onde e porquê.
            Log::warning('O momento final não foi consolidado ao publicar as classificações.', [
                'class_id' => (int) $class->id,
                'academic_period_id' => (int) $period->id,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    protected function otherScope(ClassificationScope $scope): ClassificationScope
    {
        return $scope === ClassificationScope::Period ? ClassificationScope::Accumulated : ClassificationScope::Period;
    }

    /**
     * O cabeçalho das duas pautas, e o único evento de auditoria do momento.
     */
    protected function header(
        EvaluationSheetExport $primary,
        EvaluationSheetExport $companion,
        SheetMomentKind $moment,
        AssessmentMomentOrigin $origin,
        User $author,
    ): AssessmentMoment {
        if ($origin === AssessmentMomentOrigin::InterimAssessment) {
            throw AssessmentMomentException::invalidContent();
        }

        $class = $primary->schoolClass;
        $period = $primary->academicPeriod;

        [$periodSheet, $accumulatedSheet] = $primary->scope === ClassificationScope::Period
            ? [$primary, $companion]
            : [$companion, $primary];

        $built = $this->basis->build($class, $periodSheet, $accumulatedSheet);

        $record = AssessmentMoment::create([
            'class_id' => $class->id,
            'academic_period_id' => $period->id,
            'kind' => $this->kindFor($moment, $primary),
            'label' => $primary->moment_label,
            'reference_date' => $primary->effective_at->toDateString(),
            'interval_starts_on' => $period->starts_on->toDateString(),
            'interval_ends_on' => $period->ends_on->toDateString(),
            'origin' => $origin,
            'period_sheet_id' => $periodSheet->id,
            'accumulated_sheet_id' => $accumulatedSheet->id,
            'interim_assessment_id' => null,
            'assessment_profile_version_id' => $built['profile_version_id'],
            'basis' => $built['basis'],
            'basis_hash' => $built['hash'],
            'version' => 1,
            'status' => AssessmentMomentStatus::Valid,
            'confirmed_by' => $author->id,
            'confirmed_at' => now(),
        ]);

        $this->audit->record(
            'assessment_moment.consolidated',
            $record,
            $author,
            "Momento de consolidação guardado — {$class->label}.",
            [
                'kind' => $record->kind->value,
                'origin' => $record->origin->value,
                'class_id' => $class->id,
                'academic_period_id' => $period->id,
                'reference_date' => $record->reference_date->toDateString(),
                'version' => 1,
            ],
        );

        return $record;
    }

    /**
     * O evento de auditoria é o da avaliação intercalar, que já existe e
     * passa a levar `assessment_moment_id`: não há um segundo.
     */
    public function fromInterimAssessment(InterimAssessment $interim, User $author): AssessmentMoment
    {
        return DB::transaction(function () use ($interim, $author): AssessmentMoment {
            $class = $interim->schoolClass;
            $period = $interim->academicPeriod;
            $built = $this->basis->build($class, interim: $interim);

            return AssessmentMoment::create([
                'class_id' => $class->id,
                'academic_period_id' => $period->id,
                'kind' => AssessmentMomentKind::Interim,
                'label' => $interim->name,
                'reference_date' => $interim->reference_date->toDateString(),
                'interval_starts_on' => $period->starts_on->toDateString(),
                'interval_ends_on' => $period->ends_on->toDateString(),
                'origin' => AssessmentMomentOrigin::InterimAssessment,
                'period_sheet_id' => null,
                'accumulated_sheet_id' => null,
                'interim_assessment_id' => $interim->id,
                'assessment_profile_version_id' => $built['profile_version_id'],
                'basis' => $built['basis'],
                'basis_hash' => $built['hash'],
                'version' => 1,
                'status' => AssessmentMomentStatus::Valid,
                'confirmed_by' => $author->id,
                'confirmed_at' => now(),
            ]);
        });
    }

    /**
     * O tipo vem do SEPARADOR de onde se guardou e do título escolhido, e
     * nunca de ler palavras no título.
     *
     * Intercalar se o separador era o intercalar. Senão, final de período
     * quando o título é o estrutural que a lista sugere para este período,
     * final do ano letivo quando é o estrutural do ano e a unidade é a última,
     * e personalizado quando o professor escreveu o seu (§3.2.4). A comparação é
     * com a MESMA função que gera a sugestão, para as duas nunca divergirem.
     */
    protected function kindFor(SheetMomentKind $moment, EvaluationSheetExport $primary): AssessmentMomentKind
    {
        if ($moment === SheetMomentKind::Interim) {
            return AssessmentMomentKind::Interim;
        }

        $period = $primary->academicPeriod;

        if ($primary->moment_label === $this->sheets->suggestedLabel($period, SheetMomentKind::Final)) {
            return AssessmentMomentKind::PeriodFinal;
        }

        // O final do ano letivo: o título estrutural do ano, e só na ÚLTIMA
        // unidade temporal. Noutra unidade é um título personalizado qualquer.
        if ($this->sheets->closesTheYear($period)
            && $primary->moment_label === $this->sheets->yearFinalTitle($primary->schoolClass->academicYear)) {
            return AssessmentMomentKind::YearFinal;
        }

        return AssessmentMomentKind::Custom;
    }
}
