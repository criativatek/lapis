<?php

namespace App\Services\Reporting\Sections;

use App\Domain\Reporting\SectionKey;
use App\Models\Lesson;
use App\Services\Reporting\Narrative\Absence;
use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\Narrative\Scope;

/**
 * Como se apresenta a assiduidade individual: uma frase e, havendo faltas, a tabela
 * Data | Faltas — UMA só implementação.
 *
 * O composer usa-a ao gerar. Um RASCUNHO recompõe-se ao ler ({@see self::body()} e
 * {@see self::withTables()}); um relatório FINALIZADO mostra o que ficou gravado
 * ({@see self::storedTables()}: só o que foi gravado sem `data.tables` se deriva, na
 * tabela antiga de três colunas). Nada do que está gravado é reescrito.
 */
class StudentAttendanceAbsences
{
    public const NO_RECORDS = 'Não existem registos de assiduidade para o período em análise.';

    /**
     * Três estados: assiduidade completa, incompleta (há aulas sem registo) e sem registos.
     *
     * @param  array<array-key, mixed>  $totals
     */
    public static function sentence(array $totals): string
    {
        $recorded = (int) ($totals['recorded'] ?? 0);

        if ($recorded === 0) {
            return self::NO_RECORDS;
        }

        $absent = (int) ($totals['absent'] ?? 0);
        $notRecorded = (int) ($totals['not_recorded'] ?? 0);
        $result = match ($absent) {
            0 => 'não registou faltas',
            1 => 'registou uma falta',
            default => 'registou '.$absent.' faltas',
        };

        if ($notRecorded === 0) {
            return Phrase::sentence('O aluno', $result, 'durante o período em análise');
        }

        $listed = match ($absent) {
            0 => 'Não constam faltas',
            1 => 'Consta uma falta',
            default => 'Constam '.$absent.' faltas',
        };

        return Phrase::paragraph([
            $listed.' nos registos de assiduidade disponíveis.',
            $notRecorded === 1
                ? 'Existe uma aula lecionada sem registo de assiduidade, pelo que o total de faltas pode estar incompleto.'
                : 'Existem '.$notRecorded.' aulas lecionadas sem registo de assiduidade, pelo que o total de faltas pode estar incompleto.',
        ]);
    }

    /**
     * O texto a mostrar de um RASCUNHO. O que o professor escreveu (`edited`) mostra-se tal como está;
     * o texto automático, mesmo o de uma versão anterior, é recomposto das contagens
     * gravadas.
     */
    public static function body(string $sectionKey, mixed $data, ?string $body, bool $edited): ?string
    {
        if ($sectionKey !== SectionKey::StudentAttendance->value || $edited || $body === null) {
            return $body;
        }

        if (is_array($data) && is_array($data['totals'] ?? null)) {
            return self::sentence($data['totals']);
        }

        // Gravado sem contagens porque não havia aulas lecionadas.
        return in_array($body, [Absence::noAttendance(), Absence::noAttendance(Scope::ACADEMIC_YEAR)], true) ? self::NO_RECORDS : $body;
    }

    /**
     * Refaz `tables` a partir das `rows`, substituindo a que estiver gravada.
     */
    public static function withTables(string $sectionKey, mixed $data): mixed
    {
        if ($sectionKey !== SectionKey::StudentAttendance->value || ! is_array($data) || ! is_array($data['rows'] ?? null)) {
            return $data;
        }

        unset($data['tables']);

        $table = self::table(array_values($data['rows']));

        return $table === null ? $data : [...$data, 'tables' => [$table]];
    }

    /**
     * As tabelas de um relatório já gravado, tal como estão: se há `tables`, devolve o
     * payload intacto; senão (gravado até à 0.322.0) deriva a tabela antiga das `rows`.
     */
    public static function storedTables(string $sectionKey, mixed $data): mixed
    {
        if ($sectionKey !== SectionKey::StudentAttendance->value || ! is_array($data) || array_key_exists('tables', $data)) {
            return $data;
        }

        $table = self::legacyTable(is_array($data['rows'] ?? null) ? array_values($data['rows']) : []);

        return $table === null ? $data : [...$data, 'tables' => [$table]];
    }

    /**
     * Só as faltas, uma linha por data, por ordem cronológica. Cada falta conta uma
     * vez: três faltas no mesmo dia são «3» nessa data, e a coluna soma o total.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{caption: null, headers: list<string>, rows: list<list<string>>, numeric: list<int>}|null
     */
    public static function table(array $rows): ?array
    {
        $byDate = [];

        foreach ($rows as $row) {
            if (($row['status'] ?? null) !== 'absent') {
                continue;
            }

            $date = (string) ($row['date'] ?? '');
            $byDate[$date] = ($byDate[$date] ?? 0) + 1;
        }

        if ($byDate === []) {
            return null;
        }

        ksort($byDate);

        $tableRows = [];

        foreach ($byDate as $date => $count) {
            $tableRows[] = [self::readableDate((string) $date), (string) $count];
        }

        return [
            'caption' => null,
            'headers' => ['Data', 'Faltas'],
            'rows' => $tableRows,
            // A coluna «Faltas» alinha-se à direita em todos os suportes.
            'numeric' => [1],
        ];
    }

    /**
     * Tabela ANTIGA «Faltas por data» (3 colunas), para o que ficou gravado sem `data.tables`.
     * Só as faltas, agrupadas por data (do mais recente para o mais antigo, como o
     * cartão de Evolução do Aluno). Cada falta conta uma vez: três faltas no mesmo
     * dia são «3 faltas» nessa data, nunca uma.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{caption: string, headers: list<string>, rows: list<list<string>>}|null
     */
    public static function legacyTable(array $rows): ?array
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
