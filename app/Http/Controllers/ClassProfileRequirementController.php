<?php

namespace App\Http\Controllers;

use App\Actions\AssessmentProfiles\DescribeProfileRequirement;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A resolução «falta o perfil de avaliação» lida fora do formulário do elemento:
 * pelas faixas «sem perfil» da Pauta, dos Resultados e das Classificações, e pela
 * faixa de regresso que acompanha o professor enquanto prepara o perfil.
 *
 * Só leitura. Quem vê a turma pode saber o que lhe falta; o que cada um pode
 * FAZER vem nas permissões da resposta, perguntadas às policies de sempre.
 */
class ClassProfileRequirementController extends Controller
{
    public function show(Request $request, SchoolClass $class, DescribeProfileRequirement $describe): JsonResponse
    {
        Gate::authorize('view', $class);

        /** @var User $user */
        $user = $request->user();

        return response()->json($describe->handle($class, $user));
    }
}
