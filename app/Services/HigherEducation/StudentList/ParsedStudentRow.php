<?php

namespace App\Services\HigherEducation\StudentList;

final readonly class ParsedStudentRow
{
    /**
     * @param  int  $lineNumber  Linha do texto colado (1-based, contando o cabeçalho e as linhas vazias).
     * @param  list<string>  $cells  Células aparadas, completadas com '' até ao número de colunas.
     */
    public function __construct(
        public int $lineNumber,
        public array $cells,
    ) {}

    /** @return array{line_number: int, cells: list<string>} */
    public function toArray(): array
    {
        return ['line_number' => $this->lineNumber, 'cells' => $this->cells];
    }
}
