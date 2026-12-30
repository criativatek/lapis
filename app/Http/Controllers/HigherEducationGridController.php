<?php

namespace App\Http\Controllers;

use App\Actions\HigherEducation\Grid\ConfirmGrid;
use App\Actions\HigherEducation\Grid\CreateGrid;
use App\Actions\HigherEducation\Grid\DeleteGrid;
use App\Actions\HigherEducation\Grid\SaveGridCells;
use App\Actions\HigherEducation\Grid\SaveGridComment;
use App\Actions\HigherEducation\Grid\SaveGridStructure;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Requests\HigherEducation\SaveGridCellsRequest;
use App\Http\Requests\HigherEducation\SaveGridCommentRequest;
use App\Http\Requests\HigherEducation\SaveGridStructureRequest;
use App\Http\Requests\HigherEducation\StoreGridRequest;
use App\Models\EducationLevel;
use App\Models\HigherEducationGrid;
use App\Models\SchoolClass;
use App\Services\Audit\AuditLog;
use App\Services\HigherEducation\Export\HigherEducationGridFileWriter;
use App\Services\HigherEducation\Export\HigherEducationXlsxWriter;
use App\Services\HigherEducation\Grid\GridSheet;
use App\Services\HigherEducation\Grid\GridView;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A grelha de correção por questões de uma unidade curricular. A autorização é a da unidade: quem
 * a leciona consulta; só quem escreve nela altera (e nunca numa unidade arquivada).
 */
class HigherEducationGridController extends Controller
{
    use RefusesDuringImpersonation;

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

    public function updateComment(SaveGridCommentRequest $request, HigherEducationGrid $grid, SaveGridComment $save): JsonResponse
    {
        $this->refuseDuringImpersonation($request);
        $this->authorizeClass($grid->schoolClass, 'manageAssessmentMoments');
        abort_unless($this->commentsEnabled(), 404);

        $result = $save->execute($grid, $request->validated('enrollment'), $request->validated('comment'), (int) $request->validated('version'), $request->user());

        return response()->json($result, $result['result'] === 'conflict' ? 409 : 200);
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

    /** A grelha para imprimir. Só leitura: também numa unidade arquivada. */
    public function print(HigherEducationGrid $grid, GridSheet $sheet): Response
    {
        $this->authorizeClass($grid->schoolClass, 'view');

        return Inertia::render('higher-education/GridPrint', [
            'gridUlid' => $grid->ulid,
            'disclaimer' => HigherEducationXlsxWriter::DISCLAIMER,
            'sheet' => $sheet->build($grid, $this->commentsEnabled()),
        ]);
    }

    /** A grelha em Excel (por omissão) ou CSV. Os comentários só saem quando o docente os pede. */
    public function export(Request $request, HigherEducationGrid $grid, GridSheet $sheet, HigherEducationGridFileWriter $writer, AuditLog $audit): HttpResponse
    {
        $this->authorizeClass($grid->schoolClass, 'view');
        $format = $request->query('formato') === 'csv' ? 'csv' : 'xlsx';
        $withComments = $this->commentsEnabled() && $request->boolean('comentarios');
        $data = $sheet->build($grid, $withComments);

        // Só contagens: nunca nomes, pontuações ou o texto de um comentário.
        $audit->record(
            'report.exported',
            $grid->schoolClass,
            summary: 'Grelha de correção do Ensino Superior exportada.',
            properties: ['format' => $format, 'source' => 'higher_education_grid', 'students' => count($data['students']), 'questions' => count($data['items']), 'comments' => $withComments],
        );

        // Nome fixo mais a data: nada do que o docente escreveu entra no cabeçalho.
        $name = 'ensino-superior-grelha-'.CarbonImmutable::now(config('app.timezone'))->format('Ymd').".{$format}";

        return response($format === 'csv' ? $writer->csv($data) : $writer->xlsx($data), 200, [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    private function commentsEnabled(): bool
    {
        return (bool) config('lapis.higher_education.grid_comments');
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
