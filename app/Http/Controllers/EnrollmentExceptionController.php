<?php

namespace App\Http\Controllers;

use App\Actions\Enrollments\AuthorizeLateAssessment;
use App\Actions\Enrollments\ReactivateEnrollment;
use App\Actions\Enrollments\RecordEnrollmentExitDate;
use App\Actions\Enrollments\RevokeLateAssessment;
use App\Http\Requests\GrantEnrollmentExceptionRequest;
use App\Http\Requests\RecordEnrollmentExitDateRequest;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Enrollments\FormerStudentsPayload;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * As autorizações excecionais sobre uma inscrição que já não está ativa (E09):
 * lançar avaliações após a saída, reativar a inscrição, e registar a data de
 * saída. Todas passam pela mesma porta — `grantEnrollmentExceptions` — que
 * numa organização pessoal é quem leciona a turma e numa instituição é o
 * responsável da organização.
 */
class EnrollmentExceptionController extends Controller
{
    /**
     * The page of the head of an institution for the exceptions of a class they
     * do not necessarily teach. It shows ONLY what is needed to decide: the
     * class label, the former students with their state, exit date and current
     * authorization, and the history of exceptions. No scores, no
     * classifications, no records, no notes.
     *
     * Props, exactly (the Vue page is written against this list and the tests
     * compare the keys for equality): schoolClass {ulid, label, subject,
     * academic_year}, formerStudents, history.
     */
    public function index(SchoolClass $class, FormerStudentsPayload $payload): Response
    {
        Gate::authorize('grantEnrollmentExceptions', $class);

        // A personal account has no head to speak of: its teacher uses the
        // class page. Nothing here to find.
        abort_if($class->organization->isPersonal(), 404);

        return Inertia::render('classes/EnrollmentExceptions', [
            'schoolClass' => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject?->name,
                'academic_year' => $class->academicYear->label,
            ],
            'formerStudents' => $payload->students($class),
            'history' => $payload->history($class),
        ]);
    }

    public function authorizeLateAssessment(GrantEnrollmentExceptionRequest $request, SchoolClass $class, Enrollment $enrollment, AuthorizeLateAssessment $action): RedirectResponse
    {
        $this->guard($class, $enrollment);

        $action->execute($enrollment, $this->user($request), $request->validated('reason'));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Avaliações após a saída autorizadas para este aluno.']);

        return back();
    }

    public function revokeLateAssessment(Request $request, SchoolClass $class, Enrollment $enrollment, RevokeLateAssessment $action): RedirectResponse
    {
        $this->guard($class, $enrollment);

        $action->execute($enrollment, $this->user($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Autorização retirada.']);

        return back();
    }

    public function reactivate(GrantEnrollmentExceptionRequest $request, SchoolClass $class, Enrollment $enrollment, ReactivateEnrollment $action): RedirectResponse
    {
        $this->guard($class, $enrollment);

        // A plan-limit refusal is a ValidationException: it comes back as a
        // readable error under `limit`, never a 500.
        $action->execute($enrollment, $this->user($request), $request->validated('reason'));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Inscrição reativada.']);

        return back();
    }

    public function recordExitDate(RecordEnrollmentExitDateRequest $request, SchoolClass $class, Enrollment $enrollment, RecordEnrollmentExitDate $action): RedirectResponse
    {
        $this->guard($class, $enrollment);

        $action->execute($enrollment, $this->user($request), CarbonImmutable::parse($request->validated('left_on')));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Data de saída registada.']);

        return back();
    }

    /**
     * The enrollment resolves within the tenant already (global scope); this is
     * what stops a valid ulid from another of the teacher's own classes.
     */
    protected function guard(SchoolClass $class, Enrollment $enrollment): void
    {
        Gate::authorize('grantEnrollmentExceptions', $class);

        abort_unless($enrollment->class_id === $class->id, 404);
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
