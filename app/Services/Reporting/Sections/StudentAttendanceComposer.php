<?php

namespace App\Services\Reporting\Sections;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Models\Lesson;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\Narrative\Absence;
use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\ReportContext;

/**
 * «Assiduidade» para um relatório individual (§ do briefing de assiduidade).
 *
 * A MESMA DISTINÇÃO DE TRÊS ESTADOS que a página Evolução do Aluno já mostra:
 * presente, falta e «assiduidade não registada» — nunca dois estados, porque
 * fundir «não registada» em qualquer um dos outros inventaria uma observação
 * que ninguém fez (§ regra central de assiduidade).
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
            return ComposedSection::of(Absence::noData('assiduidade'), [ContentSource::Attendance]);
        }

        $totals = is_array($attendance['totals'] ?? null) ? $attendance['totals'] : [];
        $recorded = (int) ($totals['recorded'] ?? 0);
        $present = (int) ($totals['present'] ?? 0);
        $absent = (int) ($totals['absent'] ?? 0);
        $notRecorded = (int) ($totals['not_recorded'] ?? 0);

        if ($recorded === 0 && $notRecorded === 0) {
            return ComposedSection::of(Absence::noAttendance(), [ContentSource::Attendance]);
        }

        $rows = is_array($attendance['rows'] ?? null) ? array_values($attendance['rows']) : [];

        // SEM AULAS CONSOLIDADAS ≠ SEM FALTAS: «Sem registos de assiduidade.» diz que
        // ninguém registou (há aulas lecionadas, nenhuma com assiduidade), «Sem faltas
        // registadas.» diz que se registou e ninguém faltou. Nunca a mesma frase.
        $mainSentence = $recorded === 0
            ? 'Sem registos de assiduidade.'
            : Phrase::sentence(
                'Registaram-se',
                Phrase::count($present, 'presença', 'presenças', 'nenhuma', true),
                'e',
                Phrase::count($absent, 'falta', 'faltas', 'nenhuma', true),
                'em',
                (string) $recorded,
                $recorded === 1 ? 'aula com assiduidade consolidada' : 'aulas com assiduidade consolidada',
                $context->whenClause(),
            );

        $noAbsencesSentence = $recorded > 0 && $absent === 0 ? 'Sem faltas registadas.' : null;

        $pendingSentence = $notRecorded === 0
            ? null
            : Phrase::sentence(
                (string) $notRecorded,
                $notRecorded === 1 ? 'aula lecionada não tem' : 'aulas lecionadas não têm',
                'assiduidade registada.',
            );

        $data = ['rows' => $rows, 'totals' => $totals];
        $absenceTable = $this->absenceTable($rows);

        if ($absenceTable !== null) {
            // O formato neutro de SectionTables::composed(): o ecrã, o PDF e o Word
            // desenham as MESMAS linhas, e só as faltas — as presenças e as aulas sem
            // registo entram apenas nas contagens da síntese.
            $data['tables'] = [$absenceTable];
        }

        return ComposedSection::of(
            Phrase::paragraph([$mainSentence, $noAbsencesSentence, $pendingSentence]),
            [ContentSource::Attendance],
            $data,
        );
    }

    /**
     * Só as faltas, agrupadas por data (do mais recente para o mais antigo, como o
     * cartão de Evolução do Aluno). Cada falta conta uma vez: três faltas no mesmo
     * dia são «3 faltas» nessa data, nunca uma.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{caption: string, headers: list<string>, rows: list<list<string>>}|null
     */
    private function absenceTable(array $rows): ?array
    {
        /** @var array<string, array<string, array{label: string, numbers: list<int>, count: int}>> $byDate */
        $byDate = [];

        foreach ($rows as $row) {
            if (($row['status'] ?? null) !== 'absent') {
                continue;
            }

            $date = (string) ($row['date'] ?? '');
            $label = trim((string) ($row['subject'] ?? '—')).' ('.trim((string) ($row['context_label'] ?? '—')).')';
            $number = is_numeric($row['lesson_number'] ?? null) ? (int) $row['lesson_number'] : null;
            $end = is_numeric($row['lesson_number_end'] ?? null) ? (int) $row['lesson_number_end'] : null;

            $byDate[$date][$label] ??= ['label' => $label, 'numbers' => [], 'count' => 0];
            $byDate[$date][$label]['count']++;

            $formatted = Lesson::formatLessonNumber($number, $end);

            if ($formatted !== null) {
                $byDate[$date][$label]['numbers'][] = $formatted;
            }
        }

        if ($byDate === []) {
            return null;
        }

        krsort($byDate);

        $tableRows = [];

        foreach ($byDate as $date => $groups) {
            $total = array_sum(array_column($groups, 'count'));

            $tableRows[] = [
                $this->readableDate($date),
                (string) $total,
                implode('; ', array_map(fn (array $group): string => $this->occurrence($group), array_values($groups))),
            ];
        }

        return [
            'caption' => 'Faltas por data',
            'headers' => ['Data', 'Faltas', 'Disciplina e aula'],
            'rows' => $tableRows,
        ];
    }

    /**
     * «Matemática (7.º A): aulas 14 e 15» / «Físico-Química (7.º A): aula 8».
     *
     * @param  array{label: string, numbers: list<string>, count: int}  $group
     */
    private function occurrence(array $group): string
    {
        $numbers = $group['numbers'];

        if ($numbers === []) {
            return $group['count'] > 1 ? $group['label'].': '.$group['count'].' aulas' : $group['label'];
        }

        return $group['label'].': '.(count($numbers) === 1 && ! str_contains($numbers[0], '–') ? 'aula ' : 'aulas ')
            .Phrase::items($numbers);
    }

    private function readableDate(string $date): string
    {
        $parts = explode('-', $date);

        return count($parts) === 3 ? $parts[2].'/'.$parts[1].'/'.$parts[0] : $date;
    }
}
