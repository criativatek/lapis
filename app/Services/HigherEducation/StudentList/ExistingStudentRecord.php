<?php

namespace App\Services\HigherEducation\StudentList;

/**
 * Ficha de estudante existente na MESMA instituição. O chamador só deve passar
 * fichas da instituição do ano letivo em causa: o classificador nunca associa
 * entre instituições, porque nunca vê fichas de outras.
 */
final readonly class ExistingStudentRecord
{
    public function __construct(
        public string $reference,
        public string $name,
        public ?string $number = null,
    ) {}
}
