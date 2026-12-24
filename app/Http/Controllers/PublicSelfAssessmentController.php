<?php

namespace App\Http\Controllers;

use App\Models\AcademicPeriod;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\SelfAssessmentAccess;
use App\Models\SelfAssessmentFilledBy;
use App\Services\Assessment\SelfAssessmentAccesses;
use App\Services\Assessment\SelfAssessmentRecorder;
use App\Services\Assessment\SelfAssessmentTemplateProvider;
use App\Services\Audit\AuditLog;
use App\Support\Assessment\SelfAssessmentAccessCode;
use App\Support\Assessment\SelfAssessmentCodeAttempts;
use App\Support\Assessment\SelfAssessmentGrant;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The student's own, no-login way into a self-assessment (§15). There is no student account:
 * either the personal code of their card — typed at the common address, or carried by the QR —
 * or (for links handed out before cards existed, while no card was ever made for that student)
 * a signed, expiring URL opens a short session grant for that one self-assessment.
 *
 * Every action stands on its own: nothing assumes an authenticated user or a resolved tenant.
 * Both ways lead to the same form and the same submission, under the same rules — the module,
 * the class not archived, the student still attending, ANSWERED IS CLOSED
 * (SelfAssessmentAccesses), served once, for a short while.
 */
class PublicSelfAssessmentController extends Controller
{
    /** Said for any code that does not work, whatever the reason: it never says which. */
    private const REFUSED_CODE = 'Este código não é válido ou já não está em vigor. Confirma o teu cartão ou pede um novo ao teu professor.';

    public function __construct(
        protected SelfAssessmentRecorder $recorder,
        protected SelfAssessmentTemplateProvider $templates,
        protected SelfAssessmentAccesses $accesses,
        protected SelfAssessmentCodeAttempts $attempts,
        protected AuditLog $audit,
    ) {}

    // ------------------------------------------------------------------ the code way

    /** The common address. Arriving here ends whatever the browser had open. */
    public function enter(Request $request): Response
    {
        SelfAssessmentGrant::close($request->session());
        Inertia::clearHistory();

        return Inertia::render('self-assessments/PublicAccess', [
            'notice' => $request->session()->get('self_assessment_notice'),
        ]);
    }

    /** A code typed, or brought by the QR. */
    public function open(Request $request): RedirectResponse
    {
        SelfAssessmentGrant::close($request->session());

        if ($this->attempts->exhausted($request->ip())) {
            return back()->withErrors(['code' => __('Demasiadas tentativas. Espera uns minutos e tenta outra vez.')]);
        }

        $typed = $request->input('code');
        $code = is_string($typed) && strlen($typed) <= 40 ? SelfAssessmentAccessCode::normalise($typed) : null;
        $access = $code === null ? null : $this->accesses->findByCode($code);

        $destination = $access === null ? null : $this->withAccess(
            $access,
            function (SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment) use ($request, $access): RedirectResponse {
                if ($this->accesses->isClosed($class, $period, $enrollment, $access)) {
                    return redirect()->route('self-assessments.public.done');
                }

                SelfAssessmentGrant::open($request->session(), $access);

                return redirect()->route('self-assessments.public.form');
            },
        );

        if ($destination === null) {
            $this->attempts->failed($request->ip());

            // Without the input: the code is not kept in the session.
            return back()->withErrors(['code' => __(self::REFUSED_CODE)]);
        }

        return $destination;
    }

    public function form(Request $request): Response|RedirectResponse
    {
        $grant = SelfAssessmentGrant::current($request->session());

        // A reload, the history, or the address typed by the next person: the
        // form is not served twice.
        if ($grant === null || ! SelfAssessmentGrant::takeFormPass($request->session())) {
            return $this->startOver($request);
        }

        $page = $this->withGrant(
            $grant,
            function (SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment, ?SelfAssessmentAccess $access) use ($request, $grant): Response|RedirectResponse {
                if ($this->accesses->isClosed($class, $period, $enrollment, $access)) {
                    SelfAssessmentGrant::close($request->session());

                    return redirect()->route('self-assessments.public.done');
                }

                return $this->formPage($class, $period, $enrollment, $grant);
            },
        );

        return $page ?? $this->startOver($request);
    }

