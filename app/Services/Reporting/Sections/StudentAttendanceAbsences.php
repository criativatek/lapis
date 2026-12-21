<?php

namespace App\Services\Reporting\Sections;

use App\Domain\Reporting\SectionKey;
use App\Models\Lesson;
use App\Services\Reporting\Narrative\Phrase;

/**
 * A tabela «Faltas por data» da assiduidade individual — UMA só implementação.
 *
 * O composer usa-a para preencher `data.tables`; quem lê um relatório já gravado
 * ou finalizado (sem `data.tables`) usa {@see self::withTables()}, que a deriva
 * das `rows` gravadas. O ecrã, o PDF e o Word veem assim a mesma tabela, nova ou antiga.
 */
class StudentAttendanceAbsences
{
    /**
     * Acrescenta `tables` ao payload da assiduidade individual quando falta.
     */
    public static function withTables(string $sectionKey, mixed $data): mixed
    {
        if ($sectionKey !== SectionKey::StudentAttendance->value || ! is_array($data) || array_key_exists('tables', $data)) {
            return $data;
        }

        $table = self::table(is_array($data['rows'] ?? null) ? array_values($data['rows']) : []);

        return $table === null ? $data : [...$data, 'tables' => [$table]];
    }

    /**
     * Só as faltas, agrupadas por data (do mais recente para o mais antigo, como o
     * cartão de Evolução do Aluno). Cada falta conta uma vez: três faltas no mesmo
     * dia são «3 faltas» nessa data, nunca uma.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{caption: string, headers: list<string>, rows: list<list<string>>}|null
     */
    public static function table(array $rows): ?array
    {
        /** @var array<string, array<string, array{label: string, numbers: list<string>, count: int}>> $byDate */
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
                self::readableDate($date),
                (string) $total,
                implode('; ', array_map(fn (array $group): string => self::occurrence($group), array_values($groups))),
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
    private static function occurrence(array $group): string
    {
        $numbers = $group['numbers'];

        if ($numbers === []) {
            return $group['count'] > 1 ? $group['label'].': '.$group['count'].' aulas' : $group['label'];
        }

        return $group['label'].': '.(count($numbers) === 1 && ! str_contains($numbers[0], '–') ? 'aula ' : 'aulas ')
            .Phrase::items($numbers);
    }

    private static function readableDate(string $date): string
    {
        $parts = explode('-', $date);

        return count($parts) === 3 ? $parts[2].'/'.$parts[1].'/'.$parts[0] : $date;
    }
}
