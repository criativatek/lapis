<?php

namespace App\Http\Controllers;

use App\Models\AcademicPeriod;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\SelfAssessmentFilledBy;
use App\Services\Assessment\SelfAssessmentRecorder;
use App\Services\Assessment\SelfAssessmentTemplateProvider;
use App\Services\Audit\AuditLog;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The student's own, no-login entry point into a self-assessment (§15) — reached
 * only via a signed, expiring link the teacher generates and hands out (projected,
 * or pasted into Teams). There is no student account: the signature on the URL
 * *is* the authorization, so every action here must stand on its own — nothing
 * assumes an authenticated user or a resolved tenant the way the rest of the app
 * does, both of which we have to establish by hand from the class in the URL.
 */
class PublicSelfAssessmentController extends Controller
{
    public function __construct(
        protected SelfAssessmentRecorder $recorder,
        protected SelfAssessmentTemplateProvider $templates,
        protected AuditLog $audit,
    ) {}

    public function edit(Request $request, string $classUlid, string $periodUlid, string $enrollmentUlid): Response
    {
        return $this->withResolvedContext($classUlid, $periodUlid, $enrollmentUlid, function ($class, $period, $enrollment) use ($request) {
            // Uma turma arquivada só se consulta: abrir a ligação não faz nascer o modelo.
            $mayPersist = ! $class->isArchived();
            $form = $this->recorder->formProps($class, $period, $enrollment, $mayPersist);
            $template = $this->templates->forClass($class, $mayPersist);

            // What an earlier round HELD is the teacher's to read; the student is
            // told only that there is one.
            $hasEarlierRound = $this->recorder->hasEarlierRound($class, $period, $enrollment, $template);
            unset($form['earlierRounds']);

            return Inertia::render('self-assessments/PublicEdit', [
                ...$form,
                'hasEarlierRound' => $hasEarlierRound,
                // Uma turma arquivada já não aceita respostas: a página lê-se, sem formulário a gravar.
                'archived' => $class->isArchived(),
                // The exact signed URL (path + expires + signature) the form
                // posts back to — a signature covers the path and query
                // string, not the verb, so re-submitting it as a POST is
                // itself a validly signed request.
                'submitUrl' => $request->fullUrl(),
            ]);
        });
    }

    public function store(Request $request, string $classUlid, string $periodUlid, string $enrollmentUlid): RedirectResponse
    {
        $validated = $request->validate([
            'answers' => ['array'],
            'answers.*' => ['nullable', 'integer'],
            'texts' => ['array'],
            'texts.*' => ['nullable', 'string', 'max:5000'],
            'numbers' => ['array'],
            'numbers.*' => ['nullable', 'string', 'max:32'],
            'template' => ['nullable', 'string', 'max:26'],
            'revision' => ['nullable', 'string', 'max:64'],
        ]);

        return $this->withResolvedContext($classUlid, $periodUlid, $enrollmentUlid, function ($class, $period, $enrollment) use ($request, $validated) {
            // E09: the same «not available» a wrong link gets. The link may have
            // been handed out while the student still attended; reading stays
            // allowed, writing does not.
            abort_unless($enrollment->acceptsNewAssessments(), 404);

            // Uma turma arquivada não aceita novas avaliações (product-direction §9.2):
            // o mesmo «indisponível» de uma ligação errada. Ler o que já foi respondido
            // (`edit`) não muda.
            abort_if($class->isArchived(), 404);

            $this->recorder->save($class, $period, $enrollment, $validated, SelfAssessmentFilledBy::Student);

            // SEM CAUSADOR, DE PROPÓSITO: quem preenche é o aluno, que não tem
            // conta. Um professor com sessão no mesmo navegador não é quem agiu,
            // por isso `recordWithoutCauser()` nunca olha para `auth()`. Nem
            // respostas, nem o URL assinado: só ids e a origem.
            $this->audit->recordWithoutCauser(
                'self_assessment.submitted_by_student',
                $enrollment,
                "Autoavaliação submetida pelo aluno na ligação pública — {$class->label}.",
                [
                    'class_id' => $class->id,
                    'academic_period_id' => $period->id,
                    'enrollment_id' => $enrollment->id,
                    'origin' => 'student_public_link',
                ],
            );

            Inertia::flash('toast', ['type' => 'success', 'message' => __('Autoavaliação guardada.')]);

            // Back to this exact signed URL (same path + expires + signature),
            // never to an authenticated route the student has no access to.
            return redirect()->to($request->fullUrl());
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
    protected function withResolvedContext(string $classUlid, string $periodUlid, string $enrollmentUlid, callable $callback): mixed
    {
        $class = SchoolClass::withoutGlobalScope('organization')->where('ulid', $classUlid)->firstOrFail();

        return app(CurrentOrganization::class)->runFor($class->organization, function () use ($class, $periodUlid, $enrollmentUlid, $callback) {
            // Re-checked here, not just on the link-generation page: a plan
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
