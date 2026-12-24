<?php

namespace App\Services\Reporting\Export;

use App\Domain\Reporting\SectionKey;
use App\Models\Lesson;
use App\Services\Reporting\Narrative\Grade;
use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\Sections\StudentAttendanceAbsences;

/**
 * A section's structured payload, turned into tables a renderer can lay out.
 *
 * THE PHP TWIN OF ReportSectionData.vue, and deliberately so: the preview on
 * screen and the exported document must show the same table for the same
 * section, or the preview stops being a preview (§51). Both read the same
 * `data` payload and neither computes anything — the figures were decided by
 * the composer, which got them from the source, which got them from the read
 * model.
 *
 * NOT EVERY SECTION HAS A TABLE. A paragraph followed by a table restating the
 * same three numbers is padding, so only genuinely tabular content gets one.
 *
 * WHAT IS ABSENT FROM THE DATA STAYS ABSENT FROM THE TABLE. The chronology's
 * student column exists only when the teacher authorised identification, and
 * then the names are already in the payload — this never reaches for a name
 * that the source declined to put there (§28).
 */
class SectionTables
{
    /**
     * @return list<array{caption: string|null, headers: list<string>, rows: list<list<string>>, numeric?: list<int>}>
     */
    public static function for(string $key, mixed $data): array
    {
        $data = StudentAttendanceAbsences::storedTables($key, $data);

        if (! is_array($data)) {
            return [];
        }

        return match (SectionKey::tryFrom($key)) {
            SectionKey::ClassDistribution => self::distribution($data),
            SectionKey::DomainResults => self::domains($data),
            SectionKey::ClassRecords, SectionKey::StudentRecords, SectionKey::RecordsDistribution => self::records($data),
            SectionKey::RecordsTimeline => self::timeline($data),
            SectionKey::ClassAttendance => self::classAttendance($data),
            SectionKey::ClassLessons => self::classLessons($data),
            // A síntese de avaliação (E13) compõe as suas tabelas no formato neutro: o
            // ecrã, o PDF e o Word leem as mesmas linhas.
            SectionKey::SynthesisScope, SectionKey::SynthesisInterventions, SectionKey::SynthesisActivities,
            SectionKey::SynthesisGoals, SectionKey::SynthesisMeasures, SectionKey::SynthesisObservations,
            SectionKey::SynthesisNextSteps => self::composed($data),
            // A assiduidade individual (só as faltas, por data) também vem composta.
            SectionKey::StudentAttendance => self::composed($data),
            // A passagem de testemunho (E15-6) usa o mesmo formato neutro.
            SectionKey::HandoverScope, SectionKey::HandoverClass, SectionKey::HandoverWork,
            SectionKey::HandoverAssessment, SectionKey::HandoverMeasures, SectionKey::HandoverStudents,
            SectionKey::HandoverPending => self::composed($data),
            SectionKey::YearEndContinuous, SectionKey::YearEndStudents, SectionKey::StudentYearEnd => self::composed($data),

            default => [],
        };
    }

    /**
     * As colunas que se alinham à direita no PDF: as que só têm números,
     * percentagens, frações ou «—». A primeira coluna identifica a linha e as
     * tabelas de duas colunas ficam à esquerda, como sempre ficaram.
     *
     * @param  array{headers: list<string>, rows: list<list<string>>, numeric?: list<int>}  $table
     * @return list<int>
     */
    public static function numericColumns(array $table): array
    {
        if (isset($table['numeric'])) {
            return $table['numeric'];
        }

        $numeric = [];

        for ($index = 1; count($table['headers']) > 2 && $index < count($table['headers']); $index++) {
            $cells = array_column($table['rows'], $index);
            $digits = preg_grep('/^\d+(?:[.,]\d+)?(?:\s*%|\s*[\/–]\s*\d+)?$/u', $cells) ?: [];
            $dashes = array_keys($cells, '—', true);

            if ($digits !== [] && count($digits) + count($dashes) === count($cells)) {
                $numeric[] = $index;
            }
        }

        return $numeric;
    }

