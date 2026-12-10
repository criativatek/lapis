<?php

namespace App\Services\Reporting\Sections\Synthesis;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\SectionComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisWriting as W;

/**
 * «Atividades»: as etiquetas do diário assinaladas nas sessões do AUTOR da síntese (as de
 * outro profissional são dele, como o sumário — DIARY_SESSION_TAGS), com quantas sessões
 * cada uma, e as estratégias registadas nas medidas e nos objetivos que ele pode ler.
 * Listas do que foi registado; nenhuma frase sobre o resultado delas.
 */
class SynthesisActivitiesComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::SynthesisActivities;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        if (! $context->hasFacts()) {
            return ComposedSection::empty();
        }

        $tags = (array) $context->fact('tags', []);
        $strategies = (array) $context->fact('strategies', []);
        $ownSessions = (int) $context->fact('sessions.own_sessions', 0);
        $paragraphs = [];

        if ($tags !== []) {
            $paragraphs[] = Phrase::list(
                'Atividades e estratégias assinaladas no diário, nas '.($ownSessions === 1 ? 'sessão registada' : $ownSessions.' sessões registadas').' por quem preparou esta síntese:',
                W::lines(array_map(fn (array $tag): string => $tag['label'].' ('.W::sessions((int) $tag['sessions']).')', $tags)),
            );
        }

        if ($strategies !== []) {
            $paragraphs[] = Phrase::list(
                'Estratégias registadas nas medidas e nos objetivos:',
                W::lines(array_map(fn (array $strategy): string => $strategy['text'].' ('.($strategy['source'] === 'measure' ? 'medida' : 'objetivo').': '.$strategy['context'].')', $strategies)),
            );
        }

        $tables = [];

        if ($tags !== []) {
            $tables[] = W::table('Etiquetas do diário', ['Etiqueta', 'Sessões'], array_map(
                fn (array $tag): array => [(string) $tag['label'], (string) (int) $tag['sessions']],
                $tags,
            ));
        }

        if ($strategies !== []) {
            $tables[] = W::table('Estratégias registadas', ['Origem', 'Registo', 'Estratégia'], array_map(
                fn (array $strategy): array => [$strategy['source'] === 'measure' ? 'Medida' : 'Objetivo', W::cell($strategy['context']), W::cell($strategy['text'])],
                $strategies,
            ));
        }

        if ($paragraphs === [] && $tables === []) {
            return ComposedSection::empty();
        }

        return ComposedSection::of(implode("\n\n", $paragraphs), [ContentSource::Accompaniment, ContentSource::Interventions], ['tables' => $tables]);
    }
}
