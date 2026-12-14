<?php

namespace App\Services\Reporting\Sections;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;

/**
 * «Medidas: previsto, aplicação e apreciação» do relatório individual (EE21): cada medida do
 * aluno disponível para relatórios, nos três blocos separados de MeasureBlocks. Opcional e
 * desligada por omissão; nunca reescrevível pela IA (SectionCatalogue::NOT_REWRITABLE).
 */
class StudentMeasuresComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::StudentMeasures;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $measures = (array) $context->fact('measures', []);

        if ($measures === []) {
            return ComposedSection::empty();
        }

        return ComposedSection::of(implode("\n\n", array_map(
            fn (array $measure): string => MeasureBlocks::write($measure, match ($measure['target'] ?? null) {
                // De grupo diz-se que é de grupo, nunca com quem.
                'group' => 'medida de grupo',
                'class' => 'medida para toda a turma',
                default => '',
            }),
            $measures,
        )), [ContentSource::Interventions]);
    }
}
