<?php

namespace App\Http\Controllers;

use App\Http\Requests\HigherEducation\ConfirmStudentListRequest;
use App\Http\Requests\HigherEducation\PreviewStudentListRequest;
use App\Models\EducationLevel;
use App\Models\SchoolClass;
use App\Services\HigherEducation\StudentList\StudentListImport;
use App\Services\HigherEducation\StudentList\StudentListImportStale;
use App\Services\HigherEducation\StudentList\StudentListTooLarge;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Importar estudantes por colar uma lista (Ensino Superior). As duas ações
 * respondem em JSON: o texto colado vive só no pedido, nunca na sessão nem num
 * redirecionamento com os dados reenviados.
 */
class HigherEducationStudentImportController extends Controller
{
    public function preview(PreviewStudentListRequest $request, SchoolClass $class, StudentListImport $import): JsonResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');

        try {
            $preview = $import->preview($class, $request->user(), $request->pastedText(), $request->columnRoles(), $request->firstRowIsHeader(), $request->decisions());
        } catch (StudentListTooLarge|InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['text' => $exception->getMessage()]);
        }

        return response()->json($preview);
    }

    public function confirm(ConfirmStudentListRequest $request, SchoolClass $class, StudentListImport $import): JsonResponse
    {
        $this->authorizeHigherClass($class, 'manageAssessmentMoments');

        try {
            $result = $import->confirm(
                $class,
                $request->user(),
                $request->pastedText(),
                $request->columnRoles(),
                $request->firstRowIsHeader(),
                $request->decisions(),
                $request->validated('operation'),
                $request->validated('fingerprint'),
            );
        } catch (StudentListTooLarge|InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['text' => $exception->getMessage()]);
        } catch (StudentListImportStale $stale) {
            return response()->json(['message' => $stale->getMessage(), 'preview' => $stale->preview], 409);
        }

        return response()->json($result);
    }

    private function authorizeHigherClass(SchoolClass $class, string $ability): void
    {
        abort_unless($class->academicYear()->where('education_level', EducationLevel::Higher)->exists(), 404);
        Gate::authorize($ability, $class);
    }
}
