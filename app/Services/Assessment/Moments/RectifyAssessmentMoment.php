<?php

namespace App\Services\Assessment\Moments;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentOrigin;
use App\Models\AssessmentMomentStatus;
use App\Models\ClassificationScope;
use App\Models\EvaluationSheetExport;
use App\Models\SheetMomentKind;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\CaptureInterimAssessment;
use App\Services\Audit\AuditLog;
use App\Support\Assessment\AssessmentInterval;
use App\Support\Assessment\AssessmentMomentException;
use App\Support\Hashing\CanonicalPayload;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Retificar um momento histórico, mediante motivo (product-direction §3.4).
 *
 * UMA NOVA VERSÃO, NUNCA UMA EDIÇÃO. Captura-se conteúdo novo a partir do
 * estado de hoje — pelo mesmo tipo de fonte do original: as duas pautas, ou uma
 * nova fotografia intercalar com a MESMA data de referência — e cria-se um
 * cabeçalho `version + 1` que aponta para o anterior. O anterior fica
 * `superseded`, com o conteúdo intacto e consultável; os resultados históricos
 * não são recalculados nem substituídos em silêncio (§3.4.3).
 *
 * A ORDEM DAS ESCRITAS: o cabeçalho novo entra primeiro (a chave única de
 * `rectifies_id` recusa um segundo sucessor) e só depois o anterior é marcado
 * como substituído, tudo numa transação com a linha bloqueada. Dois professores
 * a retificar ao mesmo tempo: o segundo espera, e encontra a versão já
 * substituída.
 *
 * OS CRITÉRIOS QUE MUDARAM FICAM DITOS. A fundamentação da versão nova diz, por
 * códigos estáveis, o que mudou nos critérios em relação à anterior (perfil,
 * escala, arredondamento, ausências, modos, pesos, domínios), de modo que duas
 * versões nunca se leiam como comparáveis quando não o são
 * (AssessmentMomentBasis).
 *
 * AUTORIA. A versão 1 conserva quem a confirmou; quem retifica fica na versão
 * nova (`confirmed_by`) e no evento de auditoria. Quem pode retificar é o
 * professor responsável pela avaliação, não só o autor original.
 *
 * NADA MUDOU, NADA SE RETIFICA. Se o estado de hoje der exatamente o mesmo
 * conteúdo, recusa-se em vez de criar uma versão igual. A comparação ignora o
 * que identifica quem tirou a fotografia e quando — não o que ela diz.
 */
class RectifyAssessmentMoment
{
    public function __construct(
        protected CaptureEvaluationSheet $sheets,
        protected CaptureInterimAssessment $interims,
        protected AssessmentMomentBasis $basis,
        protected AuditLog $audit,
        protected CaptureYearSynthesis $synthesis,
        protected CaptureMomentStatistics $statistics,
    ) {}

