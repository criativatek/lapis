<?php

namespace Tests\Support;

use App\Models\SchoolClass;
use App\Services\Ai\Gateway\AiExclusions;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiUseCase;
use App\Support\Navigation\HigherEducationContext;

/**
 * A reescrita de ocorrências e a síntese de acompanhamento estão fechadas no
 * código. Os testes do que elas fazem ao texto (pseudónimos, medidas reservadas,
 * recusas, guarda) continuam a correr, para quando voltarem a ser decididas — só
 * eles usam isto. O fecho é testado em `AiFeatureActivationTest`.
 */
trait LiftsAiUseCaseLock
{
    protected function liftAiUseCaseLock(): void
    {
        $this->app->bind(AiExclusions::class, fn ($app): AiExclusions => new class($app->make(HigherEducationContext::class)) extends AiExclusions
        {
            public function reasonFor(AiUseCase $useCase, ?SchoolClass $class = null): ?string
            {
                // Só o fecho do caso de uso é levantado: turma de apoio, Superior e falta de turma ficam.
                if (in_array($useCase, [AiUseCase::EvidenceDescriptionRewrite, AiUseCase::FollowupSynthesis], strict: true)) {
                    if ($class?->is_support_class || $class === null) {
                        return parent::reasonFor($useCase, $class);
                    }

                    return null;
                }

                return parent::reasonFor($useCase, $class);
            }
        });

        $this->app->bind(AiFeatureSwitches::class, fn (): AiFeatureSwitches => new class extends AllAiFeaturesOn
        {
            public function isOn(AiUseCase $useCase): bool
            {
                return in_array($useCase, [AiUseCase::EvidenceDescriptionRewrite, AiUseCase::FollowupSynthesis], strict: true) || parent::isOn($useCase);
            }
        });
    }
}
