<?php

namespace Tests\Support;

use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiUseCase;
use Illuminate\Contracts\Foundation\Application;

/**
 * Os testes das funcionalidades de IA correm como se o operador as tivesse ligado
 * todas. A predefinição real (tudo desligado) é testada em `AiFeatureActivationTest`,
 * que repõe a classe verdadeira. As exclusões no código não são levantadas aqui.
 */
class AllAiFeaturesOn extends AiFeatureSwitches
{
    public static function register(Application $app): void
    {
        $app->bind(AiFeatureSwitches::class, self::class);
    }

    public function isOn(AiUseCase $useCase): bool
    {
        return $useCase->isSwitchable();
    }
}
