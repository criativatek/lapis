<?php

namespace App\Services\HigherEducation\StudentList;

/** Estudante já inscrito na unidade curricular (dado de entrada do classificador). */
final readonly class EnrolledStudent
{
    public function __construct(
        public string $name,
        public ?string $number = null,
        public ?string $reference = null,
    ) {}
}
