<?php

namespace App\Services\Reporting\Sections\Handover;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;
use App\Services\Reporting\Sections\SectionComposer;

/**
 * «Medidas e estratégias em curso»: as designações das medidas planeadas ou em curso e
 * quantos alunos cada uma alcança, com as adaptações à avaliação. A lista por aluno só
 * existe quando o autor a pediu (os nomes nem chegam aos factos sem a opção).
 *
 * SÓ DESIGNAÇÕES DO CATÁLOGO, como no Mapa de Medidas: nunca o motivo, o objetivo, a
 * descrição nem a estratégia em texto livre.
 */
class HandoverMeasuresComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::HandoverMeasures;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        if (! $context->hasFacts() || ! $context->fact('measures.available', false)) {
            return ComposedSection::empty();
        }

        $today = W::date($context->fact('today'));
        $designations = (array) $context->fact('measures.designations', []);
        $withMeasures = (int) $context->fact('measures.students_with_measures', 0);
        $students = (array) $context->fact('measures.students', []);
        $adaptationCount = (int) $context->fact('measures.adaptations.count', 0);
        $adaptationsClassWide = (array) $context->fact('measures.adaptations.class_wide', []);
        $adaptationsByDesignation = (array) $context->fact('measures.adaptations.by_designation', []);
        $adaptationStudents = (array) $context->fact('measures.adaptations.students', []);
        $classWide = count(array_filter($designations, fn (array $designation): bool => (bool) $designation['class_wide']));

        $paragraphs = [];

        $paragraphs[] = $designations === []
            ? "A {$today} não há medidas planeadas ou em curso, disponíveis para relatórios, registadas para esta turma."
            : "A {$today}, ".($withMeasures === 1 ? '1 aluno ativo tem' : "{$withMeasures} alunos ativos têm").' medidas planeadas ou em curso'
                .($classWide > 0 ? ' e '.($classWide === 1 ? 'há 1 medida' : "há {$classWide} medidas").' para toda a turma' : '')
                .'. A tabela «Medidas planeadas ou em curso» indica cada designação e quantos alunos alcança.';

        $paragraphs[] = $adaptationCount === 0 && $adaptationsClassWide === []
            ? 'Não há adaptações à avaliação abertas.'
            : 'Adaptações à avaliação abertas: '.W::students($adaptationCount).' com adaptações'
                .($adaptationsClassWide === [] ? '' : '; para toda a turma: '.implode(', ', $adaptationsClassWide)).'.';

        $paragraphs[] = 'Só entram as medidas da turma marcadas como disponíveis para relatórios, pela designação com que foram registadas. O pormenor de cada uma consulta-se em Estratégias e Medidas.';

        return ComposedSection::of(W::body($paragraphs), [ContentSource::Interventions], W::data([
            W::table('Medidas planeadas ou em curso', ['Medida', 'Estado', 'Alcance'], array_map(
                fn (array $designation): array => [
                    W::cell($designation['label']),
                    W::cell($designation['state']),
                    implode(' e ', array_filter([
                        $designation['class_wide'] ? 'Toda a turma' : null,
                        (int) $designation['students'] > 0 ? W::students((int) $designation['students']) : null,
                    ])),
                ],
                $designations,
            )),
            W::table('Adaptações à avaliação', ['Adaptação', 'Alunos'], array_map(
                fn (array $adaptation): array => [W::cell($adaptation['label']), (string) (int) $adaptation['students']],
                $adaptationsByDesignation,
            )),
            W::table('Medidas por aluno', ['N.º', 'Aluno', 'Medidas'], array_map(
                fn (array $student): array => [W::cell($student['number'] === null ? null : (string) $student['number']), W::cell($student['name']), implode('; ', (array) $student['measures'])],
                $students,
            )),
            W::table('Adaptações à avaliação por aluno', ['N.º', 'Aluno', 'Adaptações'], array_map(
                fn (array $student): array => [W::cell($student['number'] === null ? null : (string) $student['number']), W::cell($student['name']), implode('; ', (array) $student['adaptations'])],
                $adaptationStudents,
            )),
        ]));
    }
}
