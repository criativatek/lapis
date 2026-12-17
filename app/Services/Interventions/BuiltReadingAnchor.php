<?php

namespace App\Services\Interventions;

/**
 * O resultado de pedir a âncora de leitura de uma medida: ou os atributos a gravar, ou o motivo
 * (uma frase fixa, sem nomes nem valores) por que a medida nasce sem ela.
 */
final class BuiltReadingAnchor
{
    /**
     * @param  array<string, mixed>|null  $attributes  as `InterventionReadingAnchor` takes them (sem `intervention_id`)
     */
    private function __construct(
        public readonly ?array $attributes,
        public readonly ?string $notice,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function of(array $attributes): self
    {
        return new self($attributes, null);
    }

    public static function omitted(string $notice): self
    {
        return new self(null, $notice);
    }

    public function isBuilt(): bool
    {
        return $this->attributes !== null;
    }
}
