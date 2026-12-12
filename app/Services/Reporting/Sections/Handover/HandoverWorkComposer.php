<?php

namespace App\Services\Reporting\Sections\Handover;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;
use App\Services\Reporting\Sections\SectionComposer;

/**
 * «Trabalho realizado»: as aulas do período de referência, o último número de lição e os
 * últimos sumários — a matéria lecionada, tal como foi sumariada.
 *
 * AS AULAS NÃO LECIONADAS SAEM NUM SÓ NÚMERO. Nunca o motivo de uma ausência nem a causa
 * de uma aula não realizada: os factos já chegam sem eles (ClassHandoverSource).
 */
class HandoverWorkComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::HandoverWork;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        if (! $context->hasFacts() || ! $context->fact('lessons.available', false)) {
            return ComposedSection::empty();
        }

        $from = W::date($context->fact('interval.from'));
        $to = W::date($context->fact('interval.to'));
        $planned = (int) $context->fact('lessons.totals.planned', 0);
        $taught = (int) $context->fact('lessons.totals.taught', 0);
        $other = (int) $context->fact('lessons.totals.other_activity', 0);
        $notTaught = (int) $context->fact('lessons.totals.not_taught', 0);
        $notRecorded = (int) $context->fact('lessons.totals.not_recorded', 0);
        $lastNumbers = (array) $context->fact('lessons.last_numbers', []);
        $summaries = (array) $context->fact('lessons.summaries', []);
        $summariesTotal = (int) $context->fact('lessons.summaries_total', 0);

        $paragraphs = [];

        $paragraphs[] = $planned === 0
            ? "Não há aulas registadas entre {$from} e {$to}."
            : "Entre {$from} e {$to} ".($planned === 1 ? 'estava prevista' : 'estavam previstas').' '.W::count($planned, 'aula', 'aulas').': '
                .W::count($taught, 'lecionada', 'lecionadas').', '
                .$other.' com a turma noutra atividade letiva, '
                .W::count($notTaught, 'não lecionada', 'não lecionadas').' e '
                .$notRecorded.' por registar.';

        if (count($lastNumbers) === 1) {
            $paragraphs[] = 'Último número de lição: '.$lastNumbers[0]['number'].' ('.W::date($lastNumbers[0]['date']).').';
        } elseif (count($lastNumbers) > 1) {
            $paragraphs[] = 'Último número de lição: '.implode('; ', array_map(
                fn (array $last): string => $last['context'].' — '.$last['number'].' ('.W::date($last['date']).')',
                $lastNumbers,
            )).'.';
        } elseif ($planned > 0) {
            $paragraphs[] = 'Não há número de lição registado no período de referência.';
        }

        $paragraphs[] = match (true) {
            $summariesTotal === 0 => 'Não há sumários registados no período de referência.',
            $summariesTotal <= count($summaries) => 'No período de referência '.($summariesTotal === 1 ? 'há 1 aula com sumário, listada' : "há {$summariesTotal} aulas com sumário, listadas").' na tabela «Últimos sumários».',
            default => "No período de referência há {$summariesTotal} aulas com sumário; a tabela «Últimos sumários» lista os ".count($summaries).' mais recentes, e os restantes consultam-se nas Aulas da turma.',
        };

        $severalContexts = count(array_unique(array_column($summaries, 'context'))) > 1;

        return ComposedSection::of(W::body($paragraphs), [ContentSource::Lessons], W::data([
            W::table('Aulas no período de referência', ['Indicador', 'Aulas'], $planned === 0 ? [] : [
                ['Previstas', (string) $planned],
                ['Lecionadas', (string) $taught],
                ['Turma noutra atividade letiva', (string) $other],
                ['Não lecionadas', (string) $notTaught],
                ['Por registar', (string) $notRecorded],
            ]),
            W::table('Últimos sumários', $severalContexts ? ['Data', 'Lição', 'Turma ou turno', 'Sumário'] : ['Data', 'Lição', 'Sumário'], array_map(
                fn (array $summary): array => $severalContexts
                    ? [W::date($summary['date']), W::cell($summary['number']), W::cell($summary['context']), W::cell($summary['content'])]
                    : [W::date($summary['date']), W::cell($summary['number']), W::cell($summary['content'])],
                $summaries,
            )),
        ]));
    }
}
