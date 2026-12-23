<?php

namespace App\Http\Controllers;

use App\Actions\Accompaniments\SavePedagogicalProfile;
use App\Http\Requests\Accompaniment\SavePedagogicalProfileRequest;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Student;
use App\Models\User;
use App\Services\Accompaniment\PedagogicalProfileReader;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Entitlements\Entitlements;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O PERFIL PEDAGÓGICO do aluno (E13, contributo 1, decisão 5; docs/domain-model.md §10.20):
 * o formulário — interesses, potencialidades e atividades externas — e a gravação.
 *
 * A MESMA PORTA para ler e escrever (StudentPolicy::keepPedagogicalProfile): quem tem HOJE
 * uma relação com o aluno — leciona uma turma atual dele sem ser como observador, ou
 * acompanha-o hoje. 404 a todos os outros. Vive na área do acompanhamento (módulo
 * `accompaniment`); um professor da turma chega aqui pela «Evolução do aluno», quem
 * acompanha pela ficha do aluno.
 *
 * O TÍTULO DA PÁGINA É GENÉRICO: o nome do aluno nunca vai para o título.
 */
class StudentPedagogicalProfileController extends Controller
{
    public function __construct(
        protected StudentAccess $access,
        protected PedagogicalProfileReader $reader,
        protected Entitlements $entitlements,
    ) {}

    public function edit(Request $request, Student $student): Response
    {
        Gate::authorize('keepPedagogicalProfile', $student);

        /** @var User $user */
        $user = $request->user();
        $student->loadMissing('identity');

        return Inertia::render('accompaniment/PedagogicalProfile', [
            'student' => [
                'ulid' => $student->ulid,
                'identification' => $student->identificationLabel(),
            ],
            'profile' => $this->reader->payload($student, $user),
            'backHref' => $this->backHref($user, $student),
            'maxActivities' => SavePedagogicalProfileRequest::MAX_ACTIVITIES,
        ]);
    }

    public function update(SavePedagogicalProfileRequest $request, Student $student, SavePedagogicalProfile $save): RedirectResponse
    {
        abort_if($request->session()->has('impersonator_id'), 403, __('Não é possível realizar esta ação durante uma sessão de suporte.'));

        /** @var User $user */
        $user = $request->user();

        /** @var array{interests?: string|null, strengths?: string|null, activities?: list<array<string, mixed>>|null, lock_version: int} $validated */
        $validated = $request->validated();
        $saved = $save->save($student, $user, $validated);

        Inertia::flash('toast', ['type' => 'success', 'message' => $saved === null ? 'Sem alterações a guardar.' : 'Perfil pedagógico guardado.']);

        return redirect($this->backHref($user, $student));
    }

    /**
     * Para onde voltar: a ficha, para quem acompanha hoje o aluno; senão a «Evolução do aluno»
     * da primeira turma atual que quem escreve leciona (com o módulo legível); senão o
     * próprio formulário.
     */
    private function backHref(User $user, Student $student): string
    {
        if ($this->access->currentAccompaniment($user, $student) !== null) {
            return "/acompanhamento/alunos/{$student->ulid}";
        }

        if ($this->entitlements->allows('student_progress')) {
            $enrollment = Enrollment::query()
                ->inSchool()
                ->where('student_id', $student->getKey())
                ->where('status', EnrollmentStatus::Active)
                ->whereHas('schoolClass', fn (Builder $classes) => $classes
                    ->whereNull('archived_at')
                    ->whereHas('teachers', fn (Builder $teachers) => $teachers
                        ->whereKey($user->getKey())
                        ->where('class_teachers.role', '!=', 'observer')))
                ->with('schoolClass:id,ulid')
                ->orderBy('id')
                ->first();

            if ($enrollment !== null) {
                return "/classes/{$enrollment->schoolClass->ulid}/evolucao/{$enrollment->ulid}";
            }
        }

        return "/acompanhamento/alunos/{$student->ulid}/perfil";
    }
}
