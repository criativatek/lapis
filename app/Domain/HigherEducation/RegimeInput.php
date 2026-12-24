<?php

namespace App\Domain\HigherEducation;

final readonly class RegimeInput
{
    /**
     * @param  numeric-string  $globalMinimum
     * @param  numeric-string  $examMinimum
     * @param  numeric-string  $examMaxScore
     * @param  list<ComponentInput>  $components
     * @param  numeric-string|null  $improvementMax  O máximo do acréscimo de melhoria deste regime. Zero quer dizer que
     *                                               este regime NÃO tem acréscimo de melhoria (nenhuma decisão fica
     *                                               pendente). Null só em chamadas antigas do motor: tratado como «tem».
     */
    public function __construct(
        public string $globalMinimum,
        public string $examMinimum,
        public string $examMaxScore,
        public array $components,
        public ?string $improvementMax = null,
    ) {}
}
