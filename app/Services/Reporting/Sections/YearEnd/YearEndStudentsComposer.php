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

        $unconfirmed = [];
        foreach ((array) $gaps['decisions_unconfirmed'] as $gap) {
            $unconfirmed[(int) $gap['enrollment_id']] = true;
        }

        $byStudent = [];
        $byDomain = [];

        foreach ($students as $student) {
            $enrollmentId = (int) $student['enrollment_id'];
            $number = W::cell($student['class_number'] === null ? null : (string) $student['class_number']);
            $name = W::cell((string) $student['name']);

            $notes = array_values(array_filter([
                isset($unconfirmed[$enrollmentId]) ? 'por confirmar' : null,
                isset($rectified[$enrollmentId]) ? 'retificado' : null,
                ($unitGaps[$enrollmentId]['without_result'] ?? []) !== [] ? 'unidade sem resultado' : null,
                ($unitGaps[$enrollmentId]['not_counted'] ?? []) !== [] ? 'unidade não contou' : null,
            ]));

            $byStudent[] = [
                $number,
                $name,
                YearEndWriting::percentage($student['value'] ?? null),
                YearEndWriting::proposal($student, $scaleKind),
                YearEndWriting::decision($student, $scaleKind),
                $notes === [] ? '—' : implode('; ', $notes),
            ];

            $cells = [];
            foreach ($domains as $domain) {
                $reading = collect((array) ($student['domains'] ?? []))->firstWhere('name', $domain);
                $cells[] = is_array($reading) ? YearEndWriting::percentage($reading['value'] ?? null) : '—';
            }

            $byDomain[] = [$number, $name, ...$cells];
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
            $paragraphs[] = $laterSentence;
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
            YearEndWriting::laterChangeLabel($change['kind'] ?? null),
            W::date($change['date'] ?? null),
            YearEndWriting::decisionValue((array) $change['current'], $scaleKind) ?? YearEndWriting::UNAVAILABLE,
        ], $laterChanges);

        return ComposedSection::of(W::body($paragraphs), [ContentSource::Classification], W::data([
            W::table('Por aluno', ['N.º', 'Nome', 'Avaliação contínua (%)', 'Proposta', 'Decisão do professor', 'Notas'], $byStudent),
            W::table('Por domínio', ['N.º', 'Nome', ...array_values(array_map(W::cell(...), $domains))], $domains === [] ? [] : $byDomain),
            W::table('Alterações face à versão original', ['N.º', 'Nome', 'Campo', 'Versão original', 'Esta versão'], $changes),
            W::table('Alterações posteriores ao encerramento', ['N.º', 'Nome', 'Alteração', 'Data', 'Classificação atual'], $later),
            W::table('Sem avaliação contínua registada', ['N.º', 'Nome'], $withoutReading),
        ]));
    }
}
