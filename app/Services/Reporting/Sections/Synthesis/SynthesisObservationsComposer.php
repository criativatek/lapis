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
 * «Observações»: as apreciações qualitativas por sessão (quantas de cada nível e a
 * sequência no tempo) e as observações individuais registadas sobre o aluno — as do
 * autor e as de outros profissionais que a tabela de leitura lhe abre. Citadas tal como
 * foram escritas; a sequência mostra-se, não se interpreta.
 */
class SynthesisObservationsComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::SynthesisObservations;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $counts = (array) $context->fact('appraisals.counts', []);
        $sequence = (array) $context->fact('appraisals.sequence', []);
        $observations = (array) $context->fact('observations', []);

        if (! $context->hasFacts() || ($counts === [] && $observations === [])) {
            return ComposedSection::empty();
        }

        $paragraphs = [];
        $tables = [];

        if ($counts !== []) {
            $total = array_sum(array_map(fn (array $row): int => (int) $row['count'], $counts));
            $paragraphs[] = 'Apreciação qualitativa registada em '.W::sessions($total).': '
                .implode('; ', array_map(fn (array $row): string => $row['label'].' — '.(int) $row['count'], $counts)).'.';
            $paragraphs[] = 'Pela ordem das sessões: '
                .implode('; ', array_map(fn (array $row): string => W::date($row['date'] ?? null).' — '.$row['label'], $sequence)).'.';

            $tables[] = W::table('Apreciações por sessão', ['Data', 'Apreciação registada'], array_map(
                fn (array $row): array => [W::date($row['date'] ?? null), W::cell($row['label'] ?? null)],
                $sequence,
            ));
        }

        if ($observations !== []) {
            $paragraphs[] = Phrase::list(
                'Observações registadas nas sessões:',
                W::lines(array_map(fn (array $row): string => W::date($row['date'] ?? null).' ('.$row['professional'].'): '.W::quote((string) $row['text']), $observations)),
            );

            $tables[] = W::table('Observações registadas', ['Data', 'Profissional', 'Observação'], array_map(
                fn (array $row): array => [W::date($row['date'] ?? null), W::cell($row['professional'] ?? null), W::cell($row['text'] ?? null)],
                $observations,
            ));
        }

        return ComposedSection::of(implode("\n\n", $paragraphs), [ContentSource::Accompaniment], ['tables' => $tables]);
    }
}
