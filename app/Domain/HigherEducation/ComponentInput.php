<?php

namespace App\Domain\HigherEducation;

final readonly class ComponentInput
{
    public function __construct(public string $ulid, public string $label, public string $weight, public ?string $minimumValue, public string $minimumBase, public string $maxScore) {}
}
