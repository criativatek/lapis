<?php

namespace Tests\Support;

use App\Models\SchoolClass;
use App\Services\Ai\Gateway\AiExclusions;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiUseCase;
use App\Support\Navigation\HigherEducationContext;

/**
 * A reescrita de ocorrências está fechada no código. Os testes do que ela faz ao
 * texto (pseudónimos, recusas, guarda) continuam a correr, para quando voltar a
 * ser decidida — só eles usam isto. O fecho é testado em `AiFeatureActivationTest`.
 */
trait LiftsAiUseCaseLock
{
    protected function liftAiUseCaseLock(): void
    {
        $this->app->bind(AiExclusions::class, fn ($app): AiExclusions => new class($app->make(HigherEducationContext::class)) extends AiExclusions
        {
            public function reasonFor(AiUseCase $useCase, ?SchoolClass $class = null): ?string
            {
                return $useCase === AiUseCase::EvidenceDescriptionRewrite ? null : parent::reasonFor($useCase, $class);
            }
        });

        $this->app->bind(AiFeatureSwitches::class, fn (): AiFeatureSwitches => new class extends AllAiFeaturesOn
        {
            public function isOn(AiUseCase $useCase): bool
            {
                return $useCase === AiUseCase::EvidenceDescriptionRewrite || parent::isOn($useCase);
            }
        });
    }
}
