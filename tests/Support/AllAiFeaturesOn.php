<?php

namespace Tests\Support;

use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiUseCase;

/**
 * Os testes das funcionalidades de IA correm como se o operador as tivesse ligado
 * todas. A predefinição real (tudo desligado) é testada em `AiFeatureActivationTest`,
 * que repõe a classe verdadeira. As exclusões no código não são levantadas aqui.
 */
class AllAiFeaturesOn extends AiFeatureSwitches
{
    public function isOn(AiUseCase $useCase): bool
    {
        return $useCase->isSwitchable();
    }
}
