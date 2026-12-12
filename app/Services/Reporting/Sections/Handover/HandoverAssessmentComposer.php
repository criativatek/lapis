<?php

namespace App\Services\Reporting\Sections\Handover;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Models\InstrumentStatus;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;
use App\Services\Reporting\Sections\SectionComposer;

/**
 * «Avaliação»: o perfil em vigor, os elementos realizados no período de referência e os
 * que vêm depois, o estado da correção, as classificações por estado e os momentos de
 * avaliação consolidados.
 *
 * SEM NOTAS POR ALUNO. A síntese diz o que foi avaliado e em que ponto ficou; os
 * resultados leem-se na Pauta de Avaliação e no Quadro Síntese, que quem leciona a turma
 * já abre — e a secção di-lo.
 */
class HandoverAssessmentComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::HandoverAssessment;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        if (! $context->hasFacts() || ! $context->fact('assessment.available', false)) {
            return ComposedSection::empty();
        }

        $to = W::date($context->fact('interval.to'));
        $profile = $context->fact('assessment.profile');
        $done = (array) $context->fact('assessment.done', []);
        $upcoming = (array) $context->fact('assessment.upcoming', []);
        $moments = (array) $context->fact('assessment.moments', []);
        $proposed = (int) $context->fact('assessment.classifications.proposed', 0);
        $confirmed = (int) $context->fact('assessment.classifications.confirmed', 0);
        $published = (int) $context->fact('assessment.classifications.published', 0);

        $paragraphs = [];

        $paragraphs[] = is_array($profile) && trim((string) ($profile['name'] ?? '')) !== ''
            ? 'Perfil de avaliação em vigor: '.W::quote((string) $profile['name']).', versão '.(int) $profile['version'].'.'
            : 'A turma não tem perfil de avaliação atribuído.';

        if ($done === []) {
            $paragraphs[] = 'Não há elementos de avaliação com data no período de referência.';
        } else {
            $byState = [];

            foreach ($done as $instrument) {
                $byState[$instrument['status_label']] = ($byState[$instrument['status_label']] ?? 0) + 1;
            }

            $paragraphs[] = 'No período de referência '.(count($done) === 1 ? 'tem data 1 elemento de avaliação' : 'têm data '.count($done).' elementos de avaliação')
                .' ('.implode('; ', array_map(
                    fn (string $label, int $count): string => mb_strtolower($label).': '.$count,
                    array_keys($byState),
                    $byState,
                )).').';
        }

        $paragraphs[] = $upcoming === []
            ? "Não há elementos de avaliação marcados para depois de {$to}."
            : (count($upcoming) === 1 ? 'Está marcado 1 elemento de avaliação' : 'Estão marcados '.count($upcoming).' elementos de avaliação')." para depois de {$to}.";

        $paragraphs[] = $proposed + $confirmed + $published === 0
            ? 'Não há classificações registadas.'
            : 'Classificações: '.$proposed.' '.($proposed === 1 ? 'proposta' : 'propostas').' por confirmar, '
                .$confirmed.' '.($confirmed === 1 ? 'confirmada' : 'confirmadas').' por publicar e '
                .$published.' '.($published === 1 ? 'publicada' : 'publicadas').'.';

        $paragraphs[] = $moments === []
            ? 'Não há momentos de avaliação consolidados.'
            : (count($moments) === 1 ? 'Há 1 momento de avaliação consolidado' : 'Há '.count($moments).' momentos de avaliação consolidados').', na tabela «Momentos de avaliação consolidados».';

        $paragraphs[] = 'Este documento não lista resultados por aluno: consultam-se na Pauta de Avaliação e no Quadro Síntese da turma.';

        return ComposedSection::of(W::body($paragraphs), [ContentSource::Results, ContentSource::Classification], W::data([
            W::table('Elementos de avaliação no período de referência', ['Data', 'Elemento', 'Tipo', 'Estado', 'Correção'], array_map(
                fn (array $instrument): array => [
                    W::date($instrument['date']),
                    W::cell($instrument['title']).($instrument['counts'] ? '' : ' (não conta para a classificação)'),
                    W::cell($instrument['type']),
                    W::cell($instrument['status_label']),
                    self::correction($instrument),
                ],
                $done,
            )),
            W::table('Elementos de avaliação por realizar', ['Data', 'Elemento', 'Tipo', 'Estado'], array_map(
                fn (array $instrument): array => [
                    W::date($instrument['date']),
                    W::cell($instrument['title']).($instrument['counts'] ? '' : ' (não conta para a classificação)'),
                    W::cell($instrument['type']),
                    W::cell($instrument['status_label']),
                ],
                $upcoming,
            )),
            W::table('Momentos de avaliação consolidados', ['Data de referência', 'Momento', 'Tipo'], array_map(
                fn (array $moment): array => [W::date($moment['reference_date']), W::cell($moment['label']), W::cell($moment['kind_label'])],
                $moments,
            )),
        ]));
    }

    /**
     * O estado da correção de um elemento, só com o que o registo diz.
     *
     * @param  array<string, mixed>  $instrument
     */
    private static function correction(array $instrument): string
    {
        return match ($instrument['status']) {
            InstrumentStatus::Completed->value, InstrumentStatus::Published->value => 'Concluída',
            InstrumentStatus::InCorrection->value => $instrument['applicable'] === null
                ? 'Em curso'
                : $instrument['corrected'].' de '.$instrument['applicable'].' alunos corrigidos',
            InstrumentStatus::Prepared->value => 'Por iniciar',
            default => '—',
        };
    }
}
