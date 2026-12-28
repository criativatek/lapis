<?php

namespace App\Console\Commands;

use App\Support\Commercial\FounderStanding;
use Illuminate\Console\Command;

/**
 * Para o guião de publicação: o instante que separa os dois regimes dos Membros
 * Fundadores (ADR-0023) está definido, é legível e já passou?
 *
 * Só lê a configuração em vigor. Correr antes e depois do `config:cache`.
 */
class CheckFounderCutoff extends Command
{
    protected $signature = 'lapis:billing-check-founder-cutoff';

    protected $description = 'Check BILLING_FOUNDER_LEGACY_UNTIL and print the instant it means';

    public function handle(): int
    {
        $configured = config('billing.founder.legacy_until');

        if ($configured === null || $configured === '') {
            $this->error('BILLING_FOUNDER_LEGACY_UNTIL ausente.');

            return self::FAILURE;
        }

        $instant = FounderStanding::parseCutoff($configured);

        if ($instant === null) {
            $this->error('BILLING_FOUNDER_LEGACY_UNTIL inválido: '.json_encode($configured).'. Formato: AAAA-MM-DD HH:MM:SS (hora de Lisboa).');

            return self::FAILURE;
        }

        $this->line('Instante interpretado: '.$instant->format(FounderStanding::CUTOFF_FORMAT).' (Europe/Lisbon) = '.$instant->utc()->format(FounderStanding::CUTOFF_FORMAT).' UTC');

        if (app()->isProduction() && $instant->isFuture()) {
            $this->error('O instante está no futuro: até lá, quem subscrever fica no regime antigo.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
