<?php

namespace App\Services\Reporting\Sections\Handover;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;
use App\Services\Reporting\Sections\SectionComposer;

/**
 * «Pendências conhecidas»: o que o Painel do Professor diria que falta fazer nesta turma,
 * e os momentos de avaliação por consolidar. Só o que a base de dados prova que falta; o
 * que a aplicação não sabe não é uma pendência — e a secção diz que é uma lista do que
 * ela conhece.
 */
class HandoverPendingComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::HandoverPending;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        if (! $context->hasFacts() || ! $context->fact('pending.available', false)) {
            return ComposedSection::empty();
        }

        $today = W::date($context->fact('today'));
        $corrections = (array) $context->fact('pending.corrections', []);
        $moments = (array) $context->fact('pending.moments_to_consolidate', []);

        $counts = [
            ['Aulas terminadas sem sumário', $context->fact('pending.summaries_missing')],
            ['Elementos em correção com alunos por corrigir', $context->fact('pending.corrections') === null ? null : count($corrections)],
            ['Elementos aplicados sem correção iniciada', $context->fact('pending.applied_without_correction')],
            ['Classificações propostas por confirmar', $context->fact('pending.classifications_proposed')],
            ['Classificações confirmadas por publicar', $context->fact('pending.classifications_confirmed')],
            ['Momentos de avaliação por consolidar', count($moments)],
            ['Alertas dos registos por tratar', $context->fact('pending.record_alerts')],
            ['Medidas com a revisão em atraso', $context->fact('pending.measure_reviews')],
        ];

        // `null` = a organização não tem o módulo: não é uma pendência a zero, é uma linha
        // que não existe.
        $counts = array_values(array_filter($counts, fn (array $row): bool => $row[1] !== null));
        $open = array_values(array_filter($counts, fn (array $row): bool => (int) $row[1] > 0));

        if ($open === []) {
            return ComposedSection::of(
                "A {$today} a aplicação não regista pendências nesta turma: não há sumários, correções, classificações, momentos de avaliação, alertas nem revisões de medidas por tratar.",
                [ContentSource::Lessons, ContentSource::Results, ContentSource::Records, ContentSource::Interventions],
            );
        }

        $paragraphs = [
            Phrase::list("Pendências que a aplicação regista nesta turma, a {$today}:", array_map(
                fn (array $row): string => $row[0].': '.(int) $row[1],
                $open,
            )),
            $moments === [] ? null : 'Momentos de avaliação por consolidar: '.implode('; ', $moments).'.',
        ];

        return ComposedSection::of(
            W::body($paragraphs),
            [ContentSource::Lessons, ContentSource::Results, ContentSource::Records, ContentSource::Interventions],
            W::data([
                W::table('Pendências', ['Pendência', 'Quantidade'], array_map(
                    fn (array $row): array => [$row[0], (string) (int) $row[1]],
                    $counts,
                )),
                W::table('Elementos em correção', ['Data', 'Elemento', 'Por corrigir'], array_map(
                    fn (array $correction): array => [
                        W::date($correction['applied_on']),
                        W::cell($correction['title']),
                        (int) $correction['pending_students'].' de '.(int) $correction['applicable_students'].' alunos',
                    ],
                    $corrections,
                )),
            ]),
        );
    }
}
