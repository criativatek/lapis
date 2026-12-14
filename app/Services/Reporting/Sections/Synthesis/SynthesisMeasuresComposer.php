<?php

namespace App\Services\Reporting\Sections\Synthesis;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\MeasureBlocks;
use App\Services\Reporting\Sections\SectionComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisWriting as W;

/**
 * «Medidas, implementação e decisões»: as medidas ancoradas no aluno e as da turma que
 * lhe chegam, cada uma em três blocos separados (MeasureBlocks, EE21) — o previsto, o
 * registado sobre a aplicação (implementação nas revisões e exceções) e a apreciação da
 * eficácia —, TAL COMO REGISTADOS. Sem apreciação registada diz-se «Não avaliada»; nunca
 * se deduz eficácia nem aplicação de nada, muito menos do número de sessões (D11).
 */
class SynthesisMeasuresComposer implements SectionComposer
{
    public const NOT_ASSESSED = 'Não avaliada';

    public function key(): SectionKey
    {
        return SectionKey::SynthesisMeasures;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $measures = (array) $context->fact('measures', []);
        $excluded = (int) $context->fact('measures_not_for_reports', 0);

        if (! $context->hasFacts() || ($measures === [] && $excluded === 0)) {
            return ComposedSection::empty();
        }

        $paragraphs = [];
        $rows = [];

        foreach ($measures as $measure) {
            $title = MeasureBlocks::title($measure);
            $reviews = (array) ($measure['reviews'] ?? []);

            // Previsto, registado sobre a aplicação e apreciação da eficácia: três blocos, nunca
            // num parágrafo só (EE21).
            $paragraphs[] = MeasureBlocks::write($measure, ($measure['anchor'] ?? null) === 'class'
                ? 'medida da turma '.W::cell($measure['class_label'] ?? null)
                : 'ligada ao aluno no acompanhamento'.(($measure['history'] ?? false) ? ', de um acompanhamento terminado' : ''));

            $last = $reviews === [] ? null : $reviews[count($reviews) - 1];
            $rows[] = [
                $title,
                ($measure['anchor'] ?? null) === 'class' ? 'Turma '.W::cell($measure['class_label'] ?? null) : 'Acompanhamento',
                W::cell($measure['status_label'] ?? null),
                W::date($measure['started_on'] ?? null).(($measure['expected_end_on'] ?? null) === null ? '' : ' a '.W::date($measure['expected_end_on'])),
                ! ($measure['detail'] ?? false) ? '—' : ($last === null ? 'Sem revisão' : W::date($last['date'] ?? null)),
                ! ($measure['detail'] ?? false) ? '—' : ($last['effectiveness_label'] ?? self::NOT_ASSESSED),
                ! ($measure['detail'] ?? false) || $last === null ? '—' : W::cell($last['decision_label'] ?? null),
            ];
        }

        if ($excluded > 0) {
            $paragraphs[] = W::count($excluded, 'medida da turma', 'medidas da turma').' '.($excluded === 1 ? 'não está disponível' : 'não estão disponíveis').' para documentos e não se '.($excluded === 1 ? 'inclui' : 'incluem').'.';
        }

        $tables = $rows === [] ? [] : [W::table('Medidas no intervalo', ['Medida', 'Âmbito', 'Estado', 'Vigência', 'Última revisão no intervalo', 'Apreciação registada', 'Decisão'], $rows)];

        return ComposedSection::of(implode("\n\n", $paragraphs), [ContentSource::Interventions], ['tables' => $tables]);
    }
}
