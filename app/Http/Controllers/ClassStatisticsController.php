<?php

namespace App\Http\Controllers;

use App\Models\AcademicPeriod;
use App\Models\CohortUniverse;
use App\Models\InterimAssessment;
use App\Models\SchoolClass;
use App\Services\Assessment\Ai\ClassAnalysisContext;
use App\Services\Assessment\Ai\ClassAnalyst;
use App\Services\Assessment\BuildClassStatistics;
use App\Services\Assessment\CaptureInterimAssessment;
use App\Services\Documents\DocumentIdentity;
use App\Support\Assessment\AssessmentCutoff;
use App\Support\Assessment\DecisionScale;
use App\Support\Entitlements\Entitlements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Enum;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Estatística: the class read as a group.
 *
 * ONE call to the read model and nothing else, exactly as the Quadro Síntese
 * does. Everything on the page — the averages, the distribution across the
 * scale, the movement between periods, the per-domain figures — is aggregated
 * there from the same canonical results the other two screens show. A number
 * computed here, or in the browser, would be a second opinion about a figure
 * that already has one (§0).
 *
 * No capability of its own. Reading a class you already have results for is not
 * a separate product from having them, and inventing an entitlement to charge
 * for it would be taking something away rather than adding it (§43).
 *
 * ONE READING INSIDE IT IS PRO, AND ONLY ONE. The page stays open to every
 * plan and keeps every FIGURE it ever showed: averages, success rate,
 * classification distribution, per-domain statistics, the per-period series
 * and each student's own change. What Matriz Mestre §3 reserves for Pro and
 * Institucional is the automatic reading OF that movement — «Tendências
 * automáticas» and «Padrões / irregularidades» — and that is exactly what
 * `evolution` and `continuous_evolution` are: every student sorted into
 * progrediu / manteve-se / regrediu, plus the crossing matrix of who moved
 * across the scale's own line. Base keeps «Evolução factual simples», which
 * §3 ticks for it and which is what `period_series` and the per-student
 * change figures already are.
 *
 * STRIPPED HERE, NOT IN THE READ MODEL. `BuildClassStatistics` answers the
 * same thing for everybody — the Acompanhamento panel and the report sources
 * read it too, and a read model that returned different shapes depending on
 * who was asking would be a second opinion about the same class. This
 * controller decides what leaves the server for THIS page.
 */
class ClassStatisticsController extends Controller
{
    /**
     * The capability behind the automatic movement reading. The same key the
     * Acompanhamento panel uses for its own analytical layer: one school must
     * not see the trend for a class and not for a student inside it.
     */
    public const ANALYTICS_MODULE = 'advanced_analytics';

    public function __construct(
        protected BuildClassStatistics $statistics,
        protected CaptureInterimAssessment $capture,
        protected ClassAnalyst $analyst,
        protected Entitlements $entitlements,
    ) {}

