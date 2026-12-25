<?php

namespace App\Support\Demo\InMemory;

use App\Models\Instrument;
use App\Services\Assessment\EvaluationSheetElements;
use Illuminate\Support\Collection;

/**
 * «De que elementos nasce o quantitativo» da pauta real, com os elementos da
 * demonstração em memória. Só a consulta dos instrumentos é trocada.
 */
final class InMemorySheetElements extends EvaluationSheetElements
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
