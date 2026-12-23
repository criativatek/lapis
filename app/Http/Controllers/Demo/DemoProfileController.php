<?php

namespace App\Http\Controllers\Demo;

use App\Actions\Demo\CreateProfileFromDemo;
use App\Http\Controllers\Controller;
use App\Http\Requests\Demo\StoreProfileFromDemoRequest;
use App\Models\AcademicYear;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * «Usar este perfil como ponto de partida» (D13): cria UM perfil real, em
 * rascunho, com a estrutura do exemplo, e leva à edição desse perfil.
 *
 * É a única escrita da demonstração, e escreve só por pedido explícito (POST
 * com confirmação). A autorização (Policy de criação de perfis) e a validação
 * do destino estão no Form Request; o caso de uso, na Action.
 */
class DemoProfileController extends Controller
{
    public function store(StoreProfileFromDemoRequest $request, CreateProfileFromDemo $createProfile): RedirectResponse
    {
        /** @var User $teacher */
        $teacher = $request->user();
        $gradeLevel = $request->validated('grade_level');

        $profile = $createProfile->create(
            $teacher,
            strval($request->validated('name')),
            AcademicYear::query()->whereKey(intval($request->validated('academic_year_id')))->firstOrFail(),
            Subject::query()->whereKey(intval($request->validated('subject_id')))->firstOrFail(),
            is_string($gradeLevel) ? $gradeLevel : null,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Perfil criado em rascunho. Nada da turma fictícia foi copiado.')]);

        return to_route('assessment-profiles.edit', $profile);
    }
}
