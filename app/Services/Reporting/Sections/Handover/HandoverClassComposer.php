<?php

namespace App\Services\Reporting\Sections\Handover;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;
use App\Services\Reporting\Sections\SectionComposer;

/**
 * «Situação da turma»: quantos alunos tem hoje, quem entrou e saiu no período de
 * referência, e a caracterização da turma se alguém a escreveu. Sem ela, di-lo.
 */
class HandoverClassComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::HandoverClass;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        if (! $context->hasFacts()) {
            return ComposedSection::empty();
        }

        $today = W::date($context->fact('today'));
        $active = (int) $context->fact('roster.active', 0);
        $entered = (int) $context->fact('roster.entered', 0);
        $left = (int) $context->fact('roster.left', 0);
        $undated = (int) $context->fact('roster.left_without_date', 0);
        $summary = $context->fact('characterisation.summary');

        $movement = $entered === 0 && $left === 0
            ? 'No período de referência não há entradas depois do início nem saídas registadas.'
            : 'No período de referência '.($entered === 1 ? 'entrou' : 'entraram').' '.W::students($entered).' depois do início e '
                .($left === 1 ? 'saiu' : 'saíram').' '.W::students($left).'.';

        $paragraphs = [
            "A {$today}, a turma tem ".W::count($active, 'aluno ativo', 'alunos ativos').'. '.$movement
            .($undated > 0 ? ' '.($undated === 1 ? 'Há 1 saída' : "Há {$undated} saídas").' sem data registada.' : ''),
            is_string($summary) && $summary !== ''
                ? W::sentence('Caracterização da turma registada: '.W::quote($summary))
                : 'Não há caracterização da turma registada.',
        ];

        $rows = [
            ['Alunos ativos', (string) $active],
            ['Entradas depois do início, no período', (string) $entered],
            ['Saídas no período', (string) $left],
        ];

        if ($undated > 0) {
            $rows[] = ['Saídas sem data registada', (string) $undated];
        }

        return ComposedSection::of(W::body($paragraphs), [ContentSource::Records], W::data([
            W::table(null, ['Indicador', 'Alunos'], $rows),
        ]));
    }
}