    /**
     * Tabelas já compostas pelo composer (`data.tables`), só validadas na forma.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{caption: string|null, headers: list<string>, rows: list<list<string>>, numeric?: list<int>}>
     */
    protected static function composed(array $data): array
    {
        $tables = [];

        foreach (self::listOf($data, 'tables') as $table) {
            $headers = array_values(array_map('strval', is_array($table['headers'] ?? null) ? $table['headers'] : []));
            $rows = [];

            foreach (is_array($table['rows'] ?? null) ? $table['rows'] : [] as $row) {
                if (is_array($row)) {
                    $rows[] = array_values(array_map(fn (mixed $cell): string => is_scalar($cell) ? (string) $cell : '', $row));
                }
            }

            if ($headers === [] || $rows === []) {
                continue;
            }

            $composed = [
                'caption' => is_string($table['caption'] ?? null) ? $table['caption'] : null,
                'headers' => $headers,
                'rows' => $rows,
            ];

            // Colunas numéricas indicadas por quem compôs a tabela (alinham à direita).
            if (is_array($table['numeric'] ?? null)) {
                $composed['numeric'] = array_values(array_map('intval', array_filter($table['numeric'], 'is_numeric')));
            }

            $tables[] = $composed;
        }

        return $tables;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{caption: string|null, headers: list<string>, rows: list<list<string>>}>
     */
    protected static function classAttendance(array $data): array
    {
        $rows = [];

        foreach (self::listOf($data, 'rows') as $row) {
            $rows[] = [
                $row['class_number'] === null ? '—' : (string) $row['class_number'],
                (string) ($row['name'] ?? '—'),
                (string) ($row['present'] ?? 0),
                (string) ($row['absent'] ?? 0),
                (string) ($row['not_recorded'] ?? 0),
            ];
        }

        return $rows === [] ? [] : [[
            'caption' => 'Assiduidade por aluno',
            'headers' => ['N.º', 'Nome', 'Presenças', 'Faltas', 'Sem registo'],
            'rows' => $rows,
        ]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{caption: string|null, headers: list<string>, rows: list<list<string>>}>
     */
    protected static function classLessons(array $data): array
    {
        $totals = is_array($data['totals'] ?? null) ? $data['totals'] : [];

        if ($totals === []) {
            return [];
        }

        $tables = [[
            'caption' => 'Aulas',
            'headers' => ['Aulas', 'N.º'],
            'rows' => [
                ['Aulas previstas', (string) ($totals['planned'] ?? 0)],
                ['Contabilizadas como lecionadas', (string) ($totals['counted_as_taught'] ?? 0)],
                ['Com desenvolvimento efetivo da disciplina', (string) ($totals['subject_development'] ?? 0)],
                ['Professor ausente', (string) ($totals['teacher_absent'] ?? 0)],
                ['Turma em outras atividades letivas', (string) ($totals['class_external_activity'] ?? 0)],
                ...(($totals['not_held'] ?? 0) > 0 ? [['Aula não realizada', (string) $totals['not_held']]] : []),
                ...array_map(
                    fn (array $cause): array => ['— '.(string) ($cause['label'] ?? ''), (string) ($cause['count'] ?? 0)],
                    self::listOf($data, 'causes'),
                ),
                ['Por registar', (string) ($totals['not_recorded'] ?? 0)],
            ],
        ]];

        $rows = [];

        foreach (self::listOf($data, 'rows') as $row) {
            $note = $row['note'] ?? null;

            $rows[] = [
                self::readableDate((string) ($row['date'] ?? '')),
                (string) ($row['context_label'] ?? '—'),
                self::lessonNumberCell($row),
                self::lessonOutcomeLabel((string) ($row['outcome'] ?? ''))
                    .(is_string($note) && $note !== '' ? ' — '.$note : ''),
            ];
        }

        if ($rows !== []) {
            $tables[] = [
                'caption' => 'Detalhe cronológico',
                'headers' => ['Data', 'Turma/contexto', 'Aula n.º', 'Resultado'],
                'rows' => $rows,
            ];
        }

        return $tables;
    }

    /**
     * «11» ou «11–12» (0.169.0) — uma aula pode corresponder a várias lições, e o
     * relatório escreve-o como o ecrã.
     *
     * @param  array<string, mixed>  $row
     */
    private static function lessonNumberCell(array $row): string
    {
        $start = $row['lesson_number'] ?? null;
        $end = $row['lesson_number_end'] ?? null;

        return Lesson::formatLessonNumber(
            is_numeric($start) ? (int) $start : null,
            is_numeric($end) ? (int) $end : null,
        ) ?? '—';
    }

    public static function lessonOutcomeLabel(string $outcome): string
    {
        return match ($outcome) {
            'taught' => 'Lecionada',
            'teacher_absent' => 'Professor ausente',
            'class_external_activity' => 'Turma em outras atividades letivas',
            'not_held' => 'Aula não realizada',
            default => 'Por registar',
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{caption: string|null, headers: list<string>, rows: list<list<string>>}>
     */
    protected static function distribution(array $data): array
    {
        $rows = [];

        foreach (self::listOf($data, 'rows') as $row) {
            $rows[] = [
                // THE CLASSIFICATION LEADS, the mention follows it (§6).
                Grade::cell($row)
                    .(($row['outside_scale'] ?? false) === true ? ' (fora da escala atual)' : ''),
                (string) ($row['count'] ?? 0),
                Phrase::percentage($row['percentage'] ?? null) ?? '—',
            ];
        }

        return $rows === [] ? [] : [[
            'caption' => 'Classificações atribuídas',
            'headers' => ['Classificação', 'Alunos', '%'],
            'rows' => $rows,
        ]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{caption: string|null, headers: list<string>, rows: list<list<string>>}>
     */
    protected static function domains(array $data): array
    {
        $rows = [];

        foreach (self::listOf($data, 'domains') as $row) {
            $placed = (int) ($row['placed'] ?? 0);
            $without = (int) ($row['students_without_result'] ?? 0);

            $rows[] = [
                (string) ($row['label'] ?? '—'),
                Phrase::percentage($row['value'] ?? null) ?? '—',
                $placed > 0 ? ($row['succeeded'] ?? 0).' / '.$placed : '—',
                // «n/d»: a contagem não se pode determinar com rigor (ver a nota da secção); «—» é zero.
                ($row['coverage_unknown'] ?? false) === true ? 'n/d' : ($without > 0 ? (string) $without : '—'),
            ];
        }

        return $rows === [] ? [] : [[
            'caption' => 'Resultados por domínio',
            'headers' => ['Domínio', 'Média', 'Positivas', 'Sem resultado'],
            'rows' => $rows,
        ]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{caption: string|null, headers: list<string>, rows: list<list<string>>}>
     */
    protected static function records(array $data): array
    {
        $rows = [];

        foreach (self::listOf($data, 'kinds') as $row) {
            $students = (int) ($row['students_involved'] ?? 0);

            $rows[] = [
                (string) ($row['label'] ?? '—'),
                (string) ($row['records'] ?? 0),
                $students > 0 ? (string) $students : '—',
            ];
        }

        return $rows === [] ? [] : [[
            'caption' => 'Registos por tipo',
            // The second unit, in the header. A record is not a student (§71).
            'headers' => ['Tipo de registo', 'Registos', 'Alunos envolvidos'],
            'rows' => $rows,
        ]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{caption: string|null, headers: list<string>, rows: list<list<string>>}>
     */
    protected static function timeline(array $data): array
    {
        $entries = self::listOf($data, 'rows');

        if ($entries === []) {
            return [];
        }

        // Present only when the source put names in — which it does only when
        // the teacher authorised identification.
        $named = false;

        foreach ($entries as $entry) {
            if (array_key_exists('student', $entry)) {
                $named = true;

                break;
            }
        }

        $rows = [];

        foreach ($entries as $entry) {
            $row = [self::readableDate((string) ($entry['occurred_on'] ?? ''))];

            if ($named) {
                $row[] = (string) ($entry['student'] ?? '—');
            }

            $row[] = (string) ($entry['kind_label'] ?? '—');
            $row[] = (string) ($entry['description'] ?? '');

            $rows[] = $row;
        }

        return [[
            'caption' => 'Cronologia',
            'headers' => $named
                ? ['Data', 'Aluno', 'Tipo', 'Descrição']
                : ['Data', 'Tipo', 'Descrição'],
            'rows' => $rows,
        ]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    protected static function listOf(array $data, string $key): array
    {
        $rows = $data[$key] ?? null;

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    protected static function readableDate(string $date): string
    {
        $parts = explode('-', $date);

        return count($parts) === 3 ? $parts[2].'/'.$parts[1].'/'.$parts[0] : $date;
    }
}
