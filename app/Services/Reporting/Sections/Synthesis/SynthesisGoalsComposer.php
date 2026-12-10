<?php

namespace App\Services\Reporting\Sections\Synthesis;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\SectionComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisWriting as W;

/**
 * «Objetivos e evolução observada»: por objetivo, as sessões do intervalo em que foi
 * trabalhado, as observações registadas (a primeira e a última LADO A LADO, com os
 * valores e níveis tal como ficaram) e as revisões. NUNCA SE CHAMA PROGRESSO a uma
 * diferença entre duas observações: o documento mostra-as; se houve evolução, di-lo o
 * profissional, por palavras suas, no texto que edita.
 */
class SynthesisGoalsComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::SynthesisGoals;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $goals = (array) $context->fact('goals', []);

        if (! $context->hasFacts() || $goals === []) {
            return ComposedSection::empty();
        }

        $paragraphs = [];
        $summary = [];
        $tables = [];

        foreach ($goals as $goal) {
            $name = $this->name($goal);
            $observations = (array) ($goal['observations'] ?? []);
            $reviews = (array) ($goal['reviews'] ?? []);
            $worked = (int) ($goal['sessions_worked'] ?? 0);

            $header = $name.' — '.implode('; ', array_filter([
                $goal['area_label'] ?? null,
                $goal['status_label'] ?? null,
                'desde '.W::date($goal['starts_on'] ?? null),
                ($goal['due_on'] ?? null) === null ? null : 'prazo '.W::date($goal['due_on']),
                ($goal['author'] ?? '') === '' ? null : 'registado por '.$goal['author'],
            ])).'.';

            $sentences = [$header];

            if ($worked > 0) {
                $sentences[] = 'Trabalhado em '.W::sessions($worked).' do intervalo.';
            }

            if (! ($goal['full'] ?? false)) {
                $sentences[] = 'Objetivo de um acompanhamento terminado, de outro profissional: as observações e as revisões não se incluem.';
            } elseif ($observations === []) {
                $sentences[] = 'Sem observações registadas no intervalo.';
            } elseif (count($observations) === 1) {
                $sentences[] = W::sentence('Uma observação registada, a '.W::date($observations[0]['date'] ?? null).': '.$this->values($observations[0]));
            } else {
                $first = $observations[0];
                $last = $observations[count($observations) - 1];
                $sentences[] = W::sentence(count($observations).' observações registadas. Primeira, a '.W::date($first['date'] ?? null).': '.$this->values($first))
                    .' '.W::sentence('Última, a '.W::date($last['date'] ?? null).': '.$this->values($last));
            }

            if (($goal['full'] ?? false) && $reviews !== []) {
                $sentences[] = 'Revisões no intervalo: '.implode('; ', array_map(
                    fn (array $review): string => W::date($review['date'] ?? null).' — '.$review['decision_label']
                        .(($review['grounds'] ?? null) === null ? '' : ' (fundamento: '.W::quote((string) $review['grounds']).')'),
                    $reviews,
                )).'.';
            }

            $paragraphs[] = implode(' ', $sentences);
            $summary[] = [
                $name,
                W::cell($goal['area_label'] ?? null),
                W::cell($goal['status_label'] ?? null),
                (string) $worked,
                ($goal['full'] ?? false) ? (string) count($observations) : '—',
            ];

            if ($observations !== []) {
                $tables[] = W::table('Observações registadas — '.$name, ['Data', 'Valor', 'Escala', 'Autonomia', 'Desempenho', 'Nota'], array_map(
                    fn (array $observation): array => [
                        W::date($observation['date'] ?? null),
                        W::cell($observation['value_label'] ?? null),
                        W::cell($observation['scale_label'] ?? null),
                        W::cell($observation['autonomy_label'] ?? null),
                        W::cell($observation['performance_label'] ?? null),
                        W::cell($observation['note'] ?? null),
                    ],
                    $observations,
                ));
            }
        }

        array_unshift($tables, W::table('Objetivos', ['Objetivo', 'Área', 'Estado', 'Sessões trabalhadas', 'Observações'], $summary));

        return ComposedSection::of(implode("\n\n", $paragraphs), [ContentSource::Accompaniment], ['tables' => $tables]);
    }

    /**
     * @param  array<string, mixed>  $goal
     */
    private function name(array $goal): string
    {
        $description = trim((string) ($goal['description'] ?? ''));

        if ($description !== '') {
            return W::quote($description);
        }

        return 'Objetivo'.(($goal['area_label'] ?? null) === null ? '' : ' de '.$goal['area_label']).' (descrição não partilhada)';
    }

    /**
     * Os valores TAL COMO FORAM REGISTADOS, cada um com o nome do seu campo.
     *
     * @param  array<string, mixed>  $observation
     */
    private function values(array $observation): string
    {
        $parts = array_values(array_filter([
            ($observation['value_label'] ?? null) === null ? null : 'valor '.$observation['value_label'],
            ($observation['scale_label'] ?? null) === null ? null : 'escala '.W::quote((string) $observation['scale_label']),
            ($observation['autonomy_label'] ?? null) === null ? null : 'autonomia '.W::quote((string) $observation['autonomy_label']),
            ($observation['performance_label'] ?? null) === null ? null : 'desempenho '.W::quote((string) $observation['performance_label']),
            ($observation['note'] ?? null) === null ? null : 'nota '.W::quote((string) $observation['note']),
        ]));

        return $parts === [] ? 'sem valores registados' : implode(', ', $parts);
    }
}
