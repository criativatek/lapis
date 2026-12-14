<?php

namespace App\Http\Controllers;

use App\Actions\Accompaniments\UpdateStudentIdentification;
use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\Student;
use App\Models\SupportModality;
use App\Models\User;
use App\Services\Accompaniment\AccompaniedStudentPayload;
use App\Services\Accompaniment\AccompanimentContinuity;
use App\Services\Accompaniment\AccompanimentSyntheses;
use App\Services\Accompaniment\OwnSupportSchedule;
use App\Services\Accompaniment\PedagogicalProfileReader;
use App\Services\Accompaniment\StudentGoalReader;
use App\Services\Accompaniment\StudentNotebookReader;
use App\Services\Accompaniment\StudentWeekSchedule;
use App\Services\Accompaniment\SynthesisIntervals;
use App\Services\Audit\AuditLog;
use App\Services\Collaboration\DirectCollaborationOrigins;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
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
            'canEditIdentification' => Gate::forUser($user)->allows('editIdentification', $student),
            // Objetivos individuais (EE10): os do aluno, pela regra de StudentGoalReader.
            ...app(StudentGoalReader::class)->studentPageProps($student, $user),
            // Sínteses de avaliação (E13, decisão 1): as do aluno, de quem o acompanha hoje.
            'syntheses' => app(AccompanimentSyntheses::class)->forStudent($student, $user),
            'synthesisPresets' => app(SynthesisIntervals::class)->presets($this->currentOrganization->get()->today()),
            // Continuidade (EE19, §10.19): só quando o aluno tem acompanhamentos terminados.
            'continuity' => app(AccompanimentContinuity::class)->forStudent($student, $user),
            // Perfil pedagógico (§10.20): interesses, potencialidades e atividades externas, pela
            // regra PEDAGOGICAL_PROFILE — quem acompanha hoje o aluno lê-o e escreve-o.
            'pedagogicalProfile' => app(PedagogicalProfileReader::class)->forViewer($student, $user),
            // Caderneta pedagógica (§10.22): os registos mais recentes que quem acompanha lê.
            'studentNotebook' => app(StudentNotebookReader::class)->summary($student, $user),
            // Os pedidos DIRETOS a colegas feitos a partir deste aluno (0.260.0; a ligação local,
            // só para quem pediu e só com a chave ligada). Ausente quando não há nenhum.
            ...$this->directRequests($user, $student),
        ]);
    }

    /**
     * O horário do aluno numa semana (contributo 1, decisão 5): as aulas das turmas que
     * quem lê leciona e todos os apoios do aluno, com as sobreposições à vista. A mesma
     * porta da ficha (404 a quem não acompanha hoje o aluno). `?semana=AAAA-MM-DD` escolhe
     * a semana que contém essa data; sem ela, ou com uma data inválida, a semana de hoje —
     * o hoje da organização.
     */
    public function schedule(Request $request, Student $student, StudentWeekSchedule $schedule, OwnSupportSchedule $ownSupports): Response
    {
        Gate::authorize('viewAccompanied', $student);

        /** @var User $user */
        $user = $request->user();
        $own = $this->access->currentAccompaniment($user, $student);

        abort_if($own === null, 404);

        $this->recordOpening($user, $student);

        $organization = $this->currentOrganization->get();
        $today = $organization->today();
        $requested = is_string($request->query('semana')) ? (string) $request->query('semana') : '';
        $anyDay = preg_match('/^\d{4}-\d{2}-\d{2}$/', $requested) === 1 && checkdate((int) substr($requested, 5, 2), (int) substr($requested, 8, 2), (int) substr($requested, 0, 4))
            ? CarbonImmutable::parse($requested, $organization->timezone)->startOfDay()
            : $today;

        $student->loadMissing('identity');
        $monday = StudentWeekSchedule::mondayOf($anyDay);

        return Inertia::render('accompaniment/StudentSchedule', [
            'student' => [
                'ulid' => $student->ulid,
                'identification' => $student->identificationLabel(),
            ],
            'responsibilityLabel' => $own->responsibilitiesLabel(),
            'schedule' => $schedule->week($student, $user, $anyDay, $today),
            // MARCAR A PARTIR DA GRELHA (0.267.0): o que o diálogo dos apoios já recebe em
            // «Horários e apoios» — só dados do próprio. Guarda-se nas rotas `supports.*` de sempre.
            'support' => [
                'activities' => $ownSupports->supports($user, $monday, $student),
                'commitments' => $ownSupports->commitments($user, $monday, $organization->timezone),
                'modalities' => SupportModality::options(),
                'classes' => $ownSupports->classes($user),
                'candidates' => $ownSupports->candidates($user),
            ],
            'today' => $today->toDateString(),
            'area' => [
                'organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $organization]),
            ],
        ]);
    }

    /**
     * Corrigir a identificação de um aluno criado no acompanhamento (conta pessoal).
     */
    public function editIdentification(Request $request, Student $student): Response
    {
        Gate::authorize('editIdentification', $student);

        $student->load('identity');
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('accompaniment/Identification', [
            'student' => [
                'ulid' => $student->ulid,
                'pseudonym' => $student->pseudonym_code,
                'kind' => $student->identity === null ? 'pseudonym' : 'name',
                'text' => $student->identity === null ? '' : $student->identity->display_name,
            ],
            'area' => [
                'organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()]),
            ],
        ]);
    }

    public function updateIdentification(Request $request, Student $student, UpdateStudentIdentification $update): RedirectResponse
    {
        abort_if($request->session()->has('impersonator_id'), 403, __('Não é possível realizar esta ação durante uma sessão de suporte.'));
        Gate::authorize('editIdentification', $student);

        $validated = $request->validate([
            'kind' => ['required', Rule::in(['pseudonym', 'initials', 'name'])],
            'text' => ['nullable', 'string', 'max:120'],
        ]);

        if ($validated['kind'] !== 'pseudonym' && trim((string) ($validated['text'] ?? '')) === '') {
            return back()->withErrors(['text' => __('Indique as iniciais ou o nome, ou escolha só o pseudónimo.')]);
        }

        /** @var User $user */
        $user = $request->user();
        $update->update($student, $user, $validated['kind'], $validated['text'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Identificação atualizada.']);

        return redirect()->route('accompaniment.students.show', $student->ulid);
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
            // «Por dia» = o dia da organização, à meia-noite local, na hora da aplicação.
            ->where('created_at', '>=', $this->currentOrganization->get()->today()->setTimezone(config('app.timezone')))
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

    /**
     * @return array<string, mixed>
     */
    private function directRequests(User $user, Student $student): array
    {
        $rows = app(DirectCollaborationOrigins::class)->forStudent($user, $student);

        return $rows === [] ? [] : ['directCollaborationRequests' => $rows];
    }
}
