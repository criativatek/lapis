<?php

namespace App\Services\Reporting\Sections\Synthesis;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\SectionComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisWriting as W;

/**
 * «Identificação e âmbito» da síntese de avaliação: de quem, de quando a quando, por
 * quem, em que acompanhamento. Só factos de identificação; nunca reescrevível.
 */
class SynthesisScopeComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::SynthesisScope;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        if (! $context->hasFacts()) {
            return ComposedSection::empty();
        }

        $identification = (string) $context->fact('student.identification', '');
        $from = W::date($context->fact('interval.from'));
        $to = W::date($context->fact('interval.to'));
        $author = (string) $context->fact('author.name', '');
        $responsibility = $context->fact('accompaniment.responsibility_label');
        // Uma síntese congelada antes de as responsabilidades serem uma lista não traz a contagem.
        $several = (int) $context->fact('accompaniment.responsibility_count', 1) > 1;
        $since = $context->fact('accompaniment.starts_on');

        $sentences = [
            "Síntese de avaliação de {$identification}, relativa ao intervalo de {$from} a {$to}.",
            $responsibility === null
                ? "Preparada por {$author}."
                : "Preparada por {$author}, no acompanhamento com ".($several ? 'as responsabilidades ' : 'a responsabilidade ').W::quote((string) $responsibility).', desde '.W::date($since).'.',
            'Reúne os registos do intervalo que quem a preparou pode consultar na aplicação, tal como foram registados.',
        ];

        // UMA SÍNTESE COM ESCOLHA DIZ QUE É PARCIAL (EE21-4), e quanto ficou de fora.
        $partial = $context->fact('partial');

        if (is_array($partial)) {
            // Do que não havia nada no intervalo não há nada a dizer que ficou de fora.
            $parts = array_filter([
                $partial['measures'][1] === 0 ? null : $partial['measures'][0].' de '.W::count($partial['measures'][1], 'medida', 'medidas'),
                $partial['goals'][1] === 0 ? null : $partial['goals'][0].' de '.W::count($partial['goals'][1], 'objetivo', 'objetivos', feminine: false),
            ]);
            $sentences[] = 'Síntese parcial, por escolha de quem a preparou'.($parts === [] ? '' : ': inclui '.implode(' e ', $parts).' do intervalo')
                .'. As sessões, as atividades e as observações não dependem desta escolha.';
        }

        return ComposedSection::of(implode(' ', $sentences), [ContentSource::Accompaniment], [
            'tables' => [W::table(null, ['Campo', 'Registo'], [
                ['Aluno', W::cell($identification)],
                ['Intervalo', $from.' a '.$to],
                ['Âmbito', W::cell((string) $context->fact('interval.label', ''))],
                ['Preparada por', W::cell($author)],
                [$several ? 'Responsabilidades' : 'Responsabilidade', W::cell($responsibility === null ? null : (string) $responsibility)],
            ])],
        ]);
    }
}
