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
 *
 * AS ETIQUETAS PESSOAIS NUNCA PELO NOME: são só do dono (§10.16), e a síntese lê-a quem
 * acompanha o aluno. Entram contadas — «N registos com etiquetas pessoais» —, no texto e
 * na tabela; as do sistema, pelo nome.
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
        $personal = (int) $context->fact('personal_tag_sessions', 0);
        $strategies = (array) $context->fact('strategies', []);
        $ownSessions = (int) $context->fact('sessions.own_sessions', 0);
        $paragraphs = [];

        if ($tags !== [] || $personal > 0) {
            $lines = array_map(fn (array $tag): string => $tag['label'].' ('.W::sessions((int) $tag['sessions']).')', $tags);

            if ($personal > 0) {
                $lines[] = self::personalLine($personal);
            }

            $paragraphs[] = Phrase::list(
                'Atividades e estratégias assinaladas no diário, nas '.($ownSessions === 1 ? 'sessão registada' : $ownSessions.' sessões registadas').' por quem preparou esta síntese:',
                W::lines($lines),
            );
        }

        if ($strategies !== []) {
            $paragraphs[] = Phrase::list(
                'Estratégias registadas nas medidas e nos objetivos:',
                W::lines(array_map(fn (array $strategy): string => $strategy['text'].' ('.($strategy['source'] === 'measure' ? 'medida' : 'objetivo').': '.$strategy['context'].')', $strategies)),
            );
        }

        $tables = [];

        if ($tags !== [] || $personal > 0) {
            $rows = array_map(
                fn (array $tag): array => [(string) $tag['label'], (string) (int) $tag['sessions']],
                $tags,
            );

            if ($personal > 0) {
                $rows[] = ['Registos com etiquetas pessoais', (string) $personal];
            }

            $tables[] = W::table('Etiquetas do diário', ['Etiqueta', 'Sessões'], $rows);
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

    /** «1 registo com etiquetas pessoais», «3 registos com etiquetas pessoais». */
    private static function personalLine(int $sessions): string
    {
        return W::count($sessions, 'registo', 'registos', feminine: false).' com etiquetas pessoais';
    }
}
