<?php

namespace App\Http\Controllers;

use App\Models\AcademicPeriod;
use App\Models\AssessmentProfile;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\SchoolClass;
use App\Models\SelfAssessment;
use App\Models\SelfAssessmentAccess;
use App\Models\SelfAssessmentFilledBy;
use App\Models\User;
use App\Services\Assessment\CurrentPeriod;
use App\Services\Assessment\SelfAssessmentAccesses;
use App\Services\Assessment\SelfAssessmentCriteria;
use App\Services\Assessment\SelfAssessmentRecorder;
use App\Services\Assessment\SelfAssessmentTemplateProvider;
use App\Services\Audit\AuditLog;
use App\Support\Assessment\QrSvg;
use App\Support\Assessment\SelfAssessmentAccessCode;
use App\Support\Assessment\SelfAssessmentRenewalException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Self-assessment (§15): the student reflects by domain, proposes an overall
 * level of their own and writes about the period — in an interview with the
 * teacher, or alone, with the personal code of their card. The comparison with the calculated
 * result happens afterwards, in Resultados, so that the two readings are made
 * independently. Nothing here feeds the engine.
 */
class SelfAssessmentController extends Controller
{
    public function __construct(
        protected SelfAssessmentRecorder $recorder,
        protected SelfAssessmentTemplateProvider $templates,
        protected SelfAssessmentCriteria $criteria,
        protected AuditLog $audit,
        protected SelfAssessmentAccesses $accesses,
    ) {}

    public function index(): Response
    {
        $classes = SchoolClass::query()->inSchool()
            ->whereHas('teachers', fn ($query) => $query->whereKey($this->user()->getKey()))
            ->with(['subject', 'academicYear'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (SchoolClass $class) => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'academic_year' => $class->academicYear->label,
            ]);

        return Inertia::render('self-assessments/Index', ['classes' => $classes]);
    }

    public function show(SchoolClass $class, ?string $period = null): Response
    {
        Gate::authorize('view', $class);

        $periods = AcademicPeriod::where('academic_year_id', $class->academic_year_id)->orderBy('sequence')->get();
        // Sem escolha, abre no período que contém hoje — a mesma regra de Resultados, Pauta e
        // Classificações. Um período escolhido no endereço prevalece.
        $selected = $period !== null ? $periods->firstWhere('ulid', $period) : CurrentPeriod::among($periods);

        // Asking a student who has left the class to self-assess would be asking
        // the wrong person; their earlier answers are untouched (§17).
        $enrollments = $class->activeEnrollments()->with('student.identity')->inClassOrder()->get();

        // Oldest round first, so keyBy() keeps the student's current
        // self-assessment: the row reads the status of the most recent round.
        $filled = $selected !== null
            ? SelfAssessment::query()
                ->where('academic_period_id', $selected->id)
                ->whereIn('enrollment_id', $enrollments->pluck('id'))
                ->oldestRoundFirst()
                ->get()->keyBy('enrollment_id')
            : collect();

        // Opening the screen derives the template the way opening a form does —
        // it follows the class unless answers keep it where it was — so what is
        // said about the criteria is what the form will ask.
        // Quem só consulta (observador, turma arquivada) não faz nascer o modelo: lê o que existe.
        $template = $this->templates->forClass($class, Gate::allows('assess', $class));

        $withEarlierRound = $selected !== null
            ? $this->recorder->enrollmentsWithEarlierRound($class, $selected, $template, $enrollments->pluck('id'))
            : [];

        // Students who no longer attend but DO have a self-assessment in this
        // period: listed apart, to be consulted. Those with nothing in this
        // period are not listed — there is nothing to consult (E09).
        $formerFilled = $selected !== null
            ? SelfAssessment::query()
                ->where('academic_period_id', $selected->id)
                ->whereIn('enrollment_id', $class->enrollments()->whereNot('status', EnrollmentStatus::Active)->select('id'))
                ->oldestRoundFirst()
                ->get()->keyBy('enrollment_id')
            : collect();

        $formerEnrollments = $formerFilled->isEmpty()
            ? collect()
            : $class->enrollments()->whereKey($formerFilled->keys()->all())->with('student.identity')->inClassOrder()->get();

        return Inertia::render('self-assessments/Show', [
            'configuration' => $this->criteria->forTeacher($class, $template),
            'formerRows' => $formerEnrollments->map(function (Enrollment $enrollment) use ($formerFilled): array {
                /** @var SelfAssessment $selfAssessment */
                $selfAssessment = $formerFilled->get($enrollment->id);

                return [
                    'enrollment_ulid' => $enrollment->ulid,
                    'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
                    'class_number' => $enrollment->class_number,
                    'status' => $selfAssessment->status->value,
                    'status_label' => $selfAssessment->status->label(),
                    // Why the student is here and not in the list above.
                    'state_label' => $enrollment->status_reason?->label() ?? $enrollment->status->label(),
                ];
            })->values(),
            'reflectionQuestions' => $this->recorder->reflectionQuestions($template),
            'schoolClass' => ['ulid' => $class->ulid, 'label' => $class->label, 'subject' => $class->subject->name],
            'periods' => $periods->map(fn (AcademicPeriod $academicPeriod) => [
                'ulid' => $academicPeriod->ulid,
                'label' => $academicPeriod->label,
                'selected' => $selected !== null && $academicPeriod->id === $selected->id,
            ]),
            'rows' => $enrollments->map(function (Enrollment $enrollment) use ($filled, $withEarlierRound) {
                /** @var SelfAssessment|null $selfAssessment */
                $selfAssessment = $filled->get($enrollment->id);

                return [
                    'enrollment_ulid' => $enrollment->ulid,
                    'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
                    'class_number' => $enrollment->class_number,
                    'status' => $selfAssessment?->status->value,
                    'status_label' => $selfAssessment?->status->label(),
                    'has_earlier_round' => isset($withEarlierRound[$enrollment->id]),
                ];
            }),
        ]);
    }

