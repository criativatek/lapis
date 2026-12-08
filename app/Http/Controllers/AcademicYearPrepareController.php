<?php

namespace App\Http\Controllers;

use App\Actions\ConfigSharing\AlreadyInTargetYearException;
use App\Actions\ConfigSharing\PrepareAcademicYear;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\User;
use App\Support\Assessment\GradeLevelLabel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Preparar o ano letivo»: uma página opcional e simples para reutilizar, num ano
 * de destino, os perfis disponíveis de outros anos. Não é um assistente: não há
 * passos obrigatórios, e nada se copia além da configuração do perfil. Turmas,
 * alunos, classificações, pontuações, registos, medidas e intervenções ficam de
 * fora, sempre.
 */
class AcademicYearPrepareController extends Controller
{
    public function show(AcademicYear $academicYear, PrepareAcademicYear $prepare): Response
    {
        Gate::authorize('create', AssessmentProfile::class);

        $groups = [];

        foreach ($prepare->candidates($academicYear) as ['profile' => $profile, 'exists' => $exists]) {
            $key = $profile->academicYear->ulid;
            $groups[$key] ??= [
                'year' => ['ulid' => $key, 'label' => $profile->academicYear->label],
                'profiles' => [],
            ];
            $groups[$key]['profiles'][] = [
                'ulid' => $profile->ulid,
                'name' => $profile->name,
                'subject' => $profile->subject->name,
                'grade_levels_label' => GradeLevelLabel::forList(array_values($profile->gradeLevels->pluck('grade_level')->all())),
                'exists' => $exists,
            ];
        }

        return Inertia::render('academic-years/Prepare', [
            'targetYear' => ['ulid' => $academicYear->ulid, 'label' => $academicYear->label],
            'groups' => array_values($groups),
        ]);
    }

    public function store(Request $request, AcademicYear $academicYear, PrepareAcademicYear $prepare): RedirectResponse
    {
        Gate::authorize('create', AssessmentProfile::class);

        $data = $request->validate([
            'profiles' => ['required', 'array', 'min:1'],
            'profiles.*' => ['required', 'string'],
        ], [
            'profiles.required' => __('Escolha pelo menos um perfil para reutilizar.'),
            'profiles.min' => __('Escolha pelo menos um perfil para reutilizar.'),
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $created = $prepare->handle($academicYear, $data['profiles'], $user);
        } catch (AlreadyInTargetYearException $exception) {
            return back()->withErrors(['profiles' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice(
            '{1} Foi reutilizado 1 perfil em :year, em preparação. Reveja-o e torne-o disponível quando estiver pronto.|[2,*] Foram reutilizados :count perfis em :year, em preparação. Reveja-os e torne-os disponíveis quando estiverem prontos.',
            $created,
            ['year' => $academicYear->label],
        )]);

        return to_route('assessment-profiles.index');
    }
}
