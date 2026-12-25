<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Requests\StudentNotebook\StoreStudentNotebookEntryRequest;
use App\Http\Requests\StudentNotebook\UpdateStudentNotebookEntryRequest;
use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Student;
use App\Models\StudentNotebookEntry;
use App\Models\StudentNotebookEntryKind;
use App\Models\StudentNotebookScope;
use App\Models\User;
use App\Services\Accompaniment\StudentNotebookReader;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A CADERNETA PEDAGÓGICA do aluno (docs/domain-model.md §10.22): anotações rápidas ancoradas no
 * aluno, com autor, data, contexto e âmbito de partilha.
 *
 * Autorização, em TODAS as operações, antes de qualquer validação (404 em qualquer falha):
 *  - abrir — quem trabalha hoje com o aluno, ou quem lá tem registos seus
 *    (StudentPolicy::openStudentNotebook); o que se lê decide-o StudentNotebookReader::visible;
 *  - escrever um registo novo — quem trabalha hoje com o aluno (StudentPolicy::writeStudentNotebook);
 *  - editar e eliminar — só o autor (StudentNotebookEntryPolicy). Sem relação hoje com o aluno,
 *    o autor só estreita a partilha e elimina.
 * As escritas recusam a impersonação.
 *
 * SEM `audit_events` nem notificações, deliberadamente (como o caderno da turma): a auditoria
 * da organização é lida pelo responsável, e um evento por registo expunha-lhe a existência e o
 * ritmo das anotações sobre um aluno. O TÍTULO DA PÁGINA É GENÉRICO: o nome do aluno nunca vai
 * para o título.
 */
class StudentNotebookController extends Controller
{
    use RefusesDuringImpersonation;

    private const PER_PAGE = 25;

    public function __construct(
        protected StudentAccess $access,
        protected StudentNotebookReader $reader,
        protected Entitlements $entitlements,
        protected CurrentOrganization $currentOrganization,
    ) {}

    public function index(Request $request, Student $student): Response|RedirectResponse
    {
        Gate::authorize('openStudentNotebook', $student);

        $user = $this->user($request);
        $student->loadMissing('identity');
        $writes = $this->access->writesStudentNotebook($user, $student);

        $filters = [
            'tipo' => is_string($request->query('tipo')) ? (string) $request->query('tipo') : '',
            'autor' => is_string($request->query('autor')) ? (string) $request->query('autor') : '',
            'contexto' => is_string($request->query('contexto')) ? (string) $request->query('contexto') : '',
        ];

        $entries = $this->reader->ordered($this->reader->applyFilters($this->reader->visible($student, $user), $filters, $student, $user))
            ->with($this->reader->relations())
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        // Uma página para lá da última (por exemplo, depois de eliminar o último registo da
        // página 3): vai para a última que existe.
        if ($entries->isEmpty() && $entries->currentPage() > 1) {
            return redirect()->route('accompaniment.students.notebook.index', array_filter([
                'student' => $student->ulid,
                ...$filters,
                'page' => $entries->lastPage(),
            ], fn ($value) => $value !== ''));
        }

        $entries->through(fn (StudentNotebookEntry $entry): array => $this->reader->row($entry, $user, $writes));

        return Inertia::render('accompaniment/StudentNotebook', [
            'student' => [
                'ulid' => $student->ulid,
                'identification' => $student->identificationLabel(),
            ],
            'entries' => $entries,
            'filters' => $filters,
            'filterOptions' => $this->reader->filterOptions($student, $user),
            // Todos os registos que quem lê pode ler, sem os filtros: decide entre «vazio» e
            // «nenhum resultado».
            'totalEntries' => $this->reader->visible($student, $user)->count(),
            'form' => [
                'kinds' => StudentNotebookEntryKind::options(),
                'scopes' => StudentNotebookScope::options(),
                'contexts' => $this->reader->contextsFor($user, $student),
                'default_scope' => $this->reader->defaultScope($user)->value,
                'today' => $this->reader->today(),
                'max_length' => StudentNotebookEntry::BODY_MAX_LENGTH,
                // Alguém acompanha hoje o aluno (OTHER_ASSIGNMENTS: lê-o quem leciona a turma): sem
                // ninguém, «Equipa de acompanhamento» fica por agora só com o autor, e o formulário di-lo.
                'accompanied' => Accompaniment::query()->current()->where('student_id', $student->getKey())->exists(),
            ],
            'can' => [
                'write' => $writes && ! $request->session()->has('impersonator_id'),
                'change' => ! $request->session()->has('impersonator_id'),
            ],
            'backHref' => $this->backHref($user, $student),
            'area' => [
                'organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()]),
            ],
        ]);
    }

