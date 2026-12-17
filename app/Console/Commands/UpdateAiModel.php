<?php

namespace App\Console\Commands;

use App\Services\Diagnostics\Ai\AiModelUpdater;
use Illuminate\Console\Command;

/**
 * The daily run of the automatic model selection. All the rules — including «do
 * nothing» in manual mode or with the engine off — live in `AiModelUpdater`.
 */
class UpdateAiModel extends Command
{
    protected $signature = 'ai:update-model';

    protected $description = 'Verifica o modelo de IA e atualiza-o, se o modo automático estiver ligado';

    public function handle(AiModelUpdater $updater): int
    {
        $outcome = $updater->check();

        $this->info('ai:update-model: '.$outcome);

        return $outcome === AiModelUpdater::FAILED ? self::FAILURE : self::SUCCESS;
    }
}
