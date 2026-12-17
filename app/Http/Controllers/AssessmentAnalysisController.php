<?php

namespace App\Http\Controllers;

use App\Models\SchoolClass;
use App\Services\Assessment\Advanced\AdvancedAnalyticsUnavailable;
use App\Services\Assessment\Advanced\BuildAssessmentComparison;
use App\Services\Assessment\Advanced\BuildAssessmentTimeline;
use App\Services\Assessment\Advanced\BuildClassStrengths;
use App\Services\Assessment\Advanced\BuildClassTrends;
use App\Services\Assessment\Advanced\ClassDomainStudentReading;
use App\Support\Entitlements\Entitlements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Análise da Avaliação — a class's assessment read ACROSS time (Pro).
 *
 * ONE PAGE, GROWING BY SECTION. It holds the comparison between two moments (D1), the strengths
 * and difficulties of one moment (D3) and the trajectories — trends and persistent negative results —
 * across the year (D4); the document comes in as a further section of the same page, over the same
 * timeline. Nothing here reads anything the timeline does not, and
 * nothing is computed here: the controller authorises, validates the two moments asked for,
 * asks for the timeline and for the comparison, and hands them to the page.
 *
 * PRO, AT THREE LEVELS. The route carries `module:advanced_analytics`. The route's gate lets a
 * SAFE request through for a read-only (suspended) organization — that is right for the data
 * that stays readable and wrong for a new reading — so the controller asks the entitlement
 * itself and answers like the gate does (a 403 «não incluída»), and the services refuse in turn.
 * A Base organization never gets as far as the controller; a suspended one never gets as far as
 * the timeline.
 *
 * NAMES, FOR WHO MAY SEE THEM. The page lists the class's students by name, like Estatística
 * and Evolução do Aluno do: whoever may `view` the class (its teachers) and nobody else. The
 * organization's tenancy is the global scope on the bound class.
 */
class AssessmentAnalysisController extends Controller
{
    /** A point key as the timeline writes it: `period:<ulid>` or `moment:<ulid>`. */
    private const POINT_KEY = '/^(period|moment):[0-9a-z]{26}$/';

    public function __construct(
        protected BuildAssessmentTimeline $timeline,
        protected BuildAssessmentComparison $comparison,
        protected BuildClassStrengths $strengths,
        protected BuildClassTrends $trends,
        protected ClassDomainStudentReading $reading,
        protected Entitlements $entitlements,
    ) {}

    public function show(Request $request, SchoolClass $class): Response|HttpResponse
    {
        Gate::authorize('view', $class);

        $validated = $request->validate([
            'de' => ['nullable', 'string', 'regex:'.self::POINT_KEY],
            'para' => ['nullable', 'string', 'regex:'.self::POINT_KEY],
            // Pontos fortes e dificuldades: um único momento, sem depender da comparação.
            'momento' => ['nullable', 'string', 'regex:'.self::POINT_KEY],
            // Os alunos de um domínio num momento, para os levar a uma estratégia ou medida (E17, P1).
            // O momento é o `momento` acima, ou o da leitura dos pontos fortes.
            'dominio_leitura' => ['nullable', 'string', 'regex:/^[0-9a-z]{26}$/'],
        ]);

        if (! $this->entitlements->allows(BuildAssessmentTimeline::ANALYTICS_MODULE)) {
            return $this->unavailable($request);
        }

        try {
            $timeline = $this->timeline->for($class);
            $comparison = $this->comparison->between($timeline, $validated['de'] ?? null, $validated['para'] ?? null);
            $strengths = $this->strengths->for($timeline, $validated['momento'] ?? null);
            $trends = $this->trends->for($timeline);
            // Os mesmos dados dos pontos fortes e das tendências, aluno a aluno: só lê a linha temporal.
            $reading = $strengths['state'] === 'ready'
                ? $this->reading->for($timeline, (string) $strengths['selection']['moment'], $validated['dominio_leitura'] ?? null)
                : null;
        } catch (AdvancedAnalyticsUnavailable) {
            return $this->unavailable($request);
        }

        // Quem já saiu da turma continua na leitura (os números são os do momento), mas não pode
        // entrar numa estratégia nova: a página tem de o saber antes de oferecer a seleção.
        if ($reading !== null) {
            $inClass = $class->activeEnrollments()->pluck('ulid')->flip();
            $reading['students'] = array_map(
                fn (array $student): array => [...$student, 'in_class' => $inClass->has($student['enrollment_ulid'])],
                $reading['students'],
            );
        }

        $scale = $class->profileVersion?->scale;

        return Inertia::render('assessment-analysis/Show', [
            'schoolClass' => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'has_profile' => $class->assessment_profile_version_id !== null,
                'scale_name' => $scale?->name,
            ],
            'availability' => $timeline['availability'],
            'comparison' => $comparison,
            'strengths' => $strengths,
            'trends' => $trends,
            'studentReading' => $reading,
        ]);
    }

    /** The same answer `RequireModule` gives to a plan boundary: a real page, still a 403. */
    private function unavailable(Request $request): HttpResponse
    {
        return Inertia::render('ModuleUnavailable', [
            'canManagePlan' => $request->user()?->ownsCurrentOrganization() ?? false,
        ])->toResponse($request)->setStatusCode(HttpResponse::HTTP_FORBIDDEN);
    }
}
