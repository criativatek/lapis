<?php

namespace App\Services\Assessment\Moments;

use App\Domain\Assessment\CalculationEngine;
use App\Models\AssessmentMoment;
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
 * UMA RETIFICAÇÃO DIZ O QUE MUDOU NOS CRITÉRIOS (v2). A fundamentação de uma
 * versão retificada leva um bloco `rectification` com o hash da fundamentação
 * anterior e os códigos dos fatores que mudaram — por isso entra no hash. A da
 * versão original nunca é tocada: os critérios originais ficam como estavam.
 * Uma fundamentação v1 (sem o bloco) continua a ler-se sem erro.
 *
 * SÓ COPIAS DE VALORES. Nada de texto escrito pelo professor para além do nome
 * do perfil. Os pesos dos domínios não se repetem: já viajam no payload da
 * pauta.
 */
class AssessmentMomentBasis
{
    /** A forma deste documento. Só cresce. */
    public const CURRENT_VERSION = 2;

    /**
     * Os fatores que uma retificação compara, por código estável, pela ordem
     * em que se dizem.
     *
     * @var array<string, string>
     */
    public const CHANGE_LABELS = [
        'profile_version' => 'versão do perfil de avaliação',
        'scale' => 'escala',
        'rounding' => 'arredondamento',
        'absences' => 'tratamento de ausências',
        'domain_mode' => 'modo de cálculo dos domínios',
        'period_mode' => 'modo de resultado do período',
        'accumulated_mode' => 'modo de resultado acumulado',
        'period_weights' => 'pesos dos períodos',
        'domains' => 'domínios avaliados',
        'domain_weights' => 'ponderação dos domínios',
        'previous_basis_unrecorded' => 'fundamentação anterior não registada',
    ];

    public static function changeLabel(string $code): string
    {
        return self::CHANGE_LABELS[$code] ?? $code;
    }

    /**
     * @return array{basis: array<string, mixed>, hash: string, profile_version_id: int|null}
     */
    public function build(
        SchoolClass $class,
        ?EvaluationSheetExport $periodSheet = null,
        ?EvaluationSheetExport $accumulatedSheet = null,
        ?InterimAssessment $interim = null,
        ?AssessmentMoment $rectifying = null,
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

        if ($rectifying !== null) {
            $basis['rectification'] = $this->rectification($rectifying, $basis, $periodSheet, $interim);
        }

        return [
            'basis' => $basis,
            'hash' => CanonicalPayload::hash($basis),
            'profile_version_id' => $version?->id,
        ];
    }

    /**
     * O que mudou desde a versão que esta retifica: a fundamentação anterior
     * (o seu hash) e os códigos dos fatores diferentes. Lê do que ficou
     * guardado — a fundamentação e os payloads congelados das duas versões —
     * e só compara o que as duas têm: na fotografia intercalar não há pesos de
     * domínios, e então não se inventa essa comparação.
     *
     * @param  array<string, mixed>  $new  a fundamentação da versão nova, ainda sem este bloco
     * @return array{previous_basis_hash: string, changed: list<string>}
     */
    protected function rectification(AssessmentMoment $previous, array $new, ?EvaluationSheetExport $periodSheet, ?InterimAssessment $interim): array
    {
        /** @var array<string, mixed> $old */
        $old = $previous->basis;
        $oldProfile = is_array($old['profile'] ?? null) ? $old['profile'] : null;
        $newProfile = is_array($new['profile'] ?? null) ? $new['profile'] : null;

        $changed = [];

        if ($oldProfile === null) {
            $changed[] = 'previous_basis_unrecorded';
        } elseif ($newProfile !== null) {
            // `!=` entre arrays ignora a ordem das chaves, que o MySQL reordena nas colunas JSON.
            $differs = function (array $keys) use ($oldProfile, $newProfile): bool {
                foreach ($keys as $key) {
                    if (($oldProfile[$key] ?? null) != ($newProfile[$key] ?? null)) {
                        return true;
                    }
                }

                return false;
            };

            if ($differs(['version_ulid', 'version_number'])) {
                $changed[] = 'profile_version';
            }

            $oldScale = $this->scaleOf($previous);
            $newScale = $this->scaleOf(null, $periodSheet, $interim);

            if ($differs(['scale']) || ($oldScale !== null && $newScale !== null && $oldScale != $newScale)) {
                $changed[] = 'scale';
            }

            if ($differs(['rounding_mode', 'rounding_scale', 'rounding_stage'])) {
                $changed[] = 'rounding';
            }

            if ($differs(['absence_mode'])) {
                $changed[] = 'absences';
            }

            if ($differs(['domain_weight_mode'])) {
                $changed[] = 'domain_mode';
            }

            if ($differs(['period_result_mode'])) {
                $changed[] = 'period_mode';
            }

            if ($differs(['accumulated_mode'])) {
                $changed[] = 'accumulated_mode';
            }

            if ($differs(['period_weights'])) {
                $changed[] = 'period_weights';
            }
        }

        $before = $this->domainsOf($previous->periodSheet, $previous->interimAssessment);
        $after = $this->domainsOf($periodSheet, $interim);

        if ($before !== null && $after !== null) {
            if (array_keys($before) !== array_keys($after)) {
                $changed[] = 'domains';
            }

            // Só os pesos que as duas leituras dizem, dos domínios que as duas têm.
            $weighed = array_filter(
                array_intersect_key($before, $after),
                fn ($weight, $id): bool => $weight !== null && ($after[$id] ?? null) !== null,
                ARRAY_FILTER_USE_BOTH,
            );

            foreach (array_keys($weighed) as $id) {
                if ((float) $before[$id] !== (float) $after[$id]) {
                    $changed[] = 'domain_weights';

                    break;
                }
            }
        }

        return ['previous_basis_hash' => $previous->basis_hash, 'changed' => $changed];
    }

    /**
     * A escala como o conteúdo congelado a diz (nome, tipo e níveis), para
     * apanhar também uma escala personalizada que mudou de níveis sem mudar de
     * identidade. Null quando o conteúdo não a traz.
     *
     * @return array<string, mixed>|null
     */
    protected function scaleOf(?AssessmentMoment $moment, ?EvaluationSheetExport $sheet = null, ?InterimAssessment $interim = null): ?array
    {
        $sheet ??= $moment?->periodSheet;
        $interim ??= $moment?->interimAssessment;

        $scale = $sheet !== null
            ? ($sheet->payload['scale'] ?? null)
            : ($interim?->snapshot['scale'] ?? null);

        return is_array($scale) ? $scale : null;
    }

    /**
     * Os domínios do conteúdo, por id e por ordem, com o peso quando o conteúdo
     * o diz (a pauta diz; a fotografia intercalar não).
     *
     * @return array<int, string|null>|null null quando o conteúdo não lista domínios
     */
    protected function domainsOf(?EvaluationSheetExport $sheet, ?InterimAssessment $interim): ?array
    {
        $domains = $sheet !== null ? ($sheet->payload['domains'] ?? null) : ($interim?->snapshot['domains'] ?? null);

        if (! is_array($domains)) {
            return null;
        }

        $byId = [];

        foreach ($domains as $domain) {
            if (is_array($domain) && isset($domain['domain_id'])) {
                $byId[(int) $domain['domain_id']] = isset($domain['weight_percent']) ? (string) $domain['weight_percent'] : null;
            }
        }

        ksort($byId);

        return $byId;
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
