<?php

namespace App\Http\Controllers;

use App\Models\Intervention;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Interventions\MeasureDomainComparison;
use App\Services\Interventions\MeasureReviewContext;
use App\Services\Interventions\SinceMeasureStarted;
use App\Support\Accompaniment\StudentMeasureAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * «Desde o início desta medida», pedida quando alguém a abre (SinceMeasureStarted). JSON e a
 * pedido, como a decomposição do acumulado: a lista tem até duzentas medidas e cada elemento
 * pede o cálculo da turma.
 *
 * Duas portas, as de sempre: a medida da turma a quem a leciona (SchoolClassPolicy::view;
 * ancorada no aluno → 404); a do acompanhamento a quem acompanha hoje o aluno
 * (StudentMeasureAccess::mayRead; 404 aos outros e às medidas da turma).
 */
class MeasureMonitoringController extends Controller
{
    public function __construct(private readonly SinceMeasureStarted $reading) {}

    public function forClass(Intervention $intervention): JsonResponse
    {
        return $this->respond($this->reading->forClassMeasure($intervention, $this->classOfMeasure($intervention)));
    }

    public function forAccompaniment(Request $request, Intervention $intervention, StudentMeasureAccess $access): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($intervention->isStudentAnchored() && $access->mayRead($user, $intervention), 404);

        return $this->respond($this->reading->forAnchoredMeasure($intervention, $user));
    }

    /**
     * «Antes e depois» (E17, P3): só numa medida da turma com leitura guardada, para quem a pode
     * comparar (MeasureDomainComparison); senão 404.
     */
    public function comparison(Intervention $intervention, MeasureDomainComparison $comparison): JsonResponse
    {
        $payload = $comparison->for($intervention, $this->classOfMeasure($intervention));
        abort_if($payload === null, 404);

        return $this->respond($payload);
    }

    /** O que se mostra ao lado de uma revisão (E17, P5). */
    public function reviewContext(Request $request, Intervention $intervention, MeasureReviewContext $context): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond($context->forClassMeasure($intervention, $this->classOfMeasure($intervention), $user));
    }

    public function reviewContextForAccompaniment(Request $request, Intervention $intervention, StudentMeasureAccess $access, MeasureReviewContext $context): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($intervention->isStudentAnchored() && $access->mayRead($user, $intervention), 404);

        return $this->respond($context->forAnchoredMeasure($intervention, $user));
    }

    private function classOfMeasure(Intervention $intervention): SchoolClass
    {
        $class = $intervention->schoolClass;
        abort_if($intervention->isStudentAnchored() || ! $class instanceof SchoolClass, 404);
        Gate::authorize('view', $class);

        return $class;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function respond(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'no-store, private');
    }
}