    public function show(Request $request, SchoolClass $class, DocumentIdentity $identity, ?AcademicPeriod $period = null): Response
    {
        Gate::authorize('view', $class);

        $class->loadMissing('organization.identity', 'academicYear');
        $issuedAt = now();
        $letterhead = $identity->for($class->organization);

        $scale = $class->profileVersion?->scale()->with('levels')->first();

        // «Dados até». A free query, and deliberately nothing more: choosing a
        // date changes what this page shows and records nothing. Keeping a
        // moment is a separate, explicit act (§3).
        $validated = $request->validate([
            'ate' => ['nullable', 'date_format:Y-m-d'],
            // «Universo da análise» (req 8): validado como um valor real do
            // enum, nunca aceite às cegas — um pedido que inventasse um
            // universo desconhecido cairia no default em vez de fingir que o
            // aplicou.
            'universo' => ['nullable', new Enum(CohortUniverse::class)],
        ]);

        $universe = isset($validated['universo'])
            ? CohortUniverse::from($validated['universo'])
            : CohortUniverse::AttendingOnly;

        $cutoff = AssessmentCutoff::on($validated['ate'] ?? null);
        $statistics = $this->statistics->for($class, $period, $cutoff, universe: $universe);

        // The two automatic movement readings, removed from the payload when
        // the plan does not include them — never sent and hidden, because a
        // key in the props is a key in the browser's memory.
        if (! $this->entitlements->allows(self::ANALYTICS_MODULE)) {
            unset($statistics['evolution'], $statistics['continuous_evolution']);
        }

        // The read model decides which period is being read — including when
        // the URL named none — so the name suggested for a photograph of it is
        // asked of that same period rather than of a second guess.
        $selectedPeriod = $statistics['selected_period'] === null
            ? null
            : AcademicPeriod::query()->whereKey($statistics['selected_period']['id'])->first();

        return Inertia::render('results/Statistics', [
            // As duas opções do radio group, com as palavras que
            // `CohortUniverse::label()` já decide num só sítio — nunca
            // repetidas no Vue.
            'universeOptions' => array_map(fn (CohortUniverse $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
            ], CohortUniverse::cases()),
            'schoolClass' => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'has_profile' => $class->assessment_profile_version_id !== null,
                'scale_name' => $scale?->name,
            ],
            // The same words the other two screens use for what a class is
            // graded on, from the one place that decides them.
            'decision' => DecisionScale::for($scale)->toPayload(),
            // What the reader is looking at: nothing when it is today's picture,
            // and the date itself when it is not. The page never lets a temporal
            // cut go unannounced (§4).
            'cutoff' => [
                'date' => $cutoff->toIso(),
                'label' => $cutoff->label(),
                'is_open' => $cutoff->isOpen(),
            ],
            // Guardar uma avaliação intercalar é consolidar um momento: os
            // observadores consultam, não guardam. Decidido no servidor.
            'canManageMoments' => Gate::allows('manageAssessmentMoments', $class),
            // Offered in the form, never applied behind the teacher's back.
            'suggestedInterimName' => $selectedPeriod === null
                ? null
                : $this->capture->suggestedName($class, $selectedPeriod),
            // What has already been kept, oldest first: a class's own timeline
            // of moments, which Relatórios will later read as one (§28).
            // Só as que estão em vigor: uma substituída por retificação não se
            // oferece (E08). Continua a abrir-se pela sua própria página.
            'interimAssessments' => InterimAssessment::query()
                ->inForce()
                ->where('class_id', $class->id)
                ->with('academicPeriod')
                ->orderBy('reference_date')
                ->get()
                ->map(fn (InterimAssessment $interim): array => [
                    'ulid' => $interim->ulid,
                    'name' => $interim->name,
                    'reference_date' => $interim->reference_date->toDateString(),
                    'reference_date_label' => $interim->reference_date->format('d/m/Y'),
                    'period_label' => $interim->academicPeriod->label,
                    'academic_period_id' => $interim->academic_period_id,
                ])->all(),
            'statistics' => $statistics,
            // «Analisar com IA» (§4 do brief AI Experiences). Only what the
            // page needs in order to draw the panel honestly: whether the
            // experience is available at all, and the transient reading
            // produced by the last click.
            //
            // THE ANALYSIS ITSELF IS NOT PRODUCED HERE. Opening Estatística
            // must never call an engine — a page that spent money on being
            // looked at would be a bill nobody authorised. It is
            // ClassStatisticsAnalysisController that makes the call, on an
            // explicit click, and flashes the answer into the session for
            // this one round trip.
            'ai' => [
                'available' => $aiAvailable = $this->analyst->isAvailable($class),
                'reason' => $this->analyst->unavailableReason($class),
                // The same floor `ClassStatisticsAnalysisController` applies before any
                // call, asked of the same statistics it would rebuild (the default
                // universe), so the button is not offered for a reading the server
                // would refuse. Presentation only: the server still asks. Only asked
                // when the reading exists at all — a page whose AI is unavailable
                // builds no second set of statistics for a button it will not show.
                'has_enough_evidence' => $aiAvailable && $this->analyst->hasEnoughEvidence(
                    $universe === CohortUniverse::AttendingOnly ? $statistics : $this->statistics->for($class, $period, $cutoff),
                ),
                'minimum_students' => ClassAnalysisContext::MINIMUM_STUDENTS_WITH_RESULT,
            ],
            'aiAnalysis' => $request->session()->get('aiAnalysis'),
            'aiAnalysisError' => $request->session()->get('aiAnalysisError'),
            // O QUE É DO ACTO DE IMPRIMIR e não dos dados: o timbre da escola, o
            // ano letivo (que `schoolClass` não traz) e o momento da emissão. Prop
            // aditiva — a impressão é a própria página (ver `PrintableDocument`),
            // por isso nada daqui entra em cálculo nem diz nada do plano.
            'printDocument' => [
                'identity' => [
                    'name' => $letterhead['name'],
                    'header_lines' => $letterhead['header_lines'],
                    'footer_note' => $letterhead['footer_note'],
                    'is_configured' => $letterhead['is_configured'],
                    'logo_url' => null,
                    'logo' => null,
                ],
                'academic_year' => $class->academicYear->label,
                'issued_at' => $issuedAt->toIso8601String(),
                'issued_label' => __('Emitido a :moment', [
                    'moment' => $issuedAt->copy()->timezone((string) config('app.timezone'))->format('d/m/Y, H:i'),
                ]),
            ],
        ]);
    }
}
