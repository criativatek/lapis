<?php

namespace App\Http\Controllers;

use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Classes\ReusableStudents;
use App\Services\Classes\StudentAlreadyEnrolled;
use App\Services\StudentEnrollmentService;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * «Trazer alunos de uma turma anterior» — numa turma normal.
 *
 * O MESMO ALUNO, UMA INSCRIÇÃO NOVA. Cada aluno escolhido é inscrito pelo
 * mesmo caminho das turmas de apoio (`StudentEnrollmentService::enrollExisting`):
 * o Student e a sua identidade são os que já existem — nunca se cria um aluno
 * novo — e só nasce uma inscrição, na turma de destino.
 *
 * O QUE NÃO VIAJA, DE PROPÓSITO. Nada é copiado nem alterado na turma de
 * origem: nem classificações, nem faltas, nem registos pedagógicos, nem
 * medidas, nem objetivos. A turma e as inscrições do ano anterior ficam como
 * estavam (EnrollmentHistory). A continuidade das medidas e dos objetivos faz-se
 * pelos mecanismos de revisão que já existem («Continuar esta medida»).
 *
 * A LISTA NÃO É A AUTORIZAÇÃO. A turma de origem e cada ULID voltam a ser
 * verificados no servidor (ReusableStudents); um ULID de outra turma, de outra
 * organização ou forjado recebe a mesma resposta que um que não existe.
 *
 * NUMA TURMA DE APOIO, 404: essa continua a juntar alunos do mesmo ano pela
 * pesquisa (SupportClassStudentController).
 */
class PreviousClassStudentController extends Controller
{
    public function __construct(
        protected ReusableStudents $students,
        protected StudentEnrollmentService $service,
        protected AuditLog $audit,
    ) {}

    public function index(Request $request, SchoolClass $class, string $source): JsonResponse
    {
        Gate::authorize('manageRoster', $class);
        abort_if($class->is_support_class, 404);

        $origin = $this->students->findPreviousClass($class, $this->user($request), $source);
        abort_if($origin === null, 404);

        return response()->json(['data' => $this->students->previousClassStudents($origin, $class)]);
    }

    public function store(Request $request, SchoolClass $class, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('manageRoster', $class);
        abort_if($class->is_support_class, 404);

        $data = $request->validate([
            'source_class' => ['required', 'string', 'max:26'],
            'student_ulids' => ['required', 'array', 'min:1', 'max:500'],
            'student_ulids.*' => ['required', 'string', 'max:26', 'distinct'],
        ]);

        $origin = $this->students->findPreviousClass($class, $this->user($request), $data['source_class']);

        if ($origin === null) {
            return back()->withErrors(['student_ulids' => 'Turma anterior não encontrada entre as suas turmas.']);
        }

        $found = $this->students->findInPreviousClass($origin, array_values($data['student_ulids']))->keyBy('ulid');

        if ($found->isEmpty()) {
            return back()->withErrors(['student_ulids' => 'Nenhum dos alunos escolhidos está ativo na turma anterior.']);
        }

        $class->loadMissing('academicYear');
        $enrolledOn = $this->service->entryDateFor($class);

        // TUDO OU NADA: se o limite do plano for atingido a meio, nenhum fica
        // inscrito (a exceção sai da transação e é tratada como nas outras
        // inscrições). Quem já estava ativo na turma é saltado, nunca duplicado.
        $enrollments = DB::transaction(function () use ($class, $found, $enrolledOn): array {
            $created = [];

            foreach ($found as $student) {
                try {
                    $created[] = $this->service->enrollExisting($class, $student, $enrolledOn);
                } catch (StudentAlreadyEnrolled) {
                    continue;
                }
            }

            return $created;
        });

        if ($enrollments === []) {
            return back()->withErrors(['student_ulids' => 'Os alunos escolhidos já estão nesta turma.']);
        }

        $count = count($enrollments);

        // SÓ IDS E CONTAGEM — nenhum nome.
        $this->audit->record(
            'enrollment.previous_class_reused',
            $class,
            $this->user($request),
            "Alunos trazidos de uma turma anterior — {$class->label}.",
            [
                'class_id' => $class->id,
                'source_class_id' => $origin->id,
                'enrollment_ids' => array_map(fn ($enrollment) => $enrollment->id, $enrollments),
                'count' => $count,
            ],
        );

        $usage->action(UsageEventType::StudentsAdded, $enrollments[0], $count);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $count === 1 ? '1 aluno adicionado à turma.' : "{$count} alunos adicionados à turma.",
        ]);

        return back();
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
