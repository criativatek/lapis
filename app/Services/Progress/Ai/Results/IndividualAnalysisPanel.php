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

        // Asking spends requests: only who assesses the class may, not who merely reads it.
        if ($reason === null && ! Gate::allows('assess', $class)) {
            $reason = 'not_assessor';
        }

        // The evidence is the application's own reading: shown even when the engine cannot be asked,
        // unless the plan does not include the comparison it is built on.
        $readable = $reason !== 'plan' && $this->entitlements->allows('advanced_analytics');

        $options = ['periods' => [], 'domains' => []];
        $selections = [];

        if ($readable) {
            if ($timeline !== null) {
                $this->evidence->using($class, $timeline);
            }

            $options = $this->evidence->options($class);

            // What each choice would read, so the screen describes the selection before anything is asked.
            foreach ([['ulid' => null, 'label' => 'Todo o ano'], ...$options['periods']] as $period) {
                $selections[] = [
                    'value' => (string) ($period['ulid'] ?? ''),
                    'label' => $period['label'],
                    'evidence' => $this->evidence->for($class, $enrollment, $period['ulid'])->forScreen(),
                ];
            }
        }

        return [
            'available' => $reason === null,
            'reason' => $reason,
            'enrollment_ulid' => $enrollment->ulid,
            'action' => route('student-progress.analyse-results', ['class' => $class->ulid, 'enrollment' => $enrollment->ulid]),
            'selections' => $selections,
            'domains' => $options['domains'],
            'result' => $request->session()->get('aiResults'),
            'error' => $request->session()->get('aiResultsError'),
        ];
    }
}
