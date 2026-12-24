<?php

namespace App\Services\Reporting\Sections\YearEnd;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\Handover\HandoverWriting as W;
use App\Services\Reporting\Sections\SectionComposer;

/**
 * «Avaliação contínua do ano por aluno» — nomeia os alunos, por isso só com a opção ligada.
 *
 * Sem a opção, só a frase e nenhuma tabela: o que não está nos dados não se imprime (§28).
 */
class YearEndStudentsComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::YearEndStudents;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $yearEnd = $context->fact('year_end');

        if (! is_array($yearEnd)) {
            return ComposedSection::empty();
        }

        if (! ($yearEnd['available'] ?? false)) {
            $sentence = YearEndWriting::unavailable($yearEnd['reason'] ?? null);

            return $sentence === null ? ComposedSection::empty() : ComposedSection::of($sentence, [ContentSource::Classification]);
        }

        if (! $context->namesStudents()) {
            return ComposedSection::of(
                'A identificação individual não foi incluída neste relatório.',
                [ContentSource::Classification],
                ['identified' => false],
            );
        }

        $students = (array) $yearEnd['students'];
        $gaps = (array) $yearEnd['gaps'];
        $domains = array_map(fn (array $domain): string => (string) $domain['name'], (array) $yearEnd['provenance']['domains']);
        $original = is_array($yearEnd['original'] ?? null) ? $yearEnd['original'] : null;
        $scaleKind = $yearEnd['provenance']['scale_kind'] ?? null;

        $rectified = [];
        foreach ((array) ($original['differences'] ?? []) as $difference) {
            $rectified[(int) $difference['enrollment_id']] = true;
        }

        $unitGaps = [];
        foreach ((array) $gaps['students_unit_gaps'] as $gap) {
            $unitGaps[(int) $gap['enrollment_id']] = $gap;
        }

        // QUEM TEVE DECISÃO DEPOIS DO ENCERRAMENTO, marcado na própria coluna da classificação: o valor
        // congelado fica intacto e o leitor encontra logo a linha no quadro das alterações posteriores.
        $laterByStudent = [];
        foreach ((array) ($yearEnd['later_changes'] ?? []) as $change) {
            $laterByStudent[(int) $change['enrollment_id']] = true;
        }

        $byStudent = [];
        $anyNote = false;
        $byDomain = [];

        foreach ($students as $student) {
            $enrollmentId = (int) $student['enrollment_id'];
            $number = W::cell($student['class_number'] === null ? null : (string) $student['class_number']);
            $name = W::cell((string) $student['name']);

            // «Por confirmar» já está na coluna da decisão: as notas só dizem o que mais há a saber.
            $without = (array) ($unitGaps[$enrollmentId]['without_result'] ?? []);
            $notCounted = (array) ($unitGaps[$enrollmentId]['not_counted'] ?? []);
            $notes = array_values(array_filter([
                isset($rectified[$enrollmentId]) ? 'retificado' : null,
                $without === [] ? null : 'sem resultado no '.implode(', ', $without),
                $notCounted === [] ? null : 'não contou: '.implode(', ', $notCounted),
            ]));
            $anyNote = $anyNote || $notes !== [];

            $byStudent[] = [
                $number,
                $name,
                YearEndWriting::percentage($student['value'] ?? null),
                YearEndWriting::proposal($student, $scaleKind),
                YearEndWriting::decision($student, $scaleKind, alwaysToConfirm: true).(isset($laterByStudent[$enrollmentId]) ? ' '.YearEndWriting::LATER_MARK : ''),
                $notes === [] ? '' : implode('; ', $notes),
            ];

            $cells = [];
            foreach ($domains as $domain) {
                $reading = collect((array) ($student['domains'] ?? []))->firstWhere('name', $domain);
                $cells[] = is_array($reading) ? YearEndWriting::percentage($reading['value'] ?? null) : '—';
            }

            $byDomain[] = [$number, $name, ...$cells];
        }

        // Sem nenhuma nota, a coluna das notas seria uma coluna de travessões: não se imprime.
        $studentHeaders = ['N.º', 'Nome', 'Avaliação contínua', 'Proposta', 'Classificação no encerramento'];
        if ($anyNote) {
            $studentHeaders[] = 'Notas';
            $byStudent = array_map(fn (array $row): array => [...array_slice($row, 0, 5), $row[5] === '' ? '—' : $row[5]], $byStudent);
        } else {
            $byStudent = array_map(fn (array $row): array => array_slice($row, 0, 5), $byStudent);
        }

        $withoutReading = array_map(fn (array $row): array => [
            W::cell($row['class_number'] === null ? null : (string) $row['class_number']),
            W::cell($row['name']),
        ], (array) $gaps['students_without_reading']);

        $paragraphs = [YearEndWriting::provenance((array) $yearEnd['provenance'])];

        if ($original !== null) {
            $paragraphs[] = YearEndWriting::classRectification($original);
        }

        $laterChanges = array_values((array) ($yearEnd['later_changes'] ?? []));
        $laterSentence = YearEndWriting::classLaterChanges($laterChanges, $context->generatedOn);
        if ($laterSentence !== null) {
            $paragraphs[] = $laterSentence.' Na coluna «Classificação no encerramento», '.YearEndWriting::LATER_MARK
                .' assinala os alunos com decisão posterior, descrita no quadro «Alterações posteriores ao encerramento».';
        }

        if ($withoutReading !== []) {
            $paragraphs[] = W::count(count($withoutReading), 'aluno ficou', 'alunos ficaram').' sem avaliação contínua registada no encerramento.';
        }

        $changes = [];
        foreach ((array) ($original['differences'] ?? []) as $difference) {
            foreach ((array) $difference['changes'] as $change) {
                $changes[] = [
                    W::cell($difference['class_number'] === null ? null : (string) $difference['class_number']),
                    W::cell((string) $difference['name']),
                    YearEndWriting::fieldLabel((string) $change['field']),
                    YearEndWriting::changeValue((string) $change['field'], $change['original'], $scaleKind),
                    YearEndWriting::changeValue((string) $change['field'], $change['current'], $scaleKind),
                ];
            }
        }

        $later = array_map(fn (array $change): array => [
            W::cell($change['class_number'] === null ? null : (string) $change['class_number']),
            W::cell((string) $change['name']),
            YearEndWriting::laterChangeLabel(YearEndWriting::laterNature($change)),
            W::date($change['date'] ?? null),
            YearEndWriting::laterAtClosing($change, $scaleKind),
            YearEndWriting::decisionValue((array) $change['current'], $scaleKind) ?? YearEndWriting::UNAVAILABLE,
        ], $laterChanges);

        return ComposedSection::of(W::body($paragraphs), [ContentSource::Classification], W::data([
            W::table('Por aluno', $studentHeaders, $byStudent),
            // O QUE MUDOU fica logo a seguir ao quadro dos alunos; o detalhe por domínio, por último.
            W::table('Alterações posteriores ao encerramento', ['N.º', 'Nome', 'Alteração', 'Data', 'No encerramento', 'Atual'], $later),
            W::table('Alterações face à versão original', ['N.º', 'Nome', 'Campo', 'Versão original', 'Esta versão'], $changes),
            W::table('Sem avaliação contínua registada', ['N.º', 'Nome'], $withoutReading),
            W::table('Por domínio', ['N.º', 'Nome', ...array_values(array_map(W::cell(...), $domains))], $domains === [] ? [] : $byDomain),
        ]));
    }
}
