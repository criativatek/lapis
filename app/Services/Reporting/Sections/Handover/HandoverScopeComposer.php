<?php

namespace App\Services\Reporting\Sections\Handover;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;
use App\Services\Reporting\Sections\SectionComposer;

/**
 * «Identificação e período de referência»: que turma, que disciplina, que ano letivo, de
 * quando a quando, por quem, e a que dia se referem os números que não são do intervalo.
 */
class HandoverScopeComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::HandoverScope;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        if (! $context->hasFacts()) {
            return ComposedSection::empty();
        }

        $label = (string) $context->fact('class.label', '');
        $subject = (string) $context->fact('class.subject', '');
        $year = (string) $context->fact('class.academic_year', '');
        $from = W::date($context->fact('interval.from'));
        $to = W::date($context->fact('interval.to'));
        $today = W::date($context->fact('today'));
        $author = trim((string) $context->fact('author.name', ''));

        $sentences = [
            "Síntese de passagem de testemunho da turma {$label}, de {$subject}, no ano letivo {$year}.",
            "Período de referência: de {$from} a {$to}.",
            $author === '' ? null : "Preparada por {$author}.",
            'Reúne o que está registado na aplicação sobre a turma, tal como foi registado. '
            ."As aulas, os sumários e os elementos de avaliação realizados são os do período de referência; a situação da turma, as medidas, os alunos a acompanhar e as pendências são os de {$today}, o dia em que o documento foi gerado.",
        ];

        return ComposedSection::of(implode(' ', array_filter($sentences)), [ContentSource::Identity], W::data([
            W::table(null, ['Campo', 'Registo'], [
                ['Turma', W::cell($label)],
                ['Disciplina', W::cell($subject)],
                ['Ano letivo', W::cell($year)],
                ['Período de referência', $from.' a '.$to],
                ['Preparada por', W::cell($author)],
                ['Gerada em', $today],
            ]),
        ]));
    }
}
