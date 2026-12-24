<?php

namespace App\Services\HigherEducation\StudentList;

final readonly class ClassificationResult
{
    /**
     * @param  list<ClassifiedRow>  $rows  Uma por linha da lista, pela ordem original; nada desaparece.
     * @param  array<string, int>  $countsByCategory  Todas as categorias presentes, mesmo a zero.
     */
    public function __construct(
        public array $rows,
        public array $countsByCategory,
        public int $toEnrollCount,
        public int $pendingDecisionCount,
    ) {}

    /** @return list<ClassifiedRow> */
    public function rowsInCategory(RowCategory $category): array
    {
        return array_values(array_filter($this->rows, static fn (ClassifiedRow $row): bool => $row->category === $category));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'rows' => array_map(static fn (ClassifiedRow $row): array => $row->toArray(), $this->rows),
            'counts_by_category' => $this->countsByCategory,
            'to_enroll_count' => $this->toEnrollCount,
            'pending_decision_count' => $this->pendingDecisionCount,
        ];
    }
}
