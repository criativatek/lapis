<?php

namespace App\Services\Reporting\Sections;

use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\Narrative\Absence;
use App\Services\Reporting\Narrative\Phrase;

/**
 * Como se apresenta a assiduidade individual: uma frase e, havendo faltas, a tabela
 * Data | Faltas — UMA só implementação.
 *
 * O composer usa-a ao gerar; o ecrã, o PDF e o Word usam {@see self::withTables()} e
 * {@see self::body()} ao LER, para que um relatório gravado ou finalizado por uma
 * versão anterior se apresente como um novo. Nada do que está gravado é reescrito.
 *
 * NÃO HÁ «CONTEÚDOS TRABALHADOS»: nenhuma aula tem um campo curto e estruturado com o
 * que se trabalhou. O sumário é texto livre (nunca se transcreve) e a planificação não
 * é o que se lecionou.
 */
class StudentAttendanceAbsences
{
    public const NO_RECORDS = 'Não existem registos de assiduidade para o período em análise.';

    /**
     * @param  array<array-key, mixed>  $totals
     */
    public static function sentence(array $totals): string
    {
        if ((int) ($totals['recorded'] ?? 0) === 0) {
            return self::NO_RECORDS;
        }

        $absent = (int) ($totals['absent'] ?? 0);

        return Phrase::sentence(
            'O aluno',
            match ($absent) {
                0 => 'não registou faltas',
                1 => 'registou uma falta',
                default => 'registou '.$absent.' faltas',
            },
            'durante o período em análise',
        );
    }

    /**
     * O texto a mostrar. O que o professor escreveu (`edited`) mostra-se tal como está;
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
        return $body === Absence::noAttendance() ? self::NO_RECORDS : $body;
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
     * Só as faltas, uma linha por data, por ordem cronológica. Cada falta conta uma
     * vez: três faltas no mesmo dia são «3» nessa data, e a coluna soma o total.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{caption: null, headers: list<string>, rows: list<list<string>>}|null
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
        ];
    }

    private static function readableDate(string $date): string
    {
        $parts = explode('-', $date);

        return count($parts) === 3 ? $parts[2].'/'.$parts[1].'/'.$parts[0] : $date;
    }
}
