<?php

namespace App\Services\Progress\Ai\Results;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiQuotaExceeded;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Audit\AuditLog;
use App\Support\Entitlements\Entitlements;
use App\Support\Privacy\AiContext;
use App\Support\Privacy\AiPayloadSanitizer;

/**
 * «Analisar evolução com IA» — a reading of one student's assessment results.
 *
 * A SEPARATE USE CASE FROM THE SÍNTESE DE ACOMPANHAMENTO, on purpose: this one
 * reads results only, has its own switch and its own lock, and opening it opens
 * nothing else. Everything between the context and the engine belongs to
 * `AiGateway`.
 *
 * NOBODY IS NAMED. The request carries no name and no pseudonym — there is one
 * person in it and the instruction calls them «o aluno» — so there is no map
 * that could bring a name back, and none to leak.
 */
class IndividualResultsAnalyst
{
    /**
     * The largest request this reading makes. Its own ceiling, above the one for
     * a paragraph being rewritten: a year of several domains is a list of short
     * facts. Above it the teacher is asked to narrow the selection — nothing is
     * cut in silence.
     */
    public const MAX_CHARACTERS = 12000;

    public function __construct(
        protected AiGateway $gateway,
        protected AiPayloadSanitizer $sanitizer,
        protected AuditLog $audit,
        protected Entitlements $entitlements,
    ) {}

    public function isAvailable(SchoolClass $class): bool
    {
        return $this->unavailableReason($class) === null;
    }

    /** The gateway's slug, or `plan` when the comparable moments cannot be read either. */
    public function unavailableReason(SchoolClass $class): ?string
    {
        $reason = $this->gateway->unavailableReasonFor(AiUseCase::IndividualResultsAnalysis, $class);

        if ($reason === null && ! $this->entitlements->allows('advanced_analytics')) {
            return 'plan';
        }

        return $reason;
    }

    /** The request, field by field — everything that would leave. */
    public function context(ResultsEvidence $evidence, AnalysisPurpose $purpose = AnalysisPurpose::General): AiContext
    {
        $context = AiContext::withoutPeople()
            ->add('Finalidade', $purpose->guidance())
            ->add('Disciplina', $evidence->subject)
            ->add('Ano de escolaridade', $evidence->gradeLevel)
            ->add('Alcance desta leitura', $evidence->reach());

        // The class figures are shown to the teacher and never sent: no claim may rest on them,
        // and what is not needed does not travel.
        foreach ($evidence->facts as $id => $fact) {
            if (! str_starts_with($fact, 'Média da turma')) {
                $context->add($id, $fact);
            }
        }

        return $context->addList('Limitação', array_values(array_filter(
            $evidence->limitations,
            fn (string $limitation): bool => $limitation !== ResultsEvidence::SCOPE_NOTE && ! str_contains($limitation, 'média da turma'),
        )));
    }

    public function fits(ResultsEvidence $evidence, AnalysisPurpose $purpose = AnalysisPurpose::General): bool
    {
        return mb_strlen($this->context($evidence, $purpose)->toPayload($this->sanitizer)->text) <= self::MAX_CHARACTERS;
    }

    /**
     * @throws AiUnavailable|AiQuotaExceeded|AiRequestFailed
     */
    public function analyse(SchoolClass $class, Enrollment $enrollment, ResultsEvidence $evidence, User $author, AnalysisPurpose $purpose = AnalysisPurpose::General): IndividualResultsAnalysis
    {
        if (! $evidence->hasEvidence()) {
            throw AiRequestFailed::unusableAnswer('this enrolment has no assessed element in the selection');
        }

        $context = $this->context($evidence, $purpose);
        $payload = $context->toPayload($this->sanitizer);

        $answer = $this->gateway->ask(new AiAsk(
            useCase: AiUseCase::IndividualResultsAnalysis,
            instruction: IndividualResultsPrompt::text(),
            content: $payload,
            promptVersion: IndividualResultsPrompt::VERSION,
            class: $class,
        ), $author);

        $analysis = StructuredAnswerParser::parse($answer->text, $evidence);

        // Dimensions only: neither the facts nor the answer are kept.
        $this->audit->record(
            'student-progress.ai_results_requested',
            $enrollment,
            $author,
            summary: 'Análise com IA da evolução dos resultados.',
            properties: [
                'provider' => $answer->provider,
                'model' => $answer->model,
                'field_count' => count($context->fields()),
                'parsed' => $analysis !== null,
                'withheld_sentences' => $analysis?->withheld,
                'purpose' => $purpose->value,
                'prompt_version' => IndividualResultsPrompt::VERSION,
            ],
        );

        if ($analysis === null) {
            throw AiRequestFailed::unparsableAnswer('no analysis could be parsed from the answer');
        }

        return $analysis;
    }
}
