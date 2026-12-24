<?php

namespace App\Services\HigherEducation\StudentList\Internal;

/** Linha da lista com as chaves de comparação já calculadas (uso interno). */
final readonly class ListEntry
{
    public function __construct(
        public int $lineNumber,
        public string $name,
        public string $number,
        public string $nameKey,
        public string $numberKey,
        public ?string $invalidReason,
    ) {}

    public function isValid(): bool
    {
        return $this->invalidReason === null;
    }

    public function hasNumber(): bool
    {
        return $this->numberKey !== '';
    }
}
