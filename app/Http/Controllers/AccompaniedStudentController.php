<?php

namespace App\Http\Controllers;

use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\Student;
use App\Models\User;
use App\Services\Accompaniment\AccompaniedStudentPayload;
use App\Services\Audit\AuditLog;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A ficha contextualizada de um aluno acompanhado (E13, D6): só para quem o
 * acompanha hoje (StudentPolicy::viewAccompanied → 404 para todos os outros, o
 * responsável da organização incluído). Lê o que a StudentReadingTable permite e
 * nada mais; quando quem lê leciona também uma turma do aluno, aponta para a
 * «Evolução do aluno» dessa turma em vez de a repetir.
 *
 * O TÍTULO DA PÁGINA É GENÉRICO: o nome do aluno nunca vai para o título (que é
 * partilhado com os registos e o histórico do navegador).
 */
class AccompaniedStudentController extends Controller
{
    public function __construct(
        protected StudentAccess $access,
        protected AccompaniedStudentPayload $payload,
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
    ) {}

    public function show(Request $request, Student $student): Response
    {
        Gate::authorize('viewAccompanied', $student);

        /** @var User $user */
        $user = $request->user();
        $own = $this->access->currentAccompaniment($user, $student);

        abort_if($own === null, 404);

        $this->recordOpening($user, $student);

        return Inertia::render('accompaniment/Student', $this->payload->for($student, $user, $own) + [
            'area' => [
                'organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()]),
            ],
        ]);
    }

    /**
     * UM evento proporcionado de acesso: abrir a ficha de um aluno acompanhado
     * pela via do acompanhamento, no máximo uma vez por utilizador, aluno e dia.
     * Sem texto nem nomes — só quem, o quê e quando.
     */
    private function recordOpening(User $user, Student $student): void
    {
        $alreadyToday = AuditEvent::query()
            ->where('event', 'accompaniment.student_opened')
            ->where('causer_id', $user->getKey())
            ->where('subject_type', 'Student')
            ->where('subject_id', $student->getKey())
            ->where('created_at', '>=', now()->startOfDay())
            ->exists();

        if ($alreadyToday) {
            return;
        }

        $this->audit->record(
            'accompaniment.student_opened',
            $student,
            causer: $user,
            summary: __('Ficha de aluno acompanhado aberta.'),
        );
    }
}
