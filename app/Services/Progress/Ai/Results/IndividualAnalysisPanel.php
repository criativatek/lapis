<?php

namespace App\Services\Progress\Ai\Results;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Support\Entitlements\Entitlements;
use Illuminate\Http\Request;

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

    /** @return array<string, mixed>|null */
    public function for(Request $request, SchoolClass $class, Enrollment $enrollment): ?array
    {
        $reason = $this->analyst->unavailableReason($class);

        if ($reason === 'excluded') {
            return null;
        }

        // The evidence is the application's own reading: shown even when the engine cannot be asked,
        // unless the plan does not include the comparison it is built on.
        $readable = $reason !== 'plan' && $this->entitlements->allows('advanced_analytics');

        return [
            'available' => $reason === null,
            'reason' => $reason,
            'enrollment_ulid' => $enrollment->ulid,
            'action' => route('student-progress.analyse-results', ['class' => $class->ulid, 'enrollment' => $enrollment->ulid]),
            'evidence' => $readable ? $this->evidence->for($class, $enrollment)->forScreen() : null,
            'options' => $readable ? $this->evidence->options($class) : ['moments' => [], 'domains' => []],
            'result' => $request->session()->get('aiResults'),
            'error' => $request->session()->get('aiResultsError'),
        ];
    }
}
