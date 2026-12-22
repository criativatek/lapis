<?php

namespace App\Services\Reporting\Sections;

use App\Domain\Assessment\Bc;
use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\Narrative\Absence;
use App\Services\Reporting\Narrative\DomainCoverage;
use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\ReportContext;

/**
 * «Análise dos resultados por domínio».
 *
 * THE LINE THIS SECTION MUST NOT CROSS (§13). «O domínio da Escrita apresentou
 * o resultado médio mais baixo» is a description of the data. «Os alunos não
 * estudam» is a claim about people, and no arrangement of these numbers
 * supports it. So this names which domain averaged highest and which lowest,
 * gives the figures, and stops — the interpretation belongs to the sections a
 * teacher fills in, and to the plan that allows them.
 *
 * IT DOES NOT RANK WHAT IS NOT COMPARABLE. Two domains averaged over different
 * numbers of students are stated with their own counts rather than lined up as
 * if they measured the same population; and where fewer than two domains have a
 * figure at all, there is no «mais elevado» to name and the section says only
 * what it knows.
 */
class DomainResultsComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::DomainResults;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $facts = $context->fact('domains');
        $domains = is_array($facts) ? array_values(array_filter($facts, 'is_array')) : [];

        if ($domains === []) {
            return ComposedSection::of(
                Absence::noData('os resultados por domínio'),
                [ContentSource::Statistics],
            );
        }

        $rows = $this->rows($domains, $context);
        $withValue = array_values(array_filter($rows, fn (array $row) => $row['value'] !== null));

        if ($withValue === []) {
            return ComposedSection::of(
                Absence::noData('os resultados por domínio'),
                [ContentSource::Statistics],
                ['domains' => $rows],
            );
        }

        // THE TEXT INTERPRETS; THE TABLE DOCUMENTS (§15, §16). Reciting every
        // domain and its average in a sentence, immediately above a table
        // holding exactly that, is a table read aloud.
        // SÓ SE COMPARAM DOMÍNIOS COM A MESMA COBERTURA (DomainCoverage): quem tem resultados de menos
        // alunos fica à parte, com a sua contagem, e quem não tem nenhum diz-se «sem resultados».
        $split = DomainCoverage::split($rows);
        $comparable = $split['comparable'];

        return ComposedSection::of(
            Phrase::body([
                Phrase::paragraph([
                    $this->extremesSentence($comparable, $split['partial'] === []),
                    $this->successSentence($comparable),
                ]),
                $this->coverageSentence($split),
                $this->scopeSentence($context),
                // «Esta análise por domínio não inclui N alunos...» (req 3) —
                // a análise por domínio é sempre `AttendingOnly`
                // (`BuildClassStatistics::domainStatistics()`), qualquer que
                // seja o universo escolhido para os outros números.
                $context->fact('notes.domain_exclusion'),
            ]),
            [ContentSource::Statistics, ContentSource::Results],
            ['domains' => $rows],
        );
    }

    /**
     * One row per domain, with the figure the report actually quotes.
     *
     * THE ACCUMULATED FIGURE WHERE THE CLASS READING IS ACCUMULATED. A section
     * that quoted the period average under a headline stating the accumulated
     * one would put two different questions on the same page under one name
     * (§7).
     *
     * @param  list<array<string, mixed>>  $domains
     * @return list<array<string, mixed>>
     */
    protected function rows(array $domains, ReportContext $context): array
    {
        $accumulated = $context->fact('primary.kind') === 'accumulated';

        return array_map(function (array $domain) use ($accumulated): array {
            $value = $accumulated
                ? ($domain['accumulated_average'] ?? $domain['period_average'] ?? null)
                : ($domain['period_average'] ?? null);

            return [
                'label' => (string) ($domain['label'] ?? '—'),
                'value' => $value,
                'period_average' => $domain['period_average'] ?? null,
                'accumulated_average' => $domain['accumulated_average'] ?? null,
                'students_with_result' => (int) ($domain['students_with_result'] ?? 0),
                'with' => (int) ($domain['students_with_result'] ?? 0),
                'total' => (int) ($domain['students_with_result'] ?? 0) + (int) ($domain['students_without_result'] ?? 0),
                'students_without_result' => (int) ($domain['students_without_result'] ?? 0),
                'succeeded' => (int) ($domain['succeeded'] ?? 0),
                'placed' => (int) ($domain['placed'] ?? 0),
                'success_rate' => $domain['success_rate'] ?? null,
                'qualitative_band' => $domain['qualitative_band'] ?? null,
            ];
        }, $domains);
    }

    /**
     * A domain's figure as a comparable decimal string.
     *
     * The read model hands these over as DECIMAL strings and they stay strings:
     * comparing them as floats would introduce the very drift the assessment
     * core avoids, and this ordering decides which domain the report names as
     * highest. Bc::of is the project's own normaliser and rejects anything that
     * is not a number.
     *
     * @return numeric-string
     */
    protected function comparable(mixed $value): string
    {
        $text = is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';

        return is_numeric($text) ? Bc::of($text) : '0';
    }

    /**
     * The two domains worth naming, and their figures.
     *
     * NO ARTICLE IN FRONT OF A DOMAIN NAME. «a Leitura» and «o Cálculo» differ
     * in gender, and a school names its own domains — so the sentence is built
     * to work without one, rather than guessing (§15).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    protected function extremesSentence(array $rows, bool $nothingLeftOut = true): ?string
    {
        if ($rows === []) {
            return null;
        }

        if (count($rows) === 1) {
            // Um domínio sozinho só descreve o que há quando nenhum outro ficou de fora por cobertura.
            if (! $nothingLeftOut) {
                return null;
            }

            return Phrase::sentence(
                'O resultado médio registou-se em',
                (string) $rows[0]['label'],
                '('.Phrase::percentage($rows[0]['value']).')',
            );
        }

        $sorted = $rows;
        usort($sorted, fn (array $a, array $b) => bccomp(
            $this->comparable($b['value']),
            $this->comparable($a['value']),
            4,
        ));

        $highest = $sorted[0];
        $lowest = $sorted[count($sorted) - 1];

        // All equal: naming a highest and a lowest would manufacture a
        // difference the data does not have.
        if (bccomp($this->comparable($highest['value']), $this->comparable($lowest['value']), 4) === 0) {
            return 'Os domínios apresentaram resultados médios equivalentes entre si.';
        }

        return Phrase::sentence(
            'O resultado médio mais elevado registou-se em',
            (string) $highest['label'],
            '('.Phrase::percentage($highest['value']).')',
            'e o mais baixo em',
            (string) $lowest['label'],
            '('.Phrase::percentage($lowest['value']).')',
        );
    }

    /**
     * Where the positive mentions are concentrated, and where they are not.
     *
     * NOT A LIST OF EVERY DOMAIN (§16). The table carries «5 / 6» for each one;
     * the sentence names only the domain where the fewest students reached a
     * positive mention, which is the thing a teacher acts on.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    protected function successSentence(array $rows): ?string
    {
        $withPlaced = array_values(array_filter($rows, fn (array $row) => $row['placed'] > 0));

        if (count($withPlaced) < 2) {
            return null;
        }

        $sorted = $withPlaced;
        usort($sorted, fn (array $a, array $b) => bccomp(
            $this->comparable($a['success_rate']),
            $this->comparable($b['success_rate']),
            4,
        ));

        $weakest = $sorted[0];

        // Everywhere the same: naming one domain would invent a difference.
        if (bccomp(
            $this->comparable($weakest['success_rate']),
            $this->comparable($sorted[count($sorted) - 1]['success_rate']),
            4,
        ) === 0) {
            return null;
        }

        return Phrase::sentence(
            'Foi em',
            (string) $weakest['label'],
            'que menos alunos alcançaram menção positiva:',
            Phrase::ratio((int) $weakest['succeeded'], (int) $weakest['placed']),
        );
    }

    /**
     * Who is left out of the comparison, and why — said with counts, never as a low average.
     *
     *  - the compared domains cover fewer students than the class has: the rest have no result
     *    and are absent from the averages, not low in them;
     *  - domains with results of fewer students than the compared ones: named with their own
     *    coverage («Gramática: resultados de 3 dos 6 alunos») and kept out of the comparison;
     *  - domains with no result at all: «sem resultados» (§41).
     *
     * @param  array{comparable: list<array<string, mixed>>, partial: list<array<string, mixed>>, none: list<array<string, mixed>>, coverage: int|null, total: int|null}  $split
     */
    protected function coverageSentence(array $split): ?string
    {
        $sentences = [];

        if ($split['comparable'] !== [] && $split['coverage'] !== null && $split['total'] !== null && $split['coverage'] < $split['total']) {
            $sentences[] = Phrase::sentence(
                'Nos domínios comparados, os resultados dizem respeito a',
                $split['coverage'].' '.Phrase::outOf($split['total']).';',
                'os restantes não têm resultado apurado, pelo que não entram nas respetivas médias',
            );
        }

        if ($split['partial'] !== []) {
            $items = array_map(
                fn (array $row): string => $row['label'].': resultados de '.$row['with'].' '.Phrase::outOf((int) $row['total']),
                $split['partial'],
            );

            $sentences[] = Phrase::sentence(
                'Domínios com cobertura incompleta, que não entram em comparações entre domínios:',
                implode('; ', $items),
            );
        }

        if ($split['none'] !== []) {
            $sentences[] = Phrase::sentence(
                'Sem resultados:',
                Phrase::items(array_map(fn (array $row): string => (string) $row['label'], $split['none'])),
            ).' A ausência de resultados não corresponde a desempenho negativo.';
        }

        return $sentences === [] ? null : Phrase::paragraph($sentences);
    }

    /**
     * What the counts and the averages of the table are about, when the class reading is the
     * accumulated one: the whole year up to the moment, for the average, the positives and the
     * students without result alike.
     */
    protected function scopeSentence(ReportContext $context): ?string
    {
        return $context->fact('primary.kind') === 'accumulated'
            ? 'As médias, as menções positivas e as contagens de alunos sem resultado de cada domínio referem-se à leitura acumulada, do início do ano letivo ao momento do relatório.'
            : null;
    }
}
