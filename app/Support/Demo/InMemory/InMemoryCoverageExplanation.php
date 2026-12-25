<?php

namespace App\Support\Demo\InMemory;

use App\Models\Instrument;
use App\Services\Assessment\CoverageExplanation;
use Illuminate\Support\Collection;

/**
 * A explicação do ⚠ da pauta real, com os elementos da demonstração em memória.
 *
 * Toda a leitura é a do `CoverageExplanation`; só a consulta dos títulos e das
 * datas dos instrumentos é trocada pelos instrumentos fictícios já construídos.
 */
final class InMemoryCoverageExplanation extends CoverageExplanation
{
    /** @var Collection<int, Instrument> */
    private Collection $instruments;

    /**
     * @param  Collection<int, Instrument>  $instruments  chave = id do instrumento
     */
    public function usingInstruments(Collection $instruments): self
    {
        $this->instruments = $instruments;

        return $this;
    }

    /**
     * @return Collection<int, Instrument>
     */
    protected function instrumentsBehind(array $results): Collection
    {
        return $this->instruments;
    }
}
