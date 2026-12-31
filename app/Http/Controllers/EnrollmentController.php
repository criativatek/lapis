<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\EnrollmentHistory;
use App\Services\StudentEnrollmentService;
use App\Services\Students\PossibleStudents;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class EnrollmentController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(protected StudentEnrollmentService $service, protected AuditLog $audit) {}

    /**
     * «JÁ EXISTE UM ALUNO PARECIDO?» — os candidatos para o nome que se vai
     * inscrever, dentro do âmbito de quem pergunta (PossibleStudents). POST, para
     * o nome de um aluno nunca ir no URL.
     */
    public function possibleStudents(Request $request, SchoolClass $class, PossibleStudents $possible): JsonResponse
    {
        Gate::authorize('manageRoster', $class);

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'school_number' => ['nullable', 'string', 'max:64'],
        ]);

        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'data' => $possible->candidates($user, $data['name'] ?? null, $data['school_number'] ?? null, null, $class),
        ]);
    }

    public function store(Request $request, SchoolClass $class, UsageRecorder $usage, PossibleStudents $possible): RedirectResponse
    {
        // Numa sessão de suporte não se cria nenhum aluno: a pesquisa de parecidos não mostra os que
        // só existem pela Educação Especial e Inclusão, e criaria um duplicado sem aviso.
        $this->refuseDuringImpersonation($request);
        // Enrolling a student is editing the class's roster.
        Gate::authorize('manageRoster', $class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'class_number' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'enrolled_on' => ['nullable', 'date'],
            'school_number' => ['nullable', 'string', 'max:64'],
            // «É outro aluno: criar novo» — o professor viu os parecidos e decidiu.
            'confirm_new' => ['nullable', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $confirmed = $request->boolean('confirm_new');

        $enrollment = DB::transaction(function () use ($class, $user, $data, $confirmed, $possible): ?Enrollment {
            // Use the same organization lock as enrollment creation, before reading
            // the candidate pool. A second unconfirmed request can then see a
            // newly committed student within its existing access scope.
            Organization::query()->whereKey($class->organization_id)->lockForUpdate()->firstOrFail();

            if (! $confirmed && $possible->candidates($user, $data['name'], $data['school_number'] ?? null, null, $class, refresh: true) !== []) {
                return null;
            }

            return $this->service->enrollNew($class, [
                'name' => $data['name'],
                'class_number' => $data['class_number'] ?? null,
                'enrolled_on' => $data['enrolled_on'] ?? null,
                'school_number' => $data['school_number'] ?? null,
            ]);
        });

        if ($enrollment === null) {
            // No names in session errors; the existing scoped endpoint shows the candidates.
            return back()->withErrors(['possible_duplicates' => 'Já existe um aluno parecido.']);
        }

        $this->audit->record(
            'enrollment.created',
            $enrollment,
            $request->user(),
            "Aluno inscrito — {$class->label}.",
            [
                'class_id' => $class->id,
                'enrollment_id' => $enrollment->id,
                'student_id' => $enrollment->student_id,
                // enrollNew() always creates a brand-new Student for this
                // enrollment — a single event covers both writes rather than
                // a separate student.created (§ instructions).
                'student_created' => true,
            ],
        );

        $usage->action(UsageEventType::StudentsAdded, $enrollment);

        return back();
    }

    /**
     * The class's N.os de processo, saved together.
     *
     * The school's own identifiers for its students, which arrive with a
     * Relação de Turma when there is one and otherwise have to be typed. Whole
     * class at once because that is how a teacher has them: a column, in roll
     * order, in front of them.
     *
     * NEVER VALIDATED AS A NUMBER. Leading zeros identify people, and plenty of
     * schools use letters — «max:64» and «string» is the whole of it. An empty
     * field means the student has none recorded, which is a real state and the
     * one every hand-typed class starts in.
     */
    public function updateProcessNumbers(Request $request, SchoolClass $class): RedirectResponse
    {
        Gate::authorize('manageRoster', $class);

        $data = $request->validate([
            'numbers' => ['array'],
            'numbers.*.enrollment_ulid' => ['required', 'string'],
            'numbers.*.process_number' => ['nullable', 'string', 'max:64'],
        ]);

        $saved = 0;

        foreach ($data['numbers'] ?? [] as $row) {
            // Resolved THROUGH this class: an ulid from another class — or
            // another organization, which the tenant scope already hides —
            // finds nothing and is skipped, never written.
            $enrollment = $class->enrollments()->where('ulid', $row['enrollment_ulid'])->first();

            if ($enrollment === null) {
                continue;
            }

            $this->service->setProcessNumber($enrollment, $row['process_number'] ?? null);
            $saved++;
        }

        if ($saved > 0) {
            $this->audit->record(
                'enrollment.process_numbers_updated',
                $class,
                $request->user(),
                "N.º de processo atualizado — {$class->label}.",
                ['class_id' => $class->id, 'count' => $saved],
            );
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "N.º de processo guardado para {$saved} aluno(s)."]);

        return back();
    }

    /**
     * Corrects a student's basic data in place. Same authorization as enrolling
     * one — editing the roster — and the same field rules, so a name accepted on
     * creation stays acceptable on correction.
     */
    public function update(Request $request, SchoolClass $class, Enrollment $enrollment): RedirectResponse
    {
        Gate::authorize('manageRoster', $class);

        // The enrollment resolves within the tenant already (global scope), so
        // this is what stops a valid ulid from another of my own classes.
        abort_unless($enrollment->class_id === $class->id, 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'class_number' => ['nullable', 'integer', 'min:1', 'max:65535'],
            // Mirrors enrollments_class_student_date_unique — the composite
            // (class_id, student_id, enrolled_on), not a bare unique on the
            // date: classmates share an entry date all the time. Only the same
            // student's OTHER enrollment in the SAME class clashes, which is the
            // re-entry case the date is in the key for.
            //
            // whereDate, not a plain where: enrolled_on is a date column but
            // Eloquent stores it as "Y-m-d 00:00:00", so comparing it against
            // the request's "Y-m-d" string never matches and the clash reaches
            // the database as a 500 instead of a validation message.
            'enrolled_on' => [
                'bail',
                'required',
                'date',
                function (string $attribute, mixed $value, Closure $fail) use ($class, $enrollment): void {
                    $clashes = Enrollment::where('class_id', $class->id)
                        ->where('student_id', $enrollment->student_id)
                        ->whereKeyNot($enrollment->getKey())
                        ->whereDate('enrolled_on', $value)
                        ->exists();

                    if ($clashes) {
                        $fail('Este aluno já tem uma inscrição nesta turma com esta data de entrada.');
                    }
                },
            ],
        ]);

        $this->service->updateExisting($enrollment, $data);

        $this->audit->record(
            'enrollment.updated',
            $enrollment,
            $request->user(),
            "Dados do aluno corrigidos — {$class->label}.",
            ['class_id' => $class->id, 'enrollment_id' => $enrollment->id],
        );

        return back();
    }

    /**
     * Remove uma inscrição enganada — e SÓ uma inscrição enganada.
     *
     * A pergunta é feita ANTES do DELETE, e não apanhada depois. Todas as
     * chaves estrangeiras que chegam a `enrollments` são RESTRICT de propósito
     * (§13.3): a base de dados recusava, a recusa subia como QueryException e o
     * professor via um erro genérico — em produção, três vezes seguidas, porque
     * nada lhe dizia porquê. Uma restrição relacional legítima é uma condição
     * de negócio conhecida, não uma avaria, e `EnrollmentHistory` sabe
     * antecipá-la; apanhar a QueryException a jusante trataria as duas como a
     * mesma coisa e continuaria a esconder a razão.
     *
     * O QUE EXISTE FICA. Nada é apagado em cascata e nada é reescrito: a
     * inscrição bloqueada continua exatamente como estava, com a sua história
     * inteira, e o professor recebe uma frase que diz o que lá está.
     *
     * A ÚNICA COISA QUE SAI COM A INSCRIÇÃO — quando ela sai, isto é, quando
     * não há história nenhuma a proteger — são as pertenças a grupos do
     * horário, que são arrumação organizativa e não sobrevivem à inscrição.
     * A razão por extenso está em EnrollmentHistory::CLEARED_WITH_ENROLLMENT.
     *
     * A INSCRIÇÃO É RESOLVIDA AQUI, E NÃO PELO BINDING IMPLÍCITO DA ROTA.
     * `enrollments` não tem soft delete — de propósito: uma inscrição enganada
     * apagada some mesmo. Só que isso torna o ULID irresolúvel no instante
     * seguinte, e o binding implícito responde a isso com um 404 cru, dentro
     * do modal de erro do Inertia. Foi o que aconteceu em produção: o botão
     * não se desativa enquanto o pedido está a caminho, o primeiro clique
     * apagou o aluno, e o segundo — no mesmo botão, ou num separador aberto há
     * uma hora — mostrou «404 Not Found» a quem tinha acabado de fazer
     * exatamente o que queria. Remover duas vezes o mesmo aluno não é um erro
     * do professor nem um endereço inválido: é a mesma frase legível que a
     * 0.138.2 deu à recusa por história, e o estado final é o pretendido.
     *
     * O 404 fica para o que continua a ser: um ULID que pertence a OUTRA turma
     * desta organização. Aí não há nada de benigno a explicar — a resposta não
     * confirma que aquela inscrição existe, e os dois testes de isolamento da
     * 0.138.2 continuam a exigi-lo (ADR-0002).
     */
    public function destroy(Request $request, SchoolClass $class, string $enrollment, EnrollmentHistory $history): RedirectResponse
    {
        Gate::authorize('manageRoster', $class);

        $onTheRoll = $class->enrollments()->where('ulid', $enrollment)->first();

        if ($onTheRoll === null) {
            // Existe, mas noutra turma: 404, como sempre.
            abort_if(Enrollment::where('ulid', $enrollment)->exists(), 404);

            // Não existe em lado nenhum desta organização. Já não está aqui —
            // que é precisamente o que o professor pediu.
            Inertia::flash('toast', [
                'type' => 'success',
                'message' => 'Este aluno já não está nesta turma.',
            ]);

            return back();
        }

        $blocking = $history->blocking($onTheRoll);

        if ($blocking !== []) {
            // Um redirecionamento normal, como qualquer outra recusa desta
            // aplicação — NÃO um código de estado escolhido a dedo. O 409 seria
            // a semântica HTTP certa e é exatamente por isso que não se usa: o
            // Inertia reserva-o para dizer ao cliente que a versão dos assets
            // mudou, e devolvê-lo aqui faria a página recarregar por inteiro em
            // vez de mostrar a mensagem. O professor fica onde estava, com o
            // aluno ainda na pauta.
            Inertia::flash('toast', [
                'type' => 'error',
                // «este aluno» quando não há identidade — e não o marcador
                // «(sem identidade)» do ecrã, que numa frase não se leria.
                'message' => $history->explain($onTheRoll->student->identity->display_name ?? 'este aluno', $blocking),
            ]);

            return back();
        }

        // O QUE SÓ SAI COM CONFIRMAÇÃO. `blocking()` já recusou o que prende o
        // aluno; o que resta aqui é texto do professor que não prende, mas
        // também não se apaga sem ele o saber. `boolean()` lê corpo e query
        // string, que é onde o Inertia põe os dados de um DELETE.
        $needsConfirmation = $history->needsConfirmation($onTheRoll);

        // SESSÃO DE SUPORTE TÉCNICO: quem dá suporte não confirma, pelo professor, que se apague
        // texto que ele escreveu sobre a criança (comentários, exceções à aplicação de adaptações). Recusa antes
        // de qualquer efeito, sempre que a remoção apagaria essa história ou o pedido traz a
        // confirmação. Remover um aluno acrescentado por engano, sem história, continua possível.
        if ($needsConfirmation !== [] || $request->boolean('confirm_discard')) {
            $this->refuseDuringImpersonation($request);
        }

        if ($needsConfirmation !== [] && ! $request->boolean('confirm_discard')) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => ($onTheRoll->student->identity->display_name ?? 'este aluno')
                    .' tem '.implode(' e ', $needsConfirmation).'. Confirme a remoção para as apagar.',
            ]);

            return back();
        }

        // O que acompanha a inscrição sai com ela, e na mesma transação: as
        // pertenças a grupos do horário são arrumação organizativa e não
        // história pedagógica (§ EnrollmentHistory::CLEARED_WITH_ENROLLMENT).
        // Chegar aqui já significa que `blocking()` respondeu vazio — não há
        // uma única avaliação, evidência ou classificação a proteger.
        $enrollmentId = $onTheRoll->id;
        $studentId = $onTheRoll->student_id;

        $discardedComments = 0;

        $late = DB::transaction(function () use ($onTheRoll, $history, $needsConfirmation, &$discardedComments): array {
            // A pergunta que decide é feita com a inscrição bloqueada: entre a primeira e aqui pode ter
            // sido lançada uma avaliação noutra janela.
            Enrollment::query()->whereKey($onTheRoll->getKey())->lockForUpdate()->first();
            $late = $history->blocking($onTheRoll);
            if ($late !== []) {
                return $late;
            }

            if ($needsConfirmation !== []) {
                $discardedComments = $history->clearConfirmed($onTheRoll);
            }

            $history->clearAccompanying($onTheRoll);
            $onTheRoll->delete();

            return [];
        });

        if ($late !== []) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $history->explain($onTheRoll->student->identity->display_name ?? 'este aluno', $late),
            ]);

            return back();
        }

        $this->audit->record(
            'enrollment.removed',
            $onTheRoll,
            $request->user(),
            "Aluno removido — {$class->label}.",
            [
                'class_id' => $class->id,
                'enrollment_id' => $enrollmentId,
                'student_id' => $studentId,
                // enrollments has no soft delete (§ EnrollmentController
                // docblock above): this is always a real, hard removal —
                // reached only once EnrollmentHistory::blocking() found no
                // history at all to protect.
                'mode' => 'deleted',
                // Só a contagem — nunca o texto dos comentários.
                'discarded_comments' => $discardedComments,
            ],
        );

        return back();
    }
}