    public function edit(SchoolClass $class, string $period, Enrollment $enrollment): Response
    {
        Gate::authorize('view', $class);

        $selected = AcademicPeriod::where('academic_year_id', $class->academic_year_id)
            ->where('ulid', $period)->firstOrFail();

        $this->ensureEnrolledIn($class, $enrollment);

        $mayPersist = Gate::allows('assess', $class);
        $form = $this->recorder->formProps($class, $selected, $enrollment, $mayPersist);

        return Inertia::render('self-assessments/Edit', [
            ...$form,
            // E09: a student who no longer attends is consulted, not assessed.
            // Presentation only — `store` refuses the write regardless.
            'acceptsNewAssessments' => $enrollment->acceptsNewAssessments(),
            'enrollmentStateLabel' => $enrollment->status->isCurrent() ? null : ($enrollment->status_reason?->label() ?? $enrollment->status->label()),
            // What the class is ACTUALLY assessed by, and what THIS form was
            // built from — which are not always the same thing. Only for the
            // teacher: the student's signed-link form gets the questions, each
            // naming the scale it is asked on, and nothing about the profile
            // or its versions.
            'configuration' => $this->criteria->forTeacher($class, $this->templates->forClass($class, $mayPersist)),
        ]);
    }

    /**
     * Start a new self-assessment with the class's current criteria, when the
     * one in use stayed behind because it already holds answers. Nothing that
     * was answered is changed or removed.
     */
    public function renew(Request $request, SchoolClass $class): RedirectResponse
    {
        Gate::authorize('assess', $class);

        $validated = $request->validate(['period' => ['nullable', 'string', 'max:26']]);

        try {
            $template = $this->templates->renew($class, $this->user());
        } catch (SelfAssessmentRenewalException $exception) {
            return back()->withErrors(['renew' => $exception->getMessage()]);
        }

        $template->loadMissing('profileVersion.scale');
        $version = $template->profileVersion;
        $profile = $version === null ? null : AssessmentProfile::withTrashed()->whereKey($version->assessment_profile_id)->first();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Nova autoavaliação iniciada com os critérios atuais da turma: :criteria. As respostas anteriores ficam guardadas.', [
            'criteria' => "{$profile?->name} · versão {$version?->version_number} · {$version?->scale?->name}",
        ])]);

        return redirect()->route('self-assessments.show', array_filter([
            'class' => $class->ulid,
            'period' => $validated['period'] ?? null,
        ]));
    }

    /**
     * The wording of the reflection questions — the only part of a
     * self-assessment a teacher authors. Domains, weights and scale are the
     * class's criteria and are not edited here.
     */
    public function updateQuestions(Request $request, SchoolClass $class): RedirectResponse
    {
        Gate::authorize('assess', $class);

        $validated = $request->validate([
            'prompts' => ['required', 'array'],
            'prompts.*' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $this->templates->rewordReflections($class, $validated['prompts'], $this->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Perguntas de reflexão atualizadas.')]);

        return back();
    }

    public function store(Request $request, SchoolClass $class, string $period, Enrollment $enrollment): RedirectResponse
    {
        Gate::authorize('assess', $class);

        $selected = AcademicPeriod::where('academic_year_id', $class->academic_year_id)
            ->where('ulid', $period)->firstOrFail();

        $this->ensureEnrolledIn($class, $enrollment);

        // E09: a student who left receives no new self-assessment without the
        // exceptional authorization. Reading (edit) stays allowed.
        if (! $enrollment->acceptsNewAssessments()) {
            throw ValidationException::withMessages([
                'enrollment' => __('Este aluno já não frequenta a turma: não é possível registar uma autoavaliação sem uma autorização excecional, dada na página da turma.'),
            ]);
        }

        $validated = $request->validate([
            // Scale answers by question, written answers by question. Every one
            // of them optional: an unanswered question stays unanswered (§12).
            'answers' => ['array'],
            'answers.*' => ['nullable', 'integer'],
            'texts' => ['array'],
            'texts.*' => ['nullable', 'string', 'max:5000'],
            // A number typed on a scale without levels (0–20, percentage, a
            // scale of the organization's own), as text: it is validated
            // against the scale of ITS question, not here.
            'numbers' => ['array'],
            'numbers.*' => ['nullable', 'string', 'max:32'],
            // The template the form was built from, and the wording it showed.
            'template' => ['nullable', 'string', 'max:26'],
            'revision' => ['nullable', 'string', 'max:64'],
        ]);

        // What the teacher saves closes a reopening: the student does not go on
        // to read or rewrite it.
        $this->accesses->locked($class, function () use ($class, $selected, $enrollment, $validated): void {
            $this->recorder->save($class, $selected, $enrollment, $validated, SelfAssessmentFilledBy::TeacherInterview);
            $this->accesses->closeReopening($enrollment, $selected);
        });

        $this->audit->record(
            'self_assessment.recorded',
            $enrollment,
            $this->user(),
            "Autoavaliação registada — {$class->label}.",
            ['class_id' => $class->id, 'academic_period_id' => $selected->id, 'enrollment_id' => $enrollment->id],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Autoavaliação guardada.')]);

        return redirect()->route('self-assessments.show', ['class' => $class->ulid, 'period' => $selected->ulid]);
    }

    /**
     * The students' access cards for one period: who has answered, and — only for whoever may
     * assess the class — the personal code, address and QR of each card, to print or to hand to
     * that one student (§15). Nothing is issued by opening the page.
     */
    public function links(SchoolClass $class, string $period): Response
    {
        Gate::authorize('view', $class);

        $selected = $this->periodOf($class, $period);
        $canManage = Gate::allows('assess', $class);

        // Asking a student who has left the class to self-assess would be asking
        // the wrong person; their earlier answers are untouched (§17).
        $enrollments = $class->activeEnrollments()->with('student.identity')->inClassOrder()->get();

        $submissions = $this->accesses->submissions($class, $selected, $enrollments->pluck('id'));

        $accesses = SelfAssessmentAccess::query()
            ->where('academic_period_id', $selected->id)
            ->whereIn('enrollment_id', $enrollments->pluck('id'))
            ->get()->keyBy('enrollment_id');

        $entryUrl = route('self-assessments.public.enter');

        // The page carries every student's code: kept encrypted in the browser's
        // history, and unreadable once the session ends (the key is thrown away).
        Inertia::encryptHistory();

        return Inertia::render('self-assessments/Links', [
            'schoolClass' => ['ulid' => $class->ulid, 'label' => $class->label, 'subject' => $class->subject->name],
            'period' => ['ulid' => $selected->ulid, 'label' => $selected->label],
            'canManage' => $canManage,
            // What is printed for a student to type: without the scheme.
            'entryAddress' => preg_replace('#^https?://#', '', $entryUrl),
            'rows' => $enrollments->map(function (Enrollment $enrollment) use ($submissions, $accesses, $canManage, $entryUrl): array {
                /** @var SelfAssessmentAccess|null $access */
                $access = $accesses->get($enrollment->id);
                $answered = array_key_exists($enrollment->id, $submissions);
                $reopened = $answered && ($access?->isReopenedAfter($submissions[$enrollment->id]) ?? false);

                return [
                    'enrollment_ulid' => $enrollment->ulid,
                    'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
                    'class_number' => $enrollment->class_number,
                    'state' => $reopened ? 'reopened' : ($answered ? 'answered' : 'pending'),
                    'access' => match (true) {
                        $access === null => 'none',
                        $access->revoked_at !== null => 'revoked',
                        $access->isUsable() => 'active',
                        default => 'expired',
                    },
                    'card' => $canManage && $access !== null && $access->isUsable()
                        ? $this->card($access, $entryUrl)
                        : null,
                ];
            })->values(),
        ]);
    }

    /**
     * Issue the cards still missing: every student who has not answered and has no code in use.
     * A code in use is kept, so the card already in a student's hand stays good.
     */
    public function issueCards(SchoolClass $class, string $period): RedirectResponse
    {
        Gate::authorize('assess', $class);

        $selected = $this->periodOf($class, $period);
        $enrollments = $class->activeEnrollments()->inClassOrder()->get();

        $issued = $this->accesses->locked($class, function () use ($class, $selected, $enrollments): int {
            $issued = 0;

            foreach ($enrollments as $enrollment) {
                $access = $this->accesses->find($enrollment, $selected);

                if ($access?->isUsable() === true || $this->accesses->isClosed($class, $selected, $enrollment, $access)) {
                    continue;
                }

                $this->accesses->issue($class, $selected, $enrollment, $this->user());
                $issued++;
            }

            return $issued;
        });

        if ($issued > 0) {
            $this->audit->record(
                'self_assessment.access_issued',
                $class,
                $this->user(),
                "Cartões de autoavaliação gerados — {$class->label}.",
                ['class_id' => $class->id, 'academic_period_id' => $selected->id, 'count' => $issued],
            );
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => match ($issued) {
            0 => __('Não havia cartões por gerar.'),
            1 => __('1 cartão gerado.'),
            default => __(':count cartões gerados.', ['count' => $issued]),
        }]);

        return back();
    }

    /** A new card for one student: whatever code they had stops working. */
    public function reissueCard(SchoolClass $class, string $period, Enrollment $enrollment): RedirectResponse
    {
        Gate::authorize('assess', $class);

        $selected = $this->periodOf($class, $period);
        $this->ensureActiveIn($class, $enrollment);

        $this->accesses->locked($class, function () use ($class, $selected, $enrollment): void {
            if ($this->accesses->isClosed($class, $selected, $enrollment, $this->accesses->find($enrollment, $selected))) {
                throw ValidationException::withMessages([
                    'card' => __('Este aluno já respondeu. Para voltar a responder, use «Reabrir».'),
                ]);
            }

            $this->accesses->issue($class, $selected, $enrollment, $this->user());
        });

        $this->recordAccess('self_assessment.access_reissued', 'Cartão de autoavaliação reemitido', $class, $selected, $enrollment);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Novo cartão gerado. O anterior deixou de funcionar.')]);

        return back();
    }

    public function revokeCard(SchoolClass $class, string $period, Enrollment $enrollment): RedirectResponse
    {
        Gate::authorize('assess', $class);

        $selected = $this->periodOf($class, $period);
        $this->ensureEnrolledIn($class, $enrollment);

        $this->accesses->revoke($class, $selected, $enrollment, $this->user());

        $this->recordAccess('self_assessment.access_revoked', 'Cartão de autoavaliação anulado', $class, $selected, $enrollment);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Cartão anulado.')]);

        return back();
    }

    /**
     * Let a student who has answered see and change the answers again, with a new card. The
     * answers already saved stay as they are until somebody saves over them.
     */
    public function reopenCard(SchoolClass $class, string $period, Enrollment $enrollment): RedirectResponse
    {
        Gate::authorize('assess', $class);

        $selected = $this->periodOf($class, $period);
        $this->ensureActiveIn($class, $enrollment);

        $this->accesses->locked($class, function () use ($class, $selected, $enrollment): void {
            if (! array_key_exists($enrollment->id, $this->accesses->submissions($class, $selected, [$enrollment->id]))) {
                throw ValidationException::withMessages([
                    'card' => __('Este aluno ainda não respondeu: não há nada para reabrir.'),
                ]);
            }

            $this->accesses->reopen($class, $selected, $enrollment, $this->user());
        });

        $this->recordAccess('self_assessment.access_reopened', 'Autoavaliação reaberta ao aluno', $class, $selected, $enrollment);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Autoavaliação reaberta, com um cartão novo. As respostas guardadas mantêm-se.')]);

        return back();
    }

    /**
     * The address and the QR carry the same code, in the fragment: a browser never sends it in
     * the request line, so it does not end up in server logs.
     *
     * @return array{code: string, url: string, qr: string, valid_until: string}
     */
    protected function card(SelfAssessmentAccess $access, string $entryUrl): array
    {
        $url = $entryUrl.'#'.$access->code_encrypted;

        return [
            'code' => SelfAssessmentAccessCode::format((string) $access->code_encrypted),
            'url' => $url,
            'qr' => QrSvg::dataUri($url),
            'valid_until' => $access->expires_at?->timezone('Europe/Lisbon')->format('d/m/Y, H:i') ?? '',
        ];
    }

    /** Only ids: never the code, never the address. */
    protected function recordAccess(string $event, string $what, SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment): void
    {
        $this->audit->record(
            $event,
            $enrollment,
            $this->user(),
            "{$what} — {$class->label}.",
            ['class_id' => $class->id, 'academic_period_id' => $period->id, 'enrollment_id' => $enrollment->id],
        );
    }

    protected function periodOf(SchoolClass $class, string $period): AcademicPeriod
    {
        return AcademicPeriod::where('academic_year_id', $class->academic_year_id)
            ->where('ulid', $period)->firstOrFail();
    }

    /** A card is only made for a student of this class who still attends it. */
    protected function ensureActiveIn(SchoolClass $class, Enrollment $enrollment): void
    {
        $this->ensureEnrolledIn($class, $enrollment);
        abort_unless($enrollment->status->isCurrent(), 404);
    }

    /**
     * The student must be one of THIS class's. The enrollment in the URL is
     * resolved inside the organization, not inside the class: without this, a
     * teacher of one class could open — and save — the self-assessment of a
     * student of another class of the same organization, under this class's
     * template and period.
     */
    protected function ensureEnrolledIn(SchoolClass $class, Enrollment $enrollment): void
    {
        abort_unless((int) $enrollment->class_id === (int) $class->id, 404);
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
