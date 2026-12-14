<?php

namespace App\Http\Controllers;

use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Classes\ReusableStudents;
use App\Services\Classes\StudentAlreadyEnrolled;
use App\Services\StudentEnrollmentService;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * «Adicionar aluno existente» — em qualquer turma que não esteja arquivada.
 *
 * Um aluno tem uma identidade única na organização: quem já existe (de uma
 * turma do professor, que ele acompanha hoje ou, numa conta pessoal, da sua
 * conta) inscreve-se, não se cria de novo.
 *
 * A PESQUISA NÃO É A AUTORIZAÇÃO. O ULID que o browser devolve é verificado de
 * novo, do zero, por ReusableStudents::findEverywhere(): um ULID de outra
 * organização, de uma turma de um colega ou forjado à mão recebe a mesma
 * resposta que um que não existe.
 *
 * A DATA DE ENTRADA. Numa turma de apoio é hoje (limitada ao ano letivo); numa
 * turma regular é a que o professor escreveu na inscrição manual e, sem ela, o
 * início do ano — o comportamento de sempre desse formulário. Quando o pedido
 * traz o n.º na turma e a data (o diálogo «Já existe um aluno parecido»), são
 * esses que ficam.
 */
class SupportClassStudentController extends Controller
{
    public function __construct(
        protected ReusableStudents $students,
        protected StudentEnrollmentService $service,
        protected CurrentOrganization $currentOrganization,
        protected AuditLog $audit,
    ) {}

    public function search(Request $request, SchoolClass $class): JsonResponse
    {
        Gate::authorize('manageRoster', $class);

        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json([
            'data' => $this->students->searchEverywhere($class, $this->user($request), (string) ($data['q'] ?? '')),
        ]);
    }

    public function store(Request $request, SchoolClass $class, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('manageRoster', $class);

        $data = $request->validate([
            'student_ulid' => ['required', 'string', 'max:26'],
            'class_number' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'enrolled_on' => ['nullable', 'date'],
        ]);

        $student = $this->students->findEverywhere($class, $this->user($request), $data['student_ulid']);

        if ($student === null) {
            return back()->withErrors(['student_ulid' => 'Aluno não encontrado nas suas turmas deste ano letivo.']);
        }

        try {
            // A DATA DE ENTRADA É HOJE, não o início do ano. Um aluno que
            // começa o apoio em dezembro não esteve lá em outubro: com a data
            // de setembro, os instrumentos e as aulas anteriores passariam a
            // contar-lhe (§11.4). Limitada ao ano letivo da turma, e corrigível
            // depois em «Corrigir dados», como qualquer outra inscrição.
            $enrollment = $this->service->enrollExisting($class, $student, $data['enrolled_on'] ?? $this->entryDateFor($class));
        } catch (StudentAlreadyEnrolled $refusal) {
            return back()->withErrors(['student_ulid' => $refusal->getMessage()]);
        }

        // O n.º na turma que o professor escreveu fica na inscrição acabada de
        // criar; o aluno e a sua identidade não são tocados.
        if (isset($data['class_number'])) {
            $enrollment->update(['class_number' => $data['class_number']]);
        }

        if ($class->is_support_class) {
            $this->audit->record(
                'enrollment.support_reused',
                $enrollment,
                $this->user($request),
                "Aluno existente adicionado à turma de apoio — {$class->label}.",
                ['class_id' => $class->id, 'enrollment_id' => $enrollment->id, 'count' => 1],
            );
        } else {
            // O mesmo evento da inscrição manual, sem aluno criado: só ids.
            $this->audit->record(
                'enrollment.created',
                $enrollment,
                $this->user($request),
                "Aluno inscrito — {$class->label}.",
                [
                    'class_id' => $class->id,
                    'enrollment_id' => $enrollment->id,
                    'student_id' => $enrollment->student_id,
                    'student_created' => false,
                ],
            );
        }

        $usage->action(UsageEventType::StudentsAdded, $enrollment);

        // SEM TOAST, de propósito: a confirmação é dada no próprio campo de
        // pesquisa (ExistingStudentPicker). No telemóvel o toast caía em cima
        // da lista de resultados e engolia o toque seguinte do professor.
        return back();
    }

    /**
     * Quando entra: numa turma de apoio, hoje (limitado ao ano letivo); numa
     * turma regular, o início do ano — a data que a inscrição manual usa quando
     * ninguém escreve outra.
     */
    protected function entryDateFor(SchoolClass $class): ?string
    {
        if (! $class->is_support_class) {
            return null;
        }

        $today = CarbonImmutable::now($this->currentOrganization->get()->timezone)->startOfDay();
        $year = $class->academicYear;

        return match (true) {
            $today->lessThan($year->starts_on) => $year->starts_on->toDateString(),
            $today->greaterThan($year->ends_on) => $year->ends_on->toDateString(),
            default => $today->toDateString(),
        };
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
