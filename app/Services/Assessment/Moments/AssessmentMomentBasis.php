<?php

namespace App\Services\Assessment\Moments;

use App\Domain\Assessment\CalculationEngine;
use App\Models\AssessmentProfileVersion;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\SchoolClass;
use App\Support\Hashing\CanonicalPayload;

/**
 * A FUNDAMENTAÇÃO de um momento: o que não está já nos payloads e é preciso
 * para o interpretar mais tarde.
 *
 * O payload de uma pauta diz o que se leu; não diz com que regras. Esta classe
 * copia essas regras no momento em que se confirma — a versão do perfil, a
 * escala, o arredondamento, o tratamento de ausências, os pesos dos períodos e
 * a versão do motor de cálculo —, para que uma alteração posterior do perfil
 * não torne ilegível (nem enganadora) uma comparação entre momentos.
 *
 * SÓ COPIAS DE VALORES. Nada de texto escrito pelo professor para além do nome
 * do perfil. Os pesos dos domínios não se repetem: já viajam no payload da
 * pauta.
 */
class AssessmentMomentBasis
{
    /** A forma deste documento. Só cresce. */
    public const CURRENT_VERSION = 1;

    /**
     * @return array{basis: array<string, mixed>, hash: string, profile_version_id: int|null}
     */
    public function build(
        SchoolClass $class,
        ?EvaluationSheetExport $periodSheet = null,
        ?EvaluationSheetExport $accumulatedSheet = null,
        ?InterimAssessment $interim = null,
    ): array {
        $version = $class->profileVersion()->with(['profile', 'scale', 'periods.academicPeriod'])->first();

        $basis = [
            'version' => self::CURRENT_VERSION,
            'engine_version' => CalculationEngine::VERSION,
            'profile' => $version === null ? null : $this->profile($version),
            'content' => array_filter([
                'period_sheet' => $periodSheet === null ? null : $this->sheet($periodSheet),
                'accumulated_sheet' => $accumulatedSheet === null ? null : $this->sheet($accumulatedSheet),
                'interim_assessment' => $interim === null ? null : [
                    'ulid' => $interim->ulid,
                    'snapshot_version' => (int) $interim->snapshot_version,
                    'snapshot_hash' => $interim->snapshot_hash,
                ],
            ], fn ($part): bool => $part !== null),
        ];

        return [
            'basis' => $basis,
            'hash' => CanonicalPayload::hash($basis),
            'profile_version_id' => $version?->id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function profile(AssessmentProfileVersion $version): array
    {
        $scale = $version->scale;

        return [
            'version_ulid' => $version->ulid,
            'version_number' => (int) $version->version_number,
            'profile_name' => $version->profile === null ? null : (string) $version->profile->name,
            'scale' => $scale === null ? null : [
                'id' => (int) $scale->id,
                'name' => (string) $scale->name,
                'kind' => (string) $scale->kind,
            ],
            'rounding_mode' => $version->rounding_mode,
            'rounding_scale' => (int) $version->rounding_scale,
            'rounding_stage' => $version->rounding_stage,
            'absence_mode' => $version->absence_mode,
            'domain_weight_mode' => $version->domain_weight_mode,
            'period_result_mode' => $version->period_result_mode,
            'accumulated_mode' => $version->accumulated_mode,
            // Os pesos dos períodos, se o perfil os tiver. Por ordem estável.
            'period_weights' => $version->periods
                ->sortBy('academic_period_id')
                ->values()
                ->map(fn ($period): array => [
                    'academic_period_id' => (int) $period->academic_period_id,
                    'period_label' => $period->academicPeriod === null ? null : (string) $period->academicPeriod->label,
                    'is_cumulative' => (bool) $period->is_cumulative,
                    'period_weight_percent' => $period->period_weight_percent === null ? null : (string) $period->period_weight_percent,
                    'contributes_to_accumulated' => (bool) $period->contributes_to_accumulated,
                ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function sheet(EvaluationSheetExport $sheet): array
    {
        /** @var array<string, mixed> $payload */
        $payload = $sheet->payload;

        return [
            'ulid' => $sheet->ulid,
            'scope' => $sheet->scope->value,
            'payload_version' => (int) ($payload['version'] ?? 0),
            'payload_hash' => $sheet->payload_hash,
        ];
    }
}
