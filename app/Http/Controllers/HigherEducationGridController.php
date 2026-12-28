<?php

namespace App\Http\Controllers;

use App\Actions\HigherEducation\Grid\ConfirmGrid;
use App\Actions\HigherEducation\Grid\CreateGrid;
use App\Actions\HigherEducation\Grid\DeleteGrid;
use App\Actions\HigherEducation\Grid\SaveGridCells;
use App\Actions\HigherEducation\Grid\SaveGridStructure;
use App\Http\Requests\HigherEducation\SaveGridCellsRequest;
use App\Http\Requests\HigherEducation\SaveGridStructureRequest;
use App\Http\Requests\HigherEducation\StoreGridRequest;
use App\Models\EducationLevel;
use App\Models\HigherEducationGrid;
use App\Models\SchoolClass;
use App\Services\HigherEducation\Grid\GridView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A grelha de correção por questões de uma unidade curricular. A autorização é a da unidade: quem
 * a leciona consulta; só quem escreve nela altera (e nunca numa unidade arquivada).
 */
class HigherEducationGridController extends Controller
{
    public function store(StoreGridRequest $request, SchoolClass $class, CreateGrid $create): RedirectResponse
    {
        $this->authorizeClass($class, 'manageAssessmentMoments');
        $grid = $create->execute($class, $request->validated('component'), $request->validated('season'), $request->validated('applied_on'));

        return to_route($grid->items()->exists() ? 'higher-education.grids.show' : 'higher-education.grids.structure', $grid);
    }

    public function show(HigherEducationGrid $grid, GridView $view): Response
    {
        $this->authorizeClass($grid->schoolClass, 'view');

        return Inertia::render('higher-education/Grid', $view->correction($grid));
    }

    public function structure(HigherEducationGrid $grid, GridView $view): Response
    {
        $this->authorizeClass($grid->schoolClass, 'view');

        return Inertia::render('higher-education/GridStructure', $view->structure($grid));
    }

    public function updateStructure(SaveGridStructureRequest $request, HigherEducationGrid $grid, SaveGridStructure $save): RedirectResponse
    {
        $this->authorizeClass($grid->schoolClass, 'manageAssessmentMoments');
        $save->execute($grid, (int) $request->validated('revision'), array_values($request->validated('items')), $request->validated('applied_on'));

        return to_route('higher-education.grids.show', $grid);
    }

    public function updateCells(SaveGridCellsRequest $request, HigherEducationGrid $grid, SaveGridCells $save): JsonResponse
    {
        $this->authorizeClass($grid->schoolClass, 'manageAssessmentMoments');

        return response()->json($save->execute(
            $grid,
            array_values($request->validated('cells')),
            array_values($request->validated('students')),
            $request->user(),
        ));
    }

    public function review(HigherEducationGrid $grid, GridView $view): Response
    {
        $this->authorizeClass($grid->schoolClass, 'view');

        return Inertia::render('higher-education/GridReview', $view->review($grid));
    }

    public function confirm(Request $request, HigherEducationGrid $grid, ConfirmGrid $confirm): RedirectResponse
    {
        $this->authorizeClass($grid->schoolClass, 'manageAssessmentMoments');
        $validated = $request->validate([
            'rows' => ['required', 'array', 'max:2000'],
            'rows.*.enrollment' => ['required', 'string', 'max:26', 'distinct'],
            'rows.*.key' => ['required', 'string', 'max:80'],
            'rows.*.revision' => ['nullable', 'integer', 'min:1'],
            'rows.*.replace' => ['sometimes', 'boolean'],
        ]);

        $count = $confirm->execute($grid, array_values($validated['rows']), $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{0} A pauta já coincidia com a grelha.|{1} 1 classificação passou para a pauta.|[2,*] :count classificações passaram para a pauta.', $count, ['count' => $count])]);

        return back();
    }

    public function destroy(HigherEducationGrid $grid, DeleteGrid $delete): RedirectResponse
    {
        $class = $grid->schoolClass;
        $this->authorizeClass($class, 'manageAssessmentMoments');
        $delete->execute($grid);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Grelha eliminada.')]);

        return redirect()->route('higher-education.units.show', ['class' => $class, 'separador' => 'classificacoes']);
    }

    private function authorizeClass(SchoolClass $class, string $ability): void
    {
        abort_unless($class->academicYear()->where('education_level', EducationLevel::Higher)->exists(), 404);
        Gate::authorize($ability, $class);
    }
}
