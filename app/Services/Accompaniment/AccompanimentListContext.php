<?php

namespace App\Services\Accompaniment;

use App\Models\SchoolClass;
use Illuminate\Support\Collection;

/**
 * O que os filtros da lista «Alunos acompanhados» leem uma só vez por pedido
 * (AccompanimentListFilters::context): os alunos que o próprio acompanha hoje e as turmas DE
 * AGORA de cada um — inscrições ativas do ano letivo em curso, ou do mais recente do aluno.
 */
final readonly class AccompanimentListContext
{
    /**
     * @param  list<int>  $studentIds
     * @param  array<int, list<int>>  $classesByStudent  id do aluno => ids das turmas
     * @param  Collection<int, SchoolClass>  $classes
     */
    public function __construct(
        public array $studentIds,
        public array $classesByStudent,
        public Collection $classes,
    ) {}

    /**
     * Os anos de escolaridade dessas turmas, sem repetidos, por ordem natural.
     *
     * @return list<string>
     */
    public function gradeLevels(): array
    {
        $levels = [];

        foreach ($this->classes as $class) {
            if (is_string($class->grade_level) && trim($class->grade_level) !== '') {
                $levels[$class->grade_level] = $class->grade_level;
            }
        }

        $levels = array_values($levels);
        usort($levels, 'strnatcasecmp');

        return $levels;
    }
}
