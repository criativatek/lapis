<?php

namespace App\Services\Progress\Ai\Results;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Support\Entitlements\Entitlements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * What Evolução do Aluno needs to draw «Analisar evolução com IA».
 *
 * NULL MEANS «NOT HERE»: excluded for this class (support class, higher
 * education, or any organization other than the internal demonstration one).
 * Nothing is announced and nothing is computed.
 */
class IndividualAnalysisPanel
{
    public function __construct(
        protected IndividualResultsAnalyst $analyst,
        protected BuildResultsEvidence $evidence,
        protected Entitlements $entitlements,
    ) {}

    /**
     * @param  array<string, mixed>|null  $timeline  the class timeline the page already built
     * @return array<string, mixed>|null
     */
    public function for(Request $request, SchoolClass $class, Enrollment $enrollment, ?array $timeline = null): ?array
    {
        $reason = $this->analyst->unavailableReason($class);

        if ($reason === 'excluded') {
            return null;
        }

        // Asking spends requests: not for who only observes the class.
        if ($reason === null && ! Gate::allows('requestAiReading', $class)) {
            $reason = 'read_only';
        }

        // The evidence is the application's own reading: shown even when the engine cannot be asked,
        // unless the plan does not include the comparison it is built on.
        $readable = $reason !== 'plan' && $this->entitlements->allows('advanced_analytics');
        $options = ['periods' => [], 'domains' => []];
        $choice = ['period' => '', 'domains' => [], 'with_class' => false, 'learnings' => [], 'without_learnings' => false];
        $preview = null;

        if ($readable) {
            if ($timeline !== null) {
                $this->evidence->using($class, $timeline);
            }

            $options = $this->evidence->options($class);
            $choice = $this->choice($request, $options);

            // What the choice on screen would read, so it is described before anything is asked.
            $evidence = $this->evidence->for(
                $class,
                $enrollment,
                $choice['period'] === '' ? null : $choice['period'],
                $choice['domains'],
                $choice['with_class'],
                $choice['learnings'],
                $choice['without_learnings'],
            );
            $choice['learnings'] = $evidence->learningKeys;
            // Said before the click, not after it.
            $preview = [...$evidence->forScreen(), 'fits' => $this->analyst->fits($evidence)];
        }

        return [
            'available' => $reason === null,
            'reason' => $reason,
            'enrollment_ulid' => $enrollment->ulid,
            'action' => route('student-progress.analyse-results', ['class' => $class->ulid, 'enrollment' => $enrollment->ulid]),
            'periods' => $options['periods'],
            'domains' => $options['domains'],
            'choice' => $choice,
            'max_learnings' => BuildResultsEvidence::MAX_LEARNINGS,
            'purposes' => AnalysisPurpose::options(),
            'preview' => $preview,
            'result' => $request->session()->get('aiResults'),
            'error' => $request->session()->get('aiResultsError'),
        ];
    }

    /**
     * The choice the screen asked to preview, reduced to what really exists for this class.
     *
     * @param  array{periods: list<array{ulid: string, label: string}>, domains: list<array{ulid: string, name: string}>}  $options
     * @return array{period: string, domains: list<string>, with_class: bool, learnings: list<string>, without_learnings: bool}
     */
    private function choice(Request $request, array $options): array
    {
        $period = $request->query('analise_periodo');
        $domains = $request->query('analise_dominios');
        $learnings = $request->query('analise_aprendizagens');

        return [
            'period' => is_string($period) && in_array($period, array_column($options['periods'], 'ulid'), true) ? $period : '',
            'domains' => is_string($domains)
                ? array_values(array_intersect(array_column($options['domains'], 'ulid'), explode(',', $domains)))
                : [],
            'with_class' => $request->query('analise_turma') === '1',
            // All of them: above the ceiling the reading itself says what stays out.
            'learnings' => is_string($learnings) && $learnings !== '' ? explode(',', $learnings) : [],
            'without_learnings' => $request->query('analise_sem_aprendizagens') === '1',
        ];
    }
}
