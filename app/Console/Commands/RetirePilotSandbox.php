<?php

namespace App\Console\Commands;

use App\Actions\PilotSandbox\ProvisionPilotSandbox;
use App\Console\Commands\Concerns\RunsPilotSandbox;
use Illuminate\Console\Command;
use Throwable;

/** Retira a organização de ensaio do seletor, sem apagar dados. SEM `--apply` SÓ DESCREVE. */
class RetirePilotSandbox extends Command
{
    use RunsPilotSandbox;

    protected $signature = 'lapis:pilot-sandbox:retire
                            {--operator= : O id do administrador da plataforma (obrigatório com --apply)}
                            {--user= : O id da pessoa, se LAPIS_AI_PILOT_USER_IDS tiver mais do que uma}
                            {--apply : Retira. Sem esta opção, só diz o que faria.}';

    protected $description = 'Retira a organização de ensaio do seletor da pessoa, sem apagar dados';

    public function handle(ProvisionPilotSandbox $provision): int
    {
        $apply = (bool) $this->option('apply');
        $operator = $apply ? $this->operator((int) $this->option('operator')) : null;

        if ($apply && $operator === null) {
            return $this->invalidOperator();
        }

        try {
            $person = $provision->person($this->userOption());
            $organization = $provision->existing($person);

            if ($organization === null) {
                $this->line('RESULTADO=ERRO motivo=sem_organizacao_de_ensaio');

                return self::FAILURE;
            }

            $this->line('organizacao_id='.$organization->getKey());

            if (! $apply) {
                $this->line('RESULTADO=DESCRITO (nada alterado)');

                return self::SUCCESS;
            }

            $changed = $provision->retire($operator, $person);
        } catch (Throwable $exception) {
            return $this->refused($exception);
        }

        $this->line('RESULTADO=OK '.($changed ? 'retirada' : 'ja_estava_retirada'));

        return self::SUCCESS;
    }
}
