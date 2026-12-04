<?php

namespace App\Http\Controllers;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Services\Assessment\Moments\CompareAssessmentMoments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Comparar a evolução entre momentos consolidados — só leitura.
 *
 * UM CONTROLADOR PRÓPRIO, SEM O MOTOR DE CÁLCULO, como o do histórico: a regra
 * de que um momento guardado se LÊ e nunca se recalcula fica estrutural, porque
 * o cálculo não está à mão. Não escreve nada.
 */
class EvaluationSheetCompareController extends Controller
{
    public function __construct(
        protected CompareAssessmentMoments $comparison,
    ) {}

    public function show(Request $request, SchoolClass $class): Response
    {
        Gate::authorize('view', $class);

        $validated = $request->validate([
            'momentos' => ['nullable', 'array', 'max:20'],
            'momentos.*' => ['string', 'size:26'],
            'leitura' => ['nullable', 'string', 'in:accumulated,period'],
            'aluno' => ['nullable', 'string', 'size:26'],
        ]);

        // Um aluno de outra turma não é desta turma para abrir, mesmo dentro da organização.
        $student = isset($validated['aluno'])
            ? Enrollment::query()->where('class_id', $class->id)->where('ulid', $validated['aluno'])->firstOrFail()
            : null;

        $selection = isset($validated['momentos']) ? array_values($validated['momentos']) : null;
        $reading = $validated['leitura'] ?? CompareAssessmentMoments::ACCUMULATED;

        return Inertia::render('evaluation-sheets/Compare', [
            'schoolClass' => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
            ],
            'filters' => [
                'momentos' => $selection,
                'leitura' => $reading,
                'aluno' => $student?->ulid,
            ],
            'comparison' => $this->comparison->for($class, $selection, $reading, $student),
        ]);
    }
}
