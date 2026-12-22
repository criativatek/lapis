<?php

namespace App\Services\HigherEducation\StudentList;

/** Estudante inscrito ou ficha com que a linha foi comparada. */
final readonly class RowMatch
{
    public function __construct(
        /** 'enrolled' ou 'record'. */
        public string $source,
        public ?string $reference,
        public string $name,
        public ?string $number,
    ) {}

    public function isRecord(): bool
    {
        return $this->source === 'record';
    }

    /** @return array{source: string, reference: string|null, name: string, number: string|null} */
    public function toArray(): array
    {
        return ['source' => $this->source, 'reference' => $this->reference, 'name' => $this->name, 'number' => $this->number];
    }
}
