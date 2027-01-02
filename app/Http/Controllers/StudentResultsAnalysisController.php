<?php

namespace App\Http\Controllers;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Gateway\AiQuotaExceeded;
use App\Services\Progress\Ai\Results\AnalysisPurpose;
use App\Services\Progress\Ai\Results\BuildResultsEvidence;
use App\Services\Progress\Ai\Results\IndividualResultsAnalyst;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «Analisar evolução com IA» — one POST, one reading, nothing written.
 *
 * The figures are rebuilt here from the teacher's choice of period and domains;
 * nothing the browser holds is forwarded. The answer is flashed to the session,
 * like every other AI reading, and is gone on the next visit.
 */
class StudentResultsAnalysisController extends Controller
{
    public function __construct(
        protected IndividualResultsAnalyst $analyst,
        protected BuildResultsEvidence $evidence,
    ) {}

    public function __invoke(Request $request, SchoolClass $class, Enrollment $enrollment): RedirectResponse
    {
        Gate::authorize('view', $class);
        // Asking spends requests: not for who only observes the class.
        Gate::authorize('requestAiReading', $class);
        abort_if((int) $enrollment->class_id !== (int) $class->getKey(), 404);

        $validated = $request->validate([
            'period' => ['nullable', 'string', 'size:26'],
            'domains' => ['nullable', 'array', 'max:'.BuildResultsEvidence::MAX_DOMAINS],
            'domains.*' => ['string', 'size:26'],
            'with_class' => ['nullable', 'boolean'],
            'learnings' => ['nullable', 'array', 'max:'.BuildResultsEvidence::MAX_LEARNINGS],
            'learnings.*' => ['string', 'max:39'],
            'without_learnings' => ['nullable', 'boolean'],
            'purpose' => ['nullable', Rule::enum(AnalysisPurpose::class)],
        ], [
            'learnings.max' => 'Escolha no máximo :max aprendizagens.',
        ]);

        $reason = $this->analyst->unavailableReason($class);

        if ($reason !== null) {
            return $this->failed(self::unavailableMessage($reason), false);
        }

        $evidence = $this->evidence->for(
            $class,
            $enrollment,
            $validated['period'] ?? null,
            array_values($validated['domains'] ?? []),
            (bool) ($validated['with_class'] ?? false),
            array_values($validated['learnings'] ?? []),
            (bool) ($validated['without_learnings'] ?? false),
        );

        if (! $evidence->hasEvidence()) {
            return $this->failed($evidence->reach(), false);
        }

        $purpose = AnalysisPurpose::tryFrom((string) ($validated['purpose'] ?? '')) ?? AnalysisPurpose::General;

        if (! $this->analyst->fits($evidence, $purpose)) {
            return $this->failed('A seleção tem demasiados dados para um só pedido. Escolha um período, menos domínios ou menos aprendizagens (ou nenhuma).', false);
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $analysis = $this->analyst->analyse($class, $enrollment, $evidence, $user, $purpose);
        } catch (AiUnavailable $exception) {
            return $this->failed($exception->reason() === AiUnavailable::SUPPORT_SESSION
                ? $exception->publicMessage()
                : self::unavailableMessage($exception->reason()), false);
        } catch (AiQuotaExceeded $exception) {
            return $this->failed($exception->publicMessage());
        } catch (AiRequestFailed $exception) {
            report($exception);

            return $this->failed($exception->publicMessage(), $exception->isRetryable());
        }

        return back()->with('aiResults', [
            'ai_generated' => true,
            'enrollment_ulid' => $enrollment->ulid,
            'analysis' => $analysis->toScreen($evidence),
            'purpose' => $purpose->label(),
            'strategies_title' => $purpose->strategiesTitle(),
            'evidence' => $evidence->forScreen(),
        ]);
    }

    private function failed(string $message, bool $retryable = true): RedirectResponse
    {
        return back()->with('aiResultsError', ['message' => $message, 'retryable' => $retryable]);
    }

    public static function unavailableMessage(?string $reason): string
    {
        return AiUnavailable::personalSentence($reason) ?? match ($reason) {
            'plan' => 'A análise da evolução com IA não está incluída no plano desta organização.',
            'off' => 'A análise da evolução com IA não está ativada nesta instalação.',
            'excluded' => 'A análise da evolução com IA não está disponível nesta fase.',
            default => 'A análise da evolução com IA não está configurada nesta instalação.',
        };
    }
}
