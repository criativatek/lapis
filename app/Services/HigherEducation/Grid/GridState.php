<?php

namespace App\Services\HigherEducation\Grid;

use App\Domain\HigherEducation\GridTally;
use App\Models\Enrollment;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridCell;
use App\Models\HigherEducationGridStudent;
use App\Models\SchoolClass;
use App\Services\HigherEducation\ClassificationRecords;
use Illuminate\Support\Collection;

/**
 * O que está numa grelha, carregado de uma vez: questões, estudantes inscritos, células e estados.
 * A página de correção, a conferência e a confirmação leem daqui, para contarem o mesmo.
 */
class GridState
{
    /**
     * As inscrições não anuladas da unidade, por nome: os mesmos estudantes da página da unidade.
     *
     * @return Collection<int, Enrollment>
     */
    public function enrollments(SchoolClass $class): Collection
    {
        return $class->enrollments()->notAnnulled()->with('student.identity')->get()
            ->sortBy(fn (Enrollment $enrollment): string => mb_strtolower($enrollment->student->identity->display_name ?? ''))
            ->values();
    }

    /**
     * @return array<int, numeric-string> Cotação por id de questão, pela ordem das questões.
     */
    public function maxima(HigherEducationGrid $grid): array
    {
        return $grid->items->mapWithKeys(fn ($item): array => [$item->id => $item->max_points])->all();
    }

    /** @return numeric-string */
    public function total(HigherEducationGrid $grid): string
    {
        $total = '0.00';
        foreach ($this->maxima($grid) as $max) {
            $total = bcadd($total, $max, 2);
        }

        return $total;
    }

    /**
     * @return array<int, array<int, HigherEducationGridCell>> Por enrollment_id e item_id.
     */
    public function cells(HigherEducationGrid $grid): array
    {
        $cells = [];
        foreach ($grid->cells()->get() as $cell) {
            $cells[$cell->enrollment_id][$cell->item_id] = $cell;
        }

        return $cells;
    }

    /** @return Collection<int|string, HigherEducationGridStudent> Por enrollment_id. */
    public function students(HigherEducationGrid $grid): Collection
    {
        return $grid->students()->get()->keyBy('enrollment_id');
    }

    /**
     * @param  array<int, numeric-string>  $maxima
     * @param  array<int, HigherEducationGridCell>  $cells  Por item_id.
     */
    public function tally(array $maxima, array $cells): GridTally
    {
        return GridTally::of($maxima, array_map(
            fn (HigherEducationGridCell $cell): array => ['state' => $cell->state, 'points' => $cell->points],
            $cells,
        ));
    }

    /**
     * A unidade está encerrada quando está arquivada ou o ano letivo foi encerrado/arquivado: a
     * grelha continua a consultar-se e a mostrar o impacto, mas nada passa para a pauta.
     */
    public function closedReason(SchoolClass $class): ?string
    {
        if ($class->isArchived()) {
            return __('Esta unidade curricular está arquivada. A pauta mantém-se como está até a unidade ser reativada.');
        }
        if (! $class->academicYear->status->isEditable()) {
            return __('O ano letivo desta unidade está encerrado. A pauta mantém-se como está até o ano ser reaberto.');
        }

        return null;
    }
}
