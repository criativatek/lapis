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

        $paragraphs = [
            'Informação lida do momento '.W::quote((string) $provenance['label']).', versão '.(int) $provenance['version']
                .', de '.W::date($provenance['reference_date']).'. Não foi recalculada.',
        ];

        if (is_array($yearEnd['original'] ?? null)) {
            array_push($paragraphs, ...YearEndWriting::rectificationParagraphs($yearEnd['original']));
        }

        $paragraphs[] = 'Há avaliação contínua registada para '.W::students(count($students)).'.'
            .($gaps['statistics_available'] && $without > 0
                ? ' '.W::count($without, 'aluno não tem', 'alunos não têm').' avaliação contínua registada no encerramento.'
                : '');

        // Por extenso e no feminino («nenhuma decisão…», «seis estavam…»): um zero aqui é um facto, não um resultado.
        $paragraphs[] = 'No encerramento, '.Phrase::count($confirmed, 'decisão do professor estava confirmada', 'decisões do professor estavam confirmadas', 'nenhuma', feminine: true)
            .' e '.($unconfirmed === 0 ? 'nenhuma' : Phrase::spelled($unconfirmed, feminine: true))
            .($unconfirmed === 1 ? ' estava por confirmar.' : ' estavam por confirmar.');

        if (! $provenance['weights_declared']) {
            $paragraphs[] = 'Os pesos das unidades não estavam declarados no perfil de avaliação.';
        } elseif ((array) $gaps['units_without_weight'] !== []) {
            $paragraphs[] = 'Sem peso declarado: '.implode('; ', array_map(W::quote(...), (array) $gaps['units_without_weight'])).'.';
        }

        $decisions = [];
        foreach ($students as $student) {
            $decision = $student['decision'] ?? null;

            if (is_array($decision) && YearEndWriting::isConfirmed($decision)) {
                $label = YearEndWriting::decision($student);
                $decisions[$label] = ($decisions[$label] ?? 0) + 1;
            }
        }

        $decisionRows = [];
        foreach ($decisions as $label => $count) {
            $decisionRows[] = [W::cell((string) $label), (string) $count];
        }
        if ($unconfirmed > 0) {
            $decisionRows[] = ['Por confirmar', (string) $unconfirmed];
        }

        return ComposedSection::of(W::body($paragraphs), [ContentSource::Classification], W::data([
            W::table('Unidades e pesos', ['Unidade', 'Peso'], array_map(
                fn (array $unit): array => [
                    W::cell((string) $unit['label']),
                    YearEndWriting::weight($unit['weight_percent'] ?? null, (bool) $provenance['weights_declared']),
                ],
                (array) $provenance['units'],
            )),
            W::table('Decisões do professor', ['Nível/decisão', 'Alunos'], $decisionRows),
            W::table('Sem avaliação contínua registada', ['Situação', 'Alunos'], $gaps['statistics_available'] && $without > 0
                ? [['Sem avaliação contínua registada no encerramento', (string) $without]]
                : []),
        ]));
    }
}