    public function rectify(AssessmentMoment $moment, User $actor, string $reason): AssessmentMoment
    {
        $reason = trim($reason);

        return DB::transaction(function () use ($moment, $actor, $reason): AssessmentMoment {
            /** @var AssessmentMoment $previous */
            $previous = AssessmentMoment::query()->whereKey($moment->getKey())->lockForUpdate()->firstOrFail();

            if ($previous->status === AssessmentMomentStatus::Annulled) {
                throw AssessmentMomentException::annulled();
            }

            if ($previous->status !== AssessmentMomentStatus::Valid) {
                throw AssessmentMomentException::alreadySuperseded();
            }

            $class = $previous->schoolClass;
            $period = $previous->academicPeriod;
            $synthesis = null;
            $statistics = null;
            $referenceDate = Carbon::parse($previous->reference_date->toDateString());
            $intervalDates = null;
            $academicPeriodId = $previous->academic_period_id;

            if ($previous->isInterim()) {
                $old = $previous->interimAssessment;

                $new = $this->interims->capture($class, $period, $referenceDate, $actor, [
                    'name' => $old->name,
                    'note' => $old->note,
                ]);

                if ($this->fingerprint($new->snapshot, ['captured_at']) === $this->fingerprint($old->snapshot, ['captured_at'])) {
                    throw AssessmentMomentException::nothingChanged();
                }

                $content = ['interim_assessment_id' => $new->id];
                $built = $this->basis->build($class, interim: $new, rectifying: $previous);
                $origin = AssessmentMomentOrigin::InterimAssessment;
            } else {
                $oldPeriod = $previous->periodSheet;
                $oldAccumulated = $previous->accumulatedSheet;
                // Um momento convertido do histórico anterior tem UMA só leitura: a
                // versão nova captura as duas, a partir do estado de hoje.
                $oldAny = $oldPeriod ?? $oldAccumulated;
                $sheetMoment = SheetMomentKind::fromRequest($oldAny->payload['moment']['kind'] ?? null);

                // UM MOMENTO DE INTERVALO volta a ser lido com o MESMO intervalo
                // (as datas literais do original), nas duas leituras.
                $interval = AssessmentInterval::maybe($oldAny->interval_starts_on, $oldAny->interval_ends_on);

                $newPeriod = $this->captureSheet($previous, ClassificationScope::Period, $sheetMoment, $actor, $referenceDate, $interval);
                $newAccumulated = $this->captureSheet($previous, ClassificationScope::Accumulated, $sheetMoment, $actor, $referenceDate, $interval);

                // A VERSÃO NOVA DE UM FINAL DO ANO captura uma síntese nova, e
                // «nada mudou» conta também a avaliação contínua.
                $synthesis = $previous->kind === AssessmentMomentKind::YearFinal ? $this->synthesis->capture($class) : null;

                // A VERSÃO NOVA CAPTURA A LEITURA ESTATÍSTICA COM OS DADOS DO DIA
                // DA RETIFICAÇÃO (M5), sem corte, como as duas pautas acabadas de
                // capturar. Num intervalo próprio não há leitura.
                $statistics = $interval === null ? $this->statistics->capture($class, $period, $referenceDate) : null;

                if ($oldPeriod !== null && $oldAccumulated !== null
                    && $this->sameSheet($newPeriod, $oldPeriod)
                    && $this->sameSheet($newAccumulated, $oldAccumulated)
                    && ($synthesis['hash'] ?? null) === $previous->synthesis_hash) {
                    throw AssessmentMomentException::nothingChanged();
                }

                $content = ['period_sheet_id' => $newPeriod->id, 'accumulated_sheet_id' => $newAccumulated->id];
                if ($interval !== null) {
                    $intervalDates = ['interval_starts_on' => $interval->startsOn->toDateString(), 'interval_ends_on' => $interval->endsOn->toDateString()];
                    // A unidade da data final, como o calendário a diz agora.
                    $academicPeriodId = (int) $newPeriod->academic_period_id;
                }
                $built = $this->basis->build($class, $newPeriod, $newAccumulated, rectifying: $previous);
                $origin = AssessmentMomentOrigin::EvaluationSheet;
            }

            $now = now();

            $record = AssessmentMoment::create([
                'class_id' => $previous->class_id,
                'academic_period_id' => $academicPeriodId,
                'kind' => $previous->kind,
                'label' => $previous->label,
                'reference_date' => $previous->reference_date->toDateString(),
                // As datas do período como estão agora: é com elas que o
                // conteúdo novo acabou de ser lido. Num momento de intervalo
                // próprio, as datas escolhidas.
                'interval_starts_on' => $intervalDates['interval_starts_on'] ?? $period->starts_on->toDateString(),
                'interval_ends_on' => $intervalDates['interval_ends_on'] ?? $period->ends_on->toDateString(),
                'origin' => $origin,
                'period_sheet_id' => null,
                'accumulated_sheet_id' => null,
                'interim_assessment_id' => null,
                ...$content,
                'assessment_profile_version_id' => $built['profile_version_id'],
                'basis' => $built['basis'],
                'basis_hash' => $built['hash'],
                'synthesis' => $synthesis['synthesis'] ?? null,
                'synthesis_hash' => $synthesis['hash'] ?? null,
                'statistics' => $statistics['statistics'] ?? null,
                'statistics_hash' => $statistics['hash'] ?? null,
                'version' => $previous->version + 1,
                'root_id' => $previous->chainRootId(),
                'rectifies_id' => $previous->id,
                'rectification_reason' => $reason,
                'status' => AssessmentMomentStatus::Valid,
                'confirmed_by' => $actor->id,
                'confirmed_at' => $now,
            ]);

            $previous->forceFill([
                'status' => AssessmentMomentStatus::Superseded,
                'superseded_at' => $now,
            ])->save();

            // O MOTIVO NÃO VAI PARA A AUDITORIA: é texto escrito por uma
            // pessoa e vive no momento (§10.5).
            $this->audit->record(
                'assessment_moment.rectified',
                $record,
                $actor,
                "Momento de consolidação retificado — {$class->label}.",
                [
                    'class_id' => $class->id,
                    'previous_moment_id' => $previous->id,
                    'version' => $record->version,
                    'kind' => $record->kind->value,
                ],
            );

            return $record;
        });
    }

    protected function captureSheet(
        AssessmentMoment $previous,
        ClassificationScope $scope,
        SheetMomentKind $moment,
        User $actor,
        Carbon $referenceDate,
        ?AssessmentInterval $interval = null,
    ): EvaluationSheetExport {
        return $this->sheets->capture(
            $previous->schoolClass,
            $previous->academicPeriod,
            $scope,
            $previous->label,
            $referenceDate,
            $actor,
            moment: $moment,
            interval: $interval,
        );
    }

    protected function sameSheet(EvaluationSheetExport $new, EvaluationSheetExport $old): bool
    {
        return $this->fingerprint(self::withoutPresentationKeys($new->payload), ['author'])
            === $this->fingerprint(self::withoutPresentationKeys($old->payload), ['author']);
    }

    /**
     * Chaves que só dizem COMO se lê um facto já guardado (13.6: o motivo de «não aplicável» e o porquê do
     * ⚠ sem valor), acrescentadas depois de haver momentos consolidados. Uma pauta guardada antes não as
     * tem: sem as tirar, «nada mudou» deixava de ser reconhecido só por a apresentação ter crescido.
     */
    private const PRESENTATION_KEYS = ['unassessed', 'not_applicable_reason'];

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private static function withoutPresentationKeys(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_string($key) && in_array($key, self::PRESENTATION_KEYS, true)) {
                unset($payload[$key]);

                continue;
            }

            if (is_array($value)) {
                $payload[$key] = self::withoutPresentationKeys($value);
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $ignored  chaves de topo que dizem QUEM e QUANDO, não O QUÊ
     */
    protected function fingerprint(array $payload, array $ignored): string
    {
        return CanonicalPayload::hash(Arr::except($payload, $ignored));
    }
}
