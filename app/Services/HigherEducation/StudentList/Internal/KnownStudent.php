<?php

namespace App\Services\HigherEducation\StudentList\Internal;

use App\Services\HigherEducation\StudentList\RowMatch;

/** Inscrito ou ficha já existente, com chaves de comparação (uso interno). */
final readonly class KnownStudent
{
    public function __construct(
        public RowMatch $match,
        public string $nameKey,
        public string $numberKey,
    ) {}

    public function hasNumber(): bool
    {
        return $this->numberKey !== '';
    }
}