    public function submit(Request $request): RedirectResponse
    {
        $grant = SelfAssessmentGrant::current($request->session());

        // A form left open while somebody else typed their code on this computer
        // is not saved under that code.
        if ($grant === null || ! hash_equals($grant->ticket, (string) $request->input('ticket'))) {
            return $this->startOver($request);
        }

        try {
            return $this->handIn($request, $grant, $this->validatedAnswers($request));
        } catch (ValidationException $exception) {
            // Back to the form with what was wrong: it may be served once more.
            SelfAssessmentGrant::allowForm($request->session());

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function handIn(Request $request, SelfAssessmentGrant $grant, array $validated): RedirectResponse
    {
        $destination = $this->withGrant(
            $grant,
            function (SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment, ?SelfAssessmentAccess $access) use ($request, $validated): RedirectResponse {
                $saved = $this->accesses->locked($class, function () use ($class, $period, $enrollment, $access, $validated): bool {
                    // Read again under the lock: revoked, replaced, given a card,
                    // or answered by the teacher while the form was open.
                    $current = $this->accesses->find($enrollment, $period);

                    $stillGranted = $access === null
                        ? $current === null
                        : $current !== null && $current->isUsable() && $current->code_hash === $access->code_hash;

                    if (! $stillGranted || $this->accesses->isClosed($class, $period, $enrollment, $current)) {
                        return false;
                    }

                    $this->save($class, $period, $enrollment, $validated, $access === null ? 'student_public_link' : 'student_access_code');

                    return true;
                });

                SelfAssessmentGrant::close($request->session());
                Inertia::clearHistory();

                return $saved
                    ? redirect()->route('self-assessments.public.done')
                    : redirect()->route('self-assessments.public.enter')->with(
                        'self_assessment_notice',
                        __('Nada foi guardado. Fala com o teu professor.'),
                    );
            },
        );

        return $destination ?? $this->startOver($request);
    }

    /** «Terminar»: the next person on this computer finds nothing open. */
    public function leave(Request $request): RedirectResponse
    {
        SelfAssessmentGrant::close($request->session());
        Inertia::clearHistory();

        return redirect()->route('self-assessments.public.enter');
    }

    /** Only says that it was handed in: no name, no class, no answers. */
    public function done(): Response
    {
        Inertia::clearHistory();

        return Inertia::render('self-assessments/PublicDone');
    }

    // ------------------------------------------------------- the signed link handed out before

    /**
     * Following the link is the same as typing a code: it opens the short grant and goes to the
     * form, which is served once. The answers are never drawn at the link's own address.
     */
    public function edit(Request $request, string $classUlid, string $periodUlid, string $enrollmentUlid): RedirectResponse
    {
        SelfAssessmentGrant::close($request->session());

        return $this->withSignedContext($classUlid, $periodUlid, $enrollmentUlid, function (SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment) use ($request, $classUlid, $periodUlid, $enrollmentUlid): RedirectResponse {
            // E09 and product-direction §9.2: an archived class or a student who left
            // gets the same «not available» a wrong link gets.
            abort_unless($this->accesses->acceptsStudent($class, $enrollment), 404);

            // A card was made (or revoked, or reopened) for this student: from then
            // on only the card's code counts.
            if ($this->accesses->find($enrollment, $period) !== null) {
                return redirect()->route('self-assessments.public.enter')->with(
                    'self_assessment_notice',
                    __('Esta ligação deixou de ser válida. Escreve o código do teu cartão ou pede um ao teu professor.'),
                );
            }

            if ($this->accesses->isClosed($class, $period, $enrollment, null)) {
                return redirect()->route('self-assessments.public.done');
            }

            SelfAssessmentGrant::openForLink($request->session(), $classUlid, $periodUlid, $enrollmentUlid, (int) $request->query('expires'));

            return redirect()->route('self-assessments.public.form');
        });
    }

    /**
     * A page opened from a link before this version still posts to it. Nothing is saved from
     * there: the form is submitted only under a grant.
     */
    public function store(): RedirectResponse
    {
        Inertia::clearHistory();

        return redirect()->route('self-assessments.public.enter')->with(
            'self_assessment_notice',
            __('Nada foi guardado. Abre outra vez a ligação que o teu professor te deu.'),
        );
    }

    // ------------------------------------------------------------------------ shared

    /**
     * Runs the callback for what the grant was opened on, only while it still lets the student
     * in: the same code still usable, or — for a signed link — still no card. Null otherwise.
     *
     * @template TReturn
     *
     * @param  callable(SchoolClass, AcademicPeriod, Enrollment, ?SelfAssessmentAccess): TReturn  $callback
     * @return TReturn|null
     */
    protected function withGrant(SelfAssessmentGrant $grant, callable $callback): mixed
    {
        if ($grant->link !== null) {
            [$classUlid, $periodUlid, $enrollmentUlid] = $grant->link;

            return $this->withSignedContext($classUlid, $periodUlid, $enrollmentUlid, fn (SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment): mixed => $this->accesses->acceptsStudent($class, $enrollment) && $this->accesses->find($enrollment, $period) === null
                ? $callback($class, $period, $enrollment, null)
                : null);
        }

        $access = $this->accessOf($grant);

        return $access === null ? null : $this->withAccess(
            $access,
            fn (SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment): mixed => $callback($class, $period, $enrollment, $access),
        );
    }

    protected function formPage(SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment, SelfAssessmentGrant $grant): Response
    {
        $form = $this->recorder->formProps($class, $period, $enrollment);
        $template = $this->templates->forClass($class);

        // What an earlier round HELD is the teacher's to read; the student is
        // told only that there is one.
        $hasEarlierRound = $this->recorder->hasEarlierRound($class, $period, $enrollment, $template);
        unset($form['earlierRounds']);

        // The page carries the student's name and answers: the browser keeps it
        // encrypted, and the key is thrown away when they finish.
        Inertia::encryptHistory();

        return Inertia::render('self-assessments/PublicEdit', [
            ...$form,
            'hasEarlierRound' => $hasEarlierRound,
            'submitUrl' => route('self-assessments.public.submit', absolute: false),
            'leaveUrl' => route('self-assessments.public.leave', absolute: false),
            'ticket' => $grant->ticket,
            // The page clears itself when the grant runs out: a tab left open
            // on a shared computer does not stay readable.
            'expiresInSeconds' => max(0, $grant->until - now()->getTimestamp()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function validatedAnswers(Request $request): array
    {
        return $request->validate([
            'answers' => ['array'],
            'answers.*' => ['nullable', 'integer'],
            'texts' => ['array'],
            'texts.*' => ['nullable', 'string', 'max:5000'],
            'numbers' => ['array'],
            'numbers.*' => ['nullable', 'string', 'max:32'],
            'template' => ['nullable', 'string', 'max:26'],
            'revision' => ['nullable', 'string', 'max:64'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    protected function save(SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment, array $validated, string $origin): void
    {
        $this->recorder->save($class, $period, $enrollment, $validated, SelfAssessmentFilledBy::Student);
        $this->accesses->closeReopening($enrollment, $period);

        // SEM CAUSADOR, DE PROPÓSITO: quem preenche é o aluno, que não tem
        // conta. Um professor com sessão no mesmo navegador não é quem agiu,
        // por isso `recordWithoutCauser()` nunca olha para `auth()`. Nem
        // respostas, nem código, nem endereço: só ids e a origem.
        $this->audit->recordWithoutCauser(
            'self_assessment.submitted_by_student',
            $enrollment,
            "Autoavaliação submetida pelo aluno — {$class->label}.",
            [
                'class_id' => $class->id,
                'academic_period_id' => $period->id,
                'enrollment_id' => $enrollment->id,
                'origin' => $origin,
            ],
        );
    }

    /** Back to the common address, saying only that there is nothing open. */
    protected function startOver(Request $request): RedirectResponse
    {
        SelfAssessmentGrant::close($request->session());
        Inertia::clearHistory();

        return redirect()->route('self-assessments.public.enter')->with(
            'self_assessment_notice',
            __('A tua sessão terminou e nada foi alterado. Escreve outra vez o código do teu cartão ou volta a abrir a tua ligação.'),
        );
    }

    /** The row the grant was opened on, only while it still holds the same code. */
    protected function accessOf(SelfAssessmentGrant $grant): ?SelfAssessmentAccess
    {
        if ($grant->accessId === null) {
            return null;
        }

        $access = SelfAssessmentAccess::withoutGlobalScope('organization')->find($grant->accessId);

        return $access !== null && hash_equals($grant->codeHash, (string) $access->code_hash) ? $access : null;
    }

    /**
     * Runs the callback inside the tenant of this access, or returns null when the access does
     * not let anybody in: revoked or expired code, no module, archived class, student who left.
     *
     * @template TReturn
     *
     * @param  callable(SchoolClass, AcademicPeriod, Enrollment): TReturn  $callback
     * @return TReturn|null
     */
    protected function withAccess(SelfAssessmentAccess $access, callable $callback): mixed
    {
        $organization = Organization::query()->find($access->organization_id);

        if ($organization === null || ! $access->isUsable()) {
            return null;
        }

        return app(CurrentOrganization::class)->runFor($organization, function () use ($access, $organization, $callback): mixed {
            if (! app(Entitlements::class)->allowsFor($organization, 'self_assessment_links')) {
                return null;
            }

            $enrollment = Enrollment::query()->find($access->enrollment_id);
            $class = $enrollment?->schoolClass;
            $period = $class === null ? null : AcademicPeriod::query()
                ->where('academic_year_id', $class->academic_year_id)
                ->find($access->academic_period_id);

            if ($enrollment === null || $class === null || $period === null || ! $this->accesses->acceptsStudent($class, $enrollment)) {
                return null;
            }

            return $callback($class, $period, $enrollment);
        });
    }

    /**
     * Resolves the class by ULID with no tenant scope applied yet — there is
     * none to apply until we know which organization this class belongs to —
     * then enters that tenant for the rest of the request. The enrollment is
     * looked up *through* the class's own relation, not as a bare model, so a
     * URL cannot mix an enrollment from a different class into this one even
     * if it somehow carried a valid signature for that mismatched pairing.
     *
     * @template TReturn
     *
     * @param  callable(SchoolClass, AcademicPeriod, Enrollment): TReturn  $callback
     * @return TReturn
     */
    protected function withSignedContext(string $classUlid, string $periodUlid, string $enrollmentUlid, callable $callback): mixed
    {
        $class = SchoolClass::withoutGlobalScope('organization')->where('ulid', $classUlid)->firstOrFail();

        return app(CurrentOrganization::class)->runFor($class->organization, function () use ($class, $periodUlid, $enrollmentUlid, $callback) {
            // A autoavaliação é da escola: uma unidade do Ensino Superior dá o mesmo 404 de uma ligação errada,
            // mesmo com uma assinatura válida. Só aqui, já dentro da organização (o regime lê-se pelo ano).
            abort_unless(SchoolClass::query()->inSchool()->whereKey($class->getKey())->exists(), 404);

            // Re-checked here, not just on the teacher's page: a plan
            // downgrade or a removed override must stop an already-shared
            // link from working, not just future ones from being generated.
            abort_unless(app(Entitlements::class)->allowsFor($class->organization, 'self_assessment_links'), 403);

            $period = AcademicPeriod::where('academic_year_id', $class->academic_year_id)
                ->where('ulid', $periodUlid)->firstOrFail();

            $enrollment = $class->enrollments()->where('ulid', $enrollmentUlid)->firstOrFail();

            return $callback($class, $period, $enrollment);
        });
    }
}
