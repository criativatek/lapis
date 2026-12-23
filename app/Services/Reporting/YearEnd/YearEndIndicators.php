<?php

namespace App\Services\Reporting\YearEnd;

/**
 * O INDICADOR ESTATÍSTICO DESCRITIVO DA TURMA NO FIM DO ANO (decisão do responsável do produto).
 *
 * É a média aritmética dos valores individuais da avaliação contínua anual que o encerramento
 * preservou (`synthesis.students[].value`), cada aluno com valor a contar UMA vez, à precisão da
 * fonte (cadeias decimais, bcmath): só a apresentação arredonda. Não é a média das classificações
 * finais atribuídas pelo professor — essa não se calcula em lado nenhum.
 *
 *  - Sem resultado nunca é zero: quem não tem valor não entra, e conta-se à parte.
 *  - Nada se reconstrói: só se leem os valores guardados no fecho.
 *  - Valores que não sejam percentagens normalizadas (não numéricos ou fora de 0–100) não são
 *    comparáveis entre si: sem média, e diz-se.
 *  - Não altera o motor de avaliação nem qualquer classificação: só lê e descreve.
 *
 * AS MÉDIAS POR DOMÍNIO seguem o mesmo método, e ficam acompanhadas da cobertura (com resultado /
 * sem resultado). Duas coisas distintas se respondem aqui: a média de cada domínio, e se os
 * domínios são COMPARÁVEIS — o que só se demonstra quando todos têm resultado exatamente para o
 * mesmo conjunto de alunos (comparam-se os identificadores das inscrições, nunca só as contagens).
 */
final class YearEndIndicators
{
    private const SCALE = 10;

    /**
     * @param  list<array<string, mixed>>  $students  `year_end.students`
     * @param  list<array<string, mixed>>  $domains  `year_end.provenance.domains`
     * @param  int|null  $withoutReading  Alunos sem leitura contínua no fecho (null: o fecho não guardou a estatística que o diz).
     * @return array<string, mixed>
     */
    public static function for(array $students, array $domains, ?int $withoutReading = null): array
    {
        $values = [];
        $withoutValue = 0;
        $partial = 0;
        $comparable = true;

        foreach ($students as $student) {
            $value = $student['value'] ?? null;

            if ($value === null) {
                $withoutValue++;

                continue;
            }

            $percentage = self::percentage($value);

            if ($percentage === null) {
                $comparable = false;

                continue;
            }

            $values[] = $percentage;

            foreach ((array) ($student['units'] ?? []) as $unit) {
                if (($unit['value'] ?? null) === null) {
                    $partial++;

                    break;
                }
            }
        }

        $domainRows = [];
        $sets = [];
        $allDomainsComparable = true;
        // O fecho guarda cada domínio pelo NOME (é tudo o que o registo congelado tem): um nome repetido
        // não identifica um só domínio, e então a média desse nome não se apresenta nem se compara.
        $names = array_map(fn (array $domain): string => (string) ($domain['name'] ?? ''), $domains);
        // `array_count_values` transforma «1» ou «2024» em chaves inteiras: volta-se a texto antes de comparar.
        $repeated = array_map('strval', array_keys(array_filter(array_count_values($names), fn (int $count): bool => $count > 1)));

        foreach ($domains as $domain) {
            $name = (string) ($domain['name'] ?? '');
            $domainValues = [];
            $ids = [];
            // CADA DOMÍNIO DECIDE POR SI: um valor fora da escala num domínio não apaga a média de outro,
            // e o resultado não depende da ordem em que os domínios aparecem.
            $domainComparable = ! in_array($name, $repeated, true);

            foreach ($students as $student) {
                $reading = collect((array) ($student['domains'] ?? []))->firstWhere('name', $name);
                $value = is_array($reading) ? ($reading['value'] ?? null) : null;

                if ($value === null) {
                    continue;
                }

                $percentage = self::percentage($value);

                if ($percentage === null) {
                    $domainComparable = false;

                    continue;
                }

                $domainValues[] = $percentage;
                $ids[] = (int) $student['enrollment_id'];
            }

            $allDomainsComparable = $allDomainsComparable && $domainComparable;
            sort($ids);
            $sets[] = $ids;
            $domainRows[] = [
                'name' => $name,
                'mean' => $domainComparable ? self::mean($domainValues) : null,
                'with' => count($domainValues),
                'without' => count($students) - count($domainValues),
            ];
        }

        // OS MESMOS ALUNOS, não apenas o mesmo número deles — e só entre domínios que se podem ler.
        $sameStudents = $allDomainsComparable && count($sets) >= 2 && $sets[0] !== [] && count(array_unique(array_map(fn (array $ids): string => implode(',', $ids), $sets))) === 1;

        return [
            'comparable' => $comparable,
            'mean' => $comparable ? self::mean($values) : null,
            'considered' => count($values),
            'without_value' => $withoutValue,
            'without_reading' => $withoutReading,
            'partial' => $partial,
            'domains' => $domainRows,
            'domains_same_students' => $sameStudents,
        ];
    }

    /**
     * Média aritmética em bcmath de cadeias decimais; null se não há valores.
     *
     * @param  list<numeric-string>  $values
     * @return numeric-string|null
     */
    public static function mean(array $values): ?string
    {
        if ($values === []) {
            return null;
        }

        $sum = '0';

        foreach ($values as $value) {
            $sum = bcadd($sum, $value, self::SCALE);
        }

        return bcdiv($sum, (string) count($values), self::SCALE);
    }

    /** Compara dois valores decimais guardados à precisão da fonte. */
    public static function compare(string $left, string $right): int
    {
        if (! is_numeric($left) || ! is_numeric($right)) {
            return 0;
        }

        return bccomp($left, $right, self::SCALE);
    }

    /**
     * Uma percentagem normalizada: cadeia decimal simples entre 0 e 100; null se não é.
     *
     * @return numeric-string|null
     */
    protected static function percentage(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = (string) $value;

        if (preg_match('/^\d+(\.\d+)?$/', $text) !== 1 || ! is_numeric($text) || bccomp($text, '100', self::SCALE) > 0) {
            return null;
        }

        return $text;
    }
}
