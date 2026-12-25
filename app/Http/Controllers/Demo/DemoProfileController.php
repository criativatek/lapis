<?php

namespace App\Http\Controllers\Demo;

use App\Actions\Demo\CreateProfileFromDemo;
use App\Http\Controllers\Controller;
use App\Http\Requests\Demo\StoreProfileFromDemoRequest;
use App\Models\AcademicYear;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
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

        try {
            $profile = $createProfile->create(
                $teacher,
                strval($request->validated('name')),
                AcademicYear::query()->whereKey(intval($request->validated('academic_year_id')))->firstOrFail(),
                Subject::query()->whereKey(intval($request->validated('subject_id')))->firstOrFail(),
                is_string($gradeLevel) ? $gradeLevel : null,
            );
        } catch (UniqueConstraintViolationException $exception) {
            // O índice único do perfil (ano, disciplina e nome, com a colação da base
            // de dados — e também os perfis eliminados) recusou o nome que a validação
            // deixou passar, ou outro pedido igual chegou primeiro. A transação do
            // ProfileBuilder foi revertida: nada ficou criado.
            if (! str_contains($exception->getMessage(), 'assessment_profiles')) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'name' => __('Já existe um perfil com um nome equivalente neste ano letivo e nesta disciplina (sem contar maiúsculas nem acentos), mesmo que já tenha sido eliminado. Escolha outro nome: nada foi criado.'),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Perfil criado em rascunho. Nada da turma fictícia foi copiado.')]);

        return to_route('assessment-profiles.edit', $profile);
    }
}
