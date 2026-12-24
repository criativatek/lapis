<?php

namespace App\Services\HigherEducation\StudentList;

use InvalidArgumentException;

/**
 * Interpreta uma lista de estudantes colada do Excel ou de outra origem
 * tabular. Não grava nada e não consulta a base de dados.
 */
final class StudentListParser
{
    public const MAX_DATA_ROWS = 500;

    /** Tamanho máximo do texto colado (proteção contra colagens absurdas). */
    public const MAX_BYTES = 1_000_000;

    public function __construct(
        private readonly StudentListNormalizer $normalizer = new StudentListNormalizer,
    ) {}

    /**
     * @param  list<ColumnRole|string>|null  $confirmedColumnRoles  Mapeamento confirmado pelo docente (um papel por coluna).
     * @param  bool|null  $firstRowIsHeader  Decisão do docente sobre a primeira linha; null = detetar.
     *
     * @throws StudentListTooLarge
     * @throws InvalidArgumentException quando o mapeamento confirmado é incoerente com a lista.
     */
    public function parse(string $text, ?array $confirmedColumnRoles = null, ?bool $firstRowIsHeader = null): ParsedStudentList
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw StudentListTooLarge::forSize();
        }

        $text = $this->prepareText($text);
        [$delimiter, $records] = $this->detectDelimiterAndTokenize($text);

        if ($records === []) {
            return new ParsedStudentList($delimiter, false, null, 0, [], false, []);
        }

        if ($delimiter === ListDelimiter::None) {
            $records = array_map(fn (array $record): array => [
                'line' => $record['line'],
                'cells' => $this->splitNumberAndName($record['cells'][0] ?? ''),
            ], $records);
        }

        $headerCells = null;
        $firstRow = $records[0]['cells'];
        $headerRoles = array_map(fn (string $cell): ?ColumnRole => $this->normalizer->headerRole($cell), $firstRow);
        $detectedHeader = count(array_filter($headerRoles)) >= 1
            && ! $this->anyCell($firstRow, fn (string $cell): bool => $this->normalizer->looksLikeIdentifier($cell) || $this->normalizer->isEmail($cell));
        $hasHeader = $firstRowIsHeader ?? $detectedHeader;

        if ($hasHeader) {
            $headerCells = $firstRow;
            array_shift($records);
        }

        if (count($records) > self::MAX_DATA_ROWS) {
            throw StudentListTooLarge::forRows(self::MAX_DATA_ROWS);
        }

        $columnCount = max(count($headerCells ?? []), ...array_map(static fn (array $record): int => count($record['cells']), $records ?: [['cells' => []]]));
        $rows = array_map(static fn (array $record): ParsedStudentRow => new ParsedStudentRow(
            $record['line'],
            array_pad($record['cells'], $columnCount, ''),
        ), $records);

        if ($headerCells !== null) {
            $headerCells = array_pad($headerCells, $columnCount, '');
        }

        if ($confirmedColumnRoles !== null) {
            return new ParsedStudentList(
                $delimiter,
                $hasHeader,
                $headerCells,
                $columnCount,
                $this->validateConfirmedRoles($confirmedColumnRoles, $columnCount),
                false,
                $rows,
            );
        }

        [$roles, $ambiguous] = $hasHeader
            ? $this->rolesFromHeader($headerCells, $columnCount)
            : $this->rolesFromContent($rows, $columnCount);

        if (! in_array(ColumnRole::Name, $roles, true)) {
            $ambiguous = true;
        }

        return new ParsedStudentList(
            $delimiter,
            $hasHeader,
            $headerCells,
            $columnCount,
            $roles,
            ! $hasHeader || $ambiguous,
            $rows,
        );
    }

    private function prepareText(string $text): string
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            $converted = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
            $text = $converted;
        }

        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * Tabulação, depois «;», depois «,»: o primeiro separador que aparece
     * fora de aspas numa linha qualquer.
     *
     * @return array{0: ListDelimiter, 1: list<array{line: int, cells: list<string>}>}
     */
    private function detectDelimiterAndTokenize(string $text): array
    {
        foreach ([ListDelimiter::Tab, ListDelimiter::Semicolon, ListDelimiter::Comma] as $candidate) {
            $records = $this->tokenize($text, (string) $candidate->character());
            foreach ($records as $record) {
                if (count($record['cells']) > 1) {
                    return [$candidate, $records];
                }
            }
        }

        return [ListDelimiter::None, $this->tokenize($text, "\0")];
    }

    /**
     * Tokenizador no estilo CSV/Excel: aspas só abrem no início da célula,
     * «""» dentro de aspas é uma aspa, e quebras de linha dentro de aspas
     * fazem parte da célula. Descarta registos vazios e apara as células.
     *
     * @return list<array{line: int, cells: list<string>}>
     */
    private function tokenize(string $text, string $delimiter): array
    {
        $records = [];
        $cells = [];
        $field = '';
        $length = strlen($text);
        $line = 1;
        $recordLine = 1;
        $fieldStart = true;
        $inQuotes = false;

        $flushField = function () use (&$cells, &$field, &$fieldStart): void {
            $cells[] = $this->normalizer->trim($field);
            $field = '';
            $fieldStart = true;
        };
        $flushRecord = function () use (&$records, &$cells, &$recordLine, $flushField): void {
            $flushField();
            if (array_filter($cells, static fn (string $cell): bool => $cell !== '') !== []) {
                $records[] = ['line' => $recordLine, 'cells' => $cells];
            }
            $cells = [];
        };

        for ($position = 0; $position < $length; $position++) {
            $character = $text[$position];

            if ($inQuotes) {
                if ($character === '"') {
                    if (($text[$position + 1] ?? '') === '"') {
                        $field .= '"';
                        $position++;
                    } else {
                        $inQuotes = false;
                    }
                } else {
                    if ($character === "\n") {
                        $line++;
                        $field .= ' ';
                    } else {
                        $field .= $character;
                    }
                }

                continue;
            }

            if ($character === '"' && $fieldStart) {
                $inQuotes = true;
                $fieldStart = false;
            } elseif ($character === $delimiter) {
                $flushField();
            } elseif ($character === "\n") {
                $flushRecord();
                $line++;
                $recordLine = $line;
            } else {
                $field .= $character;
                $fieldStart = false;
            }
        }
        $flushRecord();

        return $records;
    }

    /** @return list<string> */
    private function splitNumberAndName(string $line): array
    {
        if (preg_match('/^(\S*\d\S*)\s+(.+)$/su', $line, $matches) === 1 && $this->normalizer->looksLikeIdentifier($matches[1])) {
            return [$matches[1], $this->normalizer->trim($matches[2])];
        }

        return ['', $line];
    }

    /**
     * @param  list<string>  $headerCells
     * @return array{0: list<ColumnRole>, 1: bool}
     */
    private function rolesFromHeader(array $headerCells, int $columnCount): array
    {
        $roles = [];
        for ($column = 0; $column < $columnCount; $column++) {
            $roles[] = $this->normalizer->headerRole($headerCells[$column] ?? '') ?? ColumnRole::Ignore;
        }

        $numbers = count(array_filter($roles, static fn (ColumnRole $role): bool => $role === ColumnRole::Number));
        $names = count(array_filter($roles, static fn (ColumnRole $role): bool => $role === ColumnRole::Name));

        return [$roles, $numbers !== 1 || $names !== 1];
    }

    /**
     * Sem cabeçalho: ≥50% de e-mails → ignorar; ≥60% de identificadores →
     * número; ≥60% de nomes → nome. A confirmação é sempre obrigatória.
     *
     * @param  list<ParsedStudentRow>  $rows
     * @return array{0: list<ColumnRole>, 1: bool}
     */
    private function rolesFromContent(array $rows, int $columnCount): array
    {
        $roles = [];
        for ($column = 0; $column < $columnCount; $column++) {
            $values = array_values(array_filter(
                array_map(static fn (ParsedStudentRow $row): string => $row->cells[$column], $rows),
                static fn (string $value): bool => $value !== '',
            ));
            $total = count($values);
            $emails = count(array_filter($values, $this->normalizer->isEmail(...)));
            $identifiers = count(array_filter($values, $this->normalizer->looksLikeIdentifier(...)));
            $names = count(array_filter($values, $this->normalizer->looksLikeName(...)));

            $roles[] = match (true) {
                $total === 0 => ColumnRole::Ignore,
                $emails >= $total * 0.5 => ColumnRole::Ignore,
                $identifiers >= $total * 0.6 => ColumnRole::Number,
                $names >= $total * 0.6 && ! in_array(ColumnRole::Name, $roles, true) => ColumnRole::Name,
                default => ColumnRole::Ignore,
            };
        }

        return [$roles, true];
    }

    /**
     * @param  list<ColumnRole|string>  $confirmed
     * @return list<ColumnRole>
     */
    private function validateConfirmedRoles(array $confirmed, int $columnCount): array
    {
        if (count($confirmed) !== $columnCount) {
            throw new InvalidArgumentException(__('O mapeamento de colunas tem :given colunas, mas a lista tem :expected.', ['given' => count($confirmed), 'expected' => $columnCount]));
        }

        $roles = [];
        foreach ($confirmed as $role) {
            $resolved = $role instanceof ColumnRole ? $role : ColumnRole::tryFrom($role);
            if ($resolved === null) {
                throw new InvalidArgumentException(__('Papel de coluna desconhecido.'));
            }
            $roles[] = $resolved;
        }

        $names = count(array_filter($roles, static fn (ColumnRole $role): bool => $role === ColumnRole::Name));
        $numbers = count(array_filter($roles, static fn (ColumnRole $role): bool => $role === ColumnRole::Number));
        if ($names !== 1) {
            throw new InvalidArgumentException(__('Indique exatamente uma coluna com o nome do estudante.'));
        }
        if ($numbers > 1) {
            throw new InvalidArgumentException(__('Indique no máximo uma coluna com o número do estudante.'));
        }

        return $roles;
    }

    /** @param list<string> $cells */
    private function anyCell(array $cells, callable $predicate): bool
    {
        foreach ($cells as $cell) {
            if ($predicate($cell)) {
                return true;
            }
        }

        return false;
    }
}
