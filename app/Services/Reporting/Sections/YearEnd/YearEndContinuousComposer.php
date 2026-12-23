<?php

namespace App\Services\Reporting\Sections\YearEnd;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;
use App\Services\Reporting\Sections\SectionComposer;

/**
 * «Avaliação contínua do ano (registada no encerramento)» — a turma, sem nomes.
 *
 * COPIA, NÃO CALCULA: a proveniência, as unidades e os pesos, as contagens de decisões e
 * a cobertura vêm do que o momento congelou (YearEndReading). Sem síntese íntegra, diz-se
 * isso mesmo e nada se reconstrói.
 */
class YearEndContinuousComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::YearEndContinuous;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $yearEnd = $context->fact('year_end');

        if (! is_array($yearEnd)) {
            return ComposedSection::empty();
        }

        if (! ($yearEnd['available'] ?? false)) {
            $sentence = YearEndWriting::unavailable($yearEnd['reason'] ?? null);

            return $sentence === null ? ComposedSection::empty() : ComposedSection::of($sentence, [ContentSource::Classification]);
        }

        $provenance = (array) $yearEnd['provenance'];
        $students = (array) $yearEnd['students'];
        $gaps = (array) $yearEnd['gaps'];
        $without = count((array) $gaps['students_without_reading']);
        $unconfirmed = count((array) $gaps['decisions_unconfirmed']);
        $confirmed = count($students) - $unconfirmed;

        $scaleKind = $provenance['scale_kind'] ?? null;
        $classSize = $context->fact('summary.students_total');
        $classSize = is_numeric($classSize) ? (int) $classSize : null;

        // «A turma tem N alunos; K têm…» só quando os K são alunos dos N — o mesmo universo, comparado pelos
        // identificadores das inscrições, nunca só pelas contagens. A dimensão da turma é a dos alunos da
        // leitura (quem frequenta); o fecho pode ter guardado a avaliação de quem já saiu. Se não se pode
        // verificar, ou se os conjuntos não coincidem, diz-se só quantos têm avaliação.
        if ($classSize !== null && ! $this->sameUniverse($students, $context->fact('students'))) {
            $classSize = null;
        }

        // ABRE COM A TURMA, A VERSÃO (com a data) E A COBERTURA; logo a seguir, o indicador da turma. A informação
        // pedagógica vem primeiro; o método do indicador fica numa nota curta, no fim.
        $stage = YearEndWriting::stage($provenance);
        $have = YearEndWriting::tense($provenance, 'tinham', 'têm');
        $paragraphs = [
            $classSize === null
                ? $stage.', '.YearEndWriting::tense($provenance, 'havia', 'há').' avaliação contínua anual registada para '.W::students(count($students)).'.'
                : 'A turma tem '.W::students($classSize).'; '.lcfirst($stage).', '.count($students).' '.(count($students) === 1 ? YearEndWriting::tense($provenance, 'tinha', 'tem') : $have).' avaliação contínua anual registada.',
        ];

        $indicators = (array) ($yearEnd['indicators'] ?? []);
        $indicatorSentence = YearEndWriting::indicatorSentence($indicators, $provenance);
        if ($indicatorSentence !== null) {
            $paragraphs[] = $indicatorSentence;
        }

        // Com a dimensão da turma conhecida, a abertura já diz quantos faltam; sem ela, diz-se aqui.
        if ($classSize === null && $gaps['statistics_available'] && $without > 0) {
            $paragraphs[] = W::count($without, 'aluno não tem', 'alunos não têm').' avaliação contínua registada no encerramento.';
        }

        // Por extenso e no feminino («nenhuma decisão…», «seis estavam…»): um zero aqui é um facto, não um resultado.
        $was = YearEndWriting::tense($provenance, 'estava', 'está');
        $were = YearEndWriting::tense($provenance, 'estavam', 'estão');
        $paragraphs[] = YearEndWriting::tense($provenance, 'No encerramento, ', 'Nesta versão, ')
            .Phrase::count($confirmed, 'decisão do professor '.$was.' confirmada', 'decisões do professor '.$were.' confirmadas', 'nenhuma', feminine: true)
            .' e '.($unconfirmed === 0 ? 'nenhuma' : Phrase::spelled($unconfirmed, feminine: true))
            .($unconfirmed === 1 ? ' '.$was.' por confirmar.' : ' '.$were.' por confirmar.');

        // A versão e a data, e QUANTOS alunos foram afetados: nunca quais, nem o motivo.
        if (is_array($yearEnd['original'] ?? null)) {
            $paragraphs[] = YearEndWriting::classRectification($yearEnd['original']);
        }

        // As alterações posteriores vêm DEPOIS do que o encerramento registou: são outra categoria.
        $laterChanges = YearEndWriting::classLaterChanges(array_values((array) ($yearEnd['later_changes'] ?? [])), $context->generatedOn);
        if ($laterChanges !== null) {
            $paragraphs[] = $laterChanges;
        }

        if (! $provenance['weights_declared']) {
            $paragraphs[] = ($provenance['period_noun']['article'] ?? 'As').' '.YearEndWriting::unitNoun($provenance, plural: true).' '.YearEndWriting::tense($provenance, 'não tinham', 'não têm').' pesos definidos.';
        } elseif ((array) $gaps['units_without_weight'] !== []) {
            $paragraphs[] = 'Sem peso definido: '.implode('; ', array_map(W::quote(...), (array) $gaps['units_without_weight'])).'.';
        }

        $decisions = [];
        $order = [];
        foreach ($students as $student) {
            $decision = $student['decision'] ?? null;

            if (is_array($decision) && YearEndWriting::isConfirmed($decision)) {
                $label = YearEndWriting::decision($student, $scaleKind);
                $decisions[$label] = ($decisions[$label] ?? 0) + 1;
                $order[$label] ??= (string) ($decision['level']['code'] ?? $decision['value'] ?? $label);
            }
        }

        // PELA ORDEM DA ESCALA (o código do nível ou o valor), nunca pela ordem em que apareceram.
        uksort($decisions, fn (string $left, string $right): int => strnatcmp($order[$left], $order[$right]));

        $decisionRows = [];
        foreach ($decisions as $label => $count) {
            $decisionRows[] = [W::cell((string) $label), (string) $count];
        }
        if ($unconfirmed > 0) {
            $decisionRows[] = ['Por confirmar', (string) $unconfirmed];
        }

        // Uma única linha «Por confirmar» repetiria o que o texto já diz: não se faz tabela.
        if ($decisions === []) {
            $decisionRows = [];
        }

        // OS DOMÍNIOS, cada um com a sua cobertura: a média da avaliação contínua dos alunos com
        // resultado, quantos são e quantos não têm. Sem resultado nunca é desempenho baixo.
        $domainRows = [];
        foreach ((array) ($indicators['domains'] ?? []) as $domain) {
            $domainRows[] = [
                W::cell((string) $domain['name']),
                (int) $domain['with'] === 0 ? YearEndWriting::NO_RESULT : ($domain['mean'] === null ? 'Não apresentada' : YearEndWriting::percentage($domain['mean'])),
                (string) $domain['with'],
                (string) $domain['without'],
            ];
        }

        $domainSentence = YearEndWriting::domainSentence($indicators);
        if ($domainSentence !== null) {
            $paragraphs[] = $domainSentence;
        }

        // O MÉTODO, POR ÚLTIMO: o que o indicador é e o que não é, numa nota curta.
        $method = YearEndWriting::indicatorMethod($indicators);
        if ($method !== null) {
            $paragraphs[] = $method;
        }

        $unitHeader = YearEndWriting::unitNoun($provenance, capital: true);

        return ComposedSection::of(W::body($paragraphs), [ContentSource::Classification], W::data([
            // Sem pesos declarados, a frase acima basta: uma coluna de «Não definido» não diz mais nada.
            W::table('Indicador anual da turma', ['Indicador', 'Valor'], YearEndWriting::indicatorRows($indicators)),
            W::table('Pesos dos '.YearEndWriting::unitNoun($provenance, plural: true), [$unitHeader, 'Peso'], $provenance['weights_declared'] ? array_map(
                fn (array $unit): array => [
                    W::cell((string) $unit['label']),
                    YearEndWriting::weight($unit['weight_percent'] ?? null, true),
                ],
                (array) $provenance['units'],
            ) : []),
            W::table('Decisões do professor', ['Classificação no encerramento', 'Alunos'], $decisionRows),
            W::table(
                'Avaliação contínua anual por domínio (de '.W::students(count($students)).' com avaliação contínua anual)',
                ['Domínio', 'Média da avaliação contínua', 'Alunos com resultado', 'Sem resultado'],
                $domainRows,
            ),
        ]));
    }

    /**
     * Se todos os alunos do fecho são alunos da leitura da turma (pela inscrição).
     *
     * @param  array<mixed>  $students  `year_end.students`
     */
    protected function sameUniverse(array $students, mixed $reading): bool
    {
        if (! is_array($reading) || $reading === []) {
            return false;
        }

        $readingIds = [];
        foreach ($reading as $row) {
            if (is_array($row) && isset($row['enrollment_id'])) {
                $readingIds[(int) $row['enrollment_id']] = true;
            }
        }

        foreach ($students as $student) {
            if (! is_array($student) || ! isset($readingIds[(int) ($student['enrollment_id'] ?? 0)])) {
                return false;
            }
        }

        return true;
    }
}
