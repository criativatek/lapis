<?php

namespace App\Services\Assessment\Moments;

/**
 * Os FATORES que condicionam a comparabilidade de dois momentos, lidos só do
 * que ficou guardado (a fundamentação e os payloads congelados).
 *
 * UM SÓ SÍTIO diz o que muda de um momento para outro: a retificação regista-o
 * (AssessmentMomentBasis) e a comparação entre momentos (CompareAssessmentMoments)
 * lê-o, e as duas não podem ter opiniões diferentes sobre o que é «os mesmos
 * critérios». Os códigos são os de AssessmentMomentBasis::CHANGE_LABELS.
 */
final class BasisFactors
{
    /**
     * Os códigos dos fatores que diferem, pela ordem em que CHANGE_LABELS os diz.
     *
     * @param  array<string, mixed>|null  $oldProfile  `basis.profile` do momento anterior
     * @param  array<string, mixed>|null  $newProfile  `basis.profile` do momento seguinte
     * @param  array<string, mixed>|null  $oldScale  a escala do conteúdo anterior, na forma em que o conteúdo a traz
     * @param  array<string, mixed>|null  $newScale  idem, do seguinte (a mesma forma)
     * @param  array<int, string|null>|null  $oldDomains  id do domínio => peso (null quando o conteúdo não o diz)
     * @param  array<int, string|null>|null  $newDomains  idem
     * @return list<string>
     */
    public static function changed(
        ?array $oldProfile,
        ?array $newProfile,
        ?array $oldScale,
        ?array $newScale,
        ?array $oldDomains,
        ?array $newDomains,
    ): array {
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

        if ($oldDomains !== null && $newDomains !== null) {
            if (array_keys($oldDomains) !== array_keys($newDomains)) {
                $changed[] = 'domains';
            }

            // Só os pesos que as duas leituras dizem, dos domínios que as duas têm.
            $weighed = array_filter(
                array_intersect_key($oldDomains, $newDomains),
                fn ($weight, $id): bool => $weight !== null && ($newDomains[$id] ?? null) !== null,
                ARRAY_FILTER_USE_BOTH,
            );

            foreach (array_keys($weighed) as $id) {
                if ((float) $oldDomains[$id] !== (float) $newDomains[$id]) {
                    $changed[] = 'domain_weights';

                    break;
                }
            }
        }

        return $changed;
    }
}
