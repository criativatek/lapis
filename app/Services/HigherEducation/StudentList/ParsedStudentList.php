<?php

namespace App\Services\HigherEducation\StudentList;

/** Resultado imutável da interpretação de uma lista colada. */
final readonly class ParsedStudentList
{
    /**
     * @param  list<ColumnRole>  $columnRoles  Papel proposto (ou confirmado) por coluna.
     * @param  list<string>|null  $headerCells  Células do cabeçalho, quando detetado.
     * @param  list<ParsedStudentRow>  $rows
     */
    public function __construct(
        public ListDelimiter $delimiter,
        public bool $hasHeader,
        public ?array $headerCells,
        public int $columnCount,
        public array $columnRoles,
        public bool $requiresColumnConfirmation,
        public array $rows,
    ) {}

    public function nameColumnIndex(): ?int
    {
        return $this->indexOfRole(ColumnRole::Name);
    }

    public function numberColumnIndex(): ?int
    {
        return $this->indexOfRole(ColumnRole::Number);
    }

    public function nameOf(ParsedStudentRow $row): string
    {
        $index = $this->nameColumnIndex();

        return $index === null ? '' : ($row->cells[$index] ?? '');
    }

    public function numberOf(ParsedStudentRow $row): string
    {
        $index = $this->numberColumnIndex();

        return $index === null ? '' : ($row->cells[$index] ?? '');
    }

    public function isEmpty(): bool
    {
        return $this->rows === [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'delimiter' => $this->delimiter->value,
            'has_header' => $this->hasHeader,
            'header_cells' => $this->headerCells,
            'column_count' => $this->columnCount,
            'column_roles' => array_map(static fn (ColumnRole $role): string => $role->value, $this->columnRoles),
            'requires_column_confirmation' => $this->requiresColumnConfirmation,
            'rows' => array_map(static fn (ParsedStudentRow $row): array => $row->toArray(), $this->rows),
        ];
    }

    private function indexOfRole(ColumnRole $role): ?int
    {
        $index = array_search($role, $this->columnRoles, true);

        return $index === false ? null : $index;
    }
}