    public function store(StoreStudentNotebookEntryRequest $request, Student $student): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $user = $this->user($request);
        $context = $this->reader->resolveContext($user, $student, (string) $request->validated('context'));

        if ($context === null) {
            throw ValidationException::withMessages(['context' => (string) __('É preciso escolher um dos contextos em que trabalha com este aluno.')]);
        }

        $entry = new StudentNotebookEntry;
        $entry->forceFill([
            'student_id' => $student->getKey(),
            'author_id' => $user->getKey(),
            'kind' => StudentNotebookEntryKind::from((string) $request->validated('kind')),
            'body' => trim((string) $request->validated('body')),
            'occurred_on' => (string) $request->validated('occurred_on'),
            'context' => $context['context'],
            'class_id' => $context['class_id'],
            'accompaniment_id' => $context['accompaniment_id'],
            'scope' => StudentNotebookScope::from((string) $request->validated('scope')),
            'lock_version' => 0,
        ])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Registo guardado na caderneta.']);

        return back();
    }

    public function update(UpdateStudentNotebookEntryRequest $request, Student $student, StudentNotebookEntry $studentNotebookEntry): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $user = $this->user($request);
        $writes = $this->access->writesStudentNotebook($user, $student);
        $version = (int) $request->validated('lock_version');
        $kind = StudentNotebookEntryKind::from((string) $request->validated('kind'));
        $body = trim((string) $request->validated('body'));
        $occurredOn = (string) $request->validated('occurred_on');
        $scope = StudentNotebookScope::from((string) $request->validated('scope'));
        $token = (string) $request->validated('context');

        $changed = false;

        DB::transaction(function () use ($studentNotebookEntry, $user, $student, $writes, $version, $kind, $body, $occurredOn, $scope, $token, &$changed): void {
            $entry = StudentNotebookEntry::query()->whereKey($studentNotebookEntry->getKey())->lockForUpdate()->firstOrFail();
            $entry->loadMissing(['schoolClass:id,ulid', 'accompaniment:id,ulid']);

            if ($entry->lock_version !== $version) {
                throw ValidationException::withMessages([
                    'lock_version' => (string) __('Este registo foi alterado noutro separador ou dispositivo. O texto escrito continua aqui: convém copiá-lo antes de recarregar a página.'),
                ]);
            }

            // O contexto que já tinha fica, mesmo que hoje já não seja um dos contextos de quem
            // escreve; mudar de contexto é escolher um dos autorizados.
            $keepsContext = $token === $this->reader->contextToken($entry);
            $context = $keepsContext ? null : $this->reader->resolveContext($user, $student, $token);

            if (! $keepsContext && $context === null) {
                throw ValidationException::withMessages(['context' => (string) __('É preciso escolher um dos contextos em que trabalha com este aluno.')]);
            }

            $contentChanged = $entry->kind !== $kind
                || $entry->body !== $body
                || $entry->occurred_on->toDateString() !== $occurredOn
                || ! $keepsContext;
            $scopeChanged = $entry->scope !== $scope;

            // Sem relação hoje com o aluno, o autor só ESTREITA a partilha (e elimina).
            if (! $writes && ($contentChanged || ($scopeChanged && ! $scope->isNarrowerThan($entry->scope)))) {
                throw ValidationException::withMessages([
                    'scope' => (string) __('Já não trabalha hoje com este aluno: só é possível restringir a partilha deste registo ou eliminá-lo.'),
                ]);
            }

            if (! $contentChanged && ! $scopeChanged) {
                return;
            }

            $entry->forceFill([
                'kind' => $kind,
                'body' => $body,
                'occurred_on' => $occurredOn,
                ...($context === null ? [] : [
                    'context' => $context['context'],
                    'class_id' => $context['class_id'],
                    'accompaniment_id' => $context['accompaniment_id'],
                ]),
                'scope' => $scope,
                'lock_version' => $entry->lock_version + 1,
                ...($contentChanged ? ['edited_at' => now()] : []),
            ])->save();

            $changed = true;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => $changed ? 'Alterações guardadas.' : 'Sem alterações a guardar.']);

        return back();
    }

    public function destroy(Request $request, Student $student, StudentNotebookEntry $studentNotebookEntry): RedirectResponse
    {
        Gate::authorize('openStudentNotebook', $student);
        abort_if((int) $studentNotebookEntry->student_id !== (int) $student->getKey(), 404);
        Gate::authorize('delete', $studentNotebookEntry);
        $this->refuseDuringImpersonation($request);

        $studentNotebookEntry->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Registo eliminado.']);

        return back();
    }

    /**
     * Para onde voltar: a ficha, para quem acompanha hoje o aluno; senão a «Evolução do aluno»
     * da primeira turma atual que quem lê leciona (com o módulo legível); senão os alunos
     * acompanhados.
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

        return '/acompanhamento/alunos';
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
