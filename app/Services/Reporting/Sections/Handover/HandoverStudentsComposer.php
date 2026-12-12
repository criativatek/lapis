<?php

namespace App\Services\Reporting\Sections\Handover;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;
use App\Services\Reporting\Sections\SectionComposer;

/**
 * «Alunos a acompanhar»: os alertas dos registos que ainda estão por tratar — o que a
 * aplicação já assinala, e mais nada. Não é uma apreciação dos alunos: é a lista do que
 * alguém ficou de ver. Sem a opção de nomear alunos, só as contagens por categoria.
 */
class HandoverStudentsComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::HandoverStudents;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        if (! $context->hasFacts() || ! $context->fact('attention.available', false)) {
            return ComposedSection::empty();
        }

        $today = W::date($context->fact('today'));
        $alerts = (int) $context->fact('attention.alerts', 0);
        $byCategory = (array) $context->fact('attention.by_category', []);
        $rows = (array) $context->fact('attention.rows', []);
        $names = (bool) $context->fact('names_students', false);

        if ($alerts === 0) {
            return ComposedSection::of("A {$today} não há alertas dos registos por tratar nesta turma.", [ContentSource::Records]);
        }

        $paragraphs = [
            "A {$today} ".($alerts === 1 ? 'há 1 alerta dos registos por tratar' : "há {$alerts} alertas dos registos por tratar")
            .' ('.implode('; ', array_map(
                fn (array $category): string => $category['label'].': '.(int) $category['alerts'],
                $byCategory,
            )).'). Um alerta nasce de três ou mais ocorrências da mesma categoria num período.',
            $names
                ? 'Os alunos estão na tabela «Alertas por tratar».'
                : 'Este documento não identifica os alunos: consultam-se nos Registos da turma.',
        ];

        return ComposedSection::of(W::body($paragraphs), [ContentSource::Records], W::data([
            W::table('Alertas por categoria', ['Categoria', 'Alertas por tratar'], array_map(
                fn (array $category): array => [W::cell($category['label']), (string) (int) $category['alerts']],
                $byCategory,
            )),
            W::table('Alertas por tratar', ['N.º', 'Aluno', 'Categoria', 'Ocorrências', 'Período'], array_map(
                fn (array $row): array => [
                    W::cell($row['number'] === null ? null : (string) $row['number']),
                    W::cell($row['name']),
                    W::cell($row['category']),
                    (string) (int) $row['occurrences'],
                    W::cell($row['period']),
                ],
                $rows,
            )),
        ]));
    }
}
