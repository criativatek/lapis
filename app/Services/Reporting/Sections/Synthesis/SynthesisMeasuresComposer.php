<?php

namespace App\Services\Reporting\Sections\Synthesis;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\SectionComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisWriting as W;

/**
 * «Medidas, implementação e decisões»: as medidas ancoradas no aluno e as da turma que
 * lhe chegam, com a vigência, o estado e as revisões do intervalo — implementação,
 * apreciação (na linguagem de observação em que foi registada), adequação, decisão e o
 * seu fundamento — TAL COMO REGISTADAS. Sem apreciação registada diz-se «Não avaliada»;
 * nunca se deduz eficácia de nada, muito menos do número de sessões (D11).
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
            $name = W::cell($measure['designation'] ?? null);
            $adaptation = $measure['adaptation'] ?? null;
            $title = $name === '—' && $adaptation !== null ? 'Adaptação ao processo de avaliação: '.$adaptation : $name.($adaptation === null ? '' : ' — adaptação ao processo de avaliação: '.$adaptation);

            $scope = ($measure['anchor'] ?? null) === 'class'
                ? 'medida da turma '.W::cell($measure['class_label'] ?? null)
                : 'ligada ao aluno no acompanhamento'.(($measure['history'] ?? false) ? ', de um acompanhamento terminado' : '');

            $validity = 'desde '.W::date($measure['started_on'] ?? null)
                .(($measure['expected_end_on'] ?? null) === null ? '' : ', vigência até '.W::date($measure['expected_end_on']))
                .(($measure['concluded_on'] ?? null) === null ? '' : ', concluída a '.W::date($measure['concluded_on']));

            $sentences = [$title.' ('.$scope.'; '.W::cell($measure['status_label'] ?? null).'; '.$validity.').'];
            $reviews = (array) ($measure['reviews'] ?? []);

            if (! ($measure['detail'] ?? false)) {
                $sentences[] = 'Medida ativa da turma: o pormenor e as revisões são de quem leciona a turma e não se incluem.';
            } elseif ($reviews === []) {
                $sentences[] = 'Sem revisão registada no intervalo; apreciação: '.self::NOT_ASSESSED.'.';
            } else {
                foreach ($reviews as $review) {
                    $sentences[] = W::sentence('Revisão de '.W::date($review['date'] ?? null).': '.implode('; ', [
                        'implementação — '.($review['implementation_label'] ?? 'não registada'),
                        'apreciação — '.($review['effectiveness_label'] ?? self::NOT_ASSESSED),
                        'adequação — '.($review['adequacy_label'] ?? 'não registada'),
                        'decisão — '.($review['decision_label'] ?? 'não registada'),
                    ]).(($review['notes'] ?? null) === null ? '' : '; fundamento: '.W::quote((string) $review['notes'])));
                }
            }

            // A concretização da adaptação curricular, TAL COMO ESCRITA.
            foreach (['changes' => 'O que se adapta', 'expectations' => 'O que se espera do aluno', 'assessment' => 'Como se avalia'] as $element => $label) {
                if (($measure['curricular_adaptation'][$element] ?? null) !== null) {
                    $sentences[] = W::sentence($label.': '.W::quote((string) $measure['curricular_adaptation'][$element]));
                }
            }

            if (($measure['strategy'] ?? null) !== null) {
                $sentences[] = W::sentence('Estratégia registada: '.W::quote((string) $measure['strategy']));
            }

            $paragraphs[] = implode(' ', $sentences);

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
