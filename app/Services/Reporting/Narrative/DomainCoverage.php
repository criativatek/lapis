<?php

namespace App\Services\Reporting\Narrative;

/**
 * QUEM PODE SER COMPARADO COM QUEM, entre domínios.
 *
 * Um domínio com resultados de três dos seis alunos e outro com resultados dos seis não medem a
 * mesma população: pô-los lado a lado a dizer «o melhor» e «o pior» é uma conclusão que os dados
 * não sustentam. Por isso só se comparam entre si os domínios com a MESMA cobertura — a máxima
 * entre os que têm resultados. Os de cobertura menor ficam à parte, com a sua contagem, e os que
 * não têm resultado nenhum dizem-se «sem resultados»: ausência de avaliação nunca é desempenho
 * negativo (§41).
 *
 * SÓ CONTA E COMPARA CONTAGENS. Nenhum limiar novo, nenhuma média nova.
 *
 * Cada linha traz `label`, `value` (a média citada, ou null), `with` (quantos alunos têm resultado
 * no domínio, ou null se a fonte não o diz — então a cobertura não se conhece e nada se exclui) e
 * `total` (quantos alunos o domínio abrange, ou null).
 */
final class DomainCoverage
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{comparable: list<array<string, mixed>>, partial: list<array<string, mixed>>, none: list<array<string, mixed>>, coverage: int|null, total: int|null}
     */
    public static function split(array $rows): array
    {
        $valued = [];
        $none = [];

        foreach ($rows as $row) {
            if ($row['value'] !== null && is_numeric((string) $row['value'])) {
                $valued[] = $row;
            } else {
                $none[] = $row;
            }
        }

        $known = array_filter(array_column($valued, 'with'), fn ($with): bool => $with !== null);
        $coverage = $known === [] ? null : (int) max($known);

        if ($coverage === null) {
            return ['comparable' => $valued, 'partial' => [], 'none' => $none, 'coverage' => null, 'total' => null];
        }

        $comparable = array_values(array_filter($valued, fn (array $row): bool => $row['with'] === $coverage));
        $partial = array_values(array_filter($valued, fn (array $row): bool => $row['with'] !== null && $row['with'] < $coverage));

        return ['comparable' => $comparable, 'partial' => $partial, 'none' => $none, 'coverage' => $coverage, 'total' => $comparable[0]['total'] ?? null];
    }

    /**
     * A linha de um domínio, com as contagens que a fonte diz (null onde não diz).
     *
     * @param  array<string, mixed>  $domain
     * @return array{with: int|null, total: int|null}
     */
    public static function counts(array $domain): array
    {
        $with = isset($domain['students_with_result']) ? (int) $domain['students_with_result'] : null;
        $without = isset($domain['students_without_result']) ? (int) $domain['students_without_result'] : null;

        return ['with' => $with, 'total' => $with !== null && $without !== null ? $with + $without : null];
    }
}
