<?php

namespace App\Services\Reporting\Sections;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\Narrative\Absence;
use App\Services\Reporting\ReportContext;

/**
 * «Assiduidade» para um relatório individual (§ do briefing de assiduidade).
 *
 * APRESENTA SÓ AS FALTAS (0.330.0): a frase e a tabela de {@see StudentAttendanceAbsences}.
 * As presenças e as aulas sem registo continuam em `rows` e `totals`, sem se mostrarem.
 * «Não registou faltas» (há registos) e «não existem registos» nunca se confundem.
 *
 * NÃO REESCREVÍVEL PELO ASSISTENTE DE ESCRITA (SectionCatalogue::NOT_REWRITABLE):
 * é uma contagem, não uma opinião.
 */
class StudentAttendanceComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::StudentAttendance;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $attendance = $context->fact('attendance');

        if (! is_array($attendance) || ($attendance['available'] ?? false) !== true) {
            return ComposedSection::of(Absence::noData('assiduidade', window: $context->annualWindow()), [ContentSource::Attendance]);
        }

        $totals = is_array($attendance['totals'] ?? null) ? $attendance['totals'] : [];

        if ((int) ($totals['recorded'] ?? 0) === 0 && (int) ($totals['not_recorded'] ?? 0) === 0) {
            return ComposedSection::of(StudentAttendanceAbsences::NO_RECORDS, [ContentSource::Attendance]);
        }

        $rows = is_array($attendance['rows'] ?? null) ? array_values($attendance['rows']) : [];

        return ComposedSection::of(
            StudentAttendanceAbsences::sentence($totals),
            [ContentSource::Attendance],
            // O formato neutro de SectionTables::composed(): o ecrã, o PDF e o Word
            // desenham as MESMAS linhas.
            StudentAttendanceAbsences::withTables($this->key()->value, ['rows' => $rows, 'totals' => $totals]),
        );
    }
}
