<?php

namespace App\Console\Commands;

use App\Actions\PilotSandbox\ProvisionPilotSandbox;
use App\Console\Commands\Concerns\RunsPilotSandbox;
use Illuminate\Console\Command;
use Throwable;

/**
 * Cria ou completa a organização de ensaio de uma pessoa do piloto
 * (docs/organizacao-de-ensaio.md). SEM `--apply` SÓ DESCREVE.
 */
class CreatePilotSandbox extends Command
{
    use RunsPilotSandbox;

    protected $signature = 'lapis:pilot-sandbox:create
                            {--operator= : O id do administrador da plataforma em nome de quem fica o rasto (obrigatório com --apply)}
                            {--user= : O id da pessoa, se LAPIS_AI_PILOT_USER_IDS tiver mais do que uma}
                            {--apply : Cria o que falta. Sem esta opção, só diz o que faria.}';

    protected $description = 'Cria ou completa a organização de ensaio (dados fictícios) de uma pessoa do piloto';

    public function handle(ProvisionPilotSandbox $provision): int
    {
        $apply = (bool) $this->option('apply');
        $operator = $apply ? $this->operator((int) $this->option('operator')) : null;

        if ($apply && $operator === null) {
            return $this->invalidOperator();
        }

        try {
            $person = $provision->person($this->userOption());
            $result = $apply ? $provision->apply($operator, $person) : $provision->describe($person);
        } catch (Throwable $exception) {
            return $this->refused($exception);
        }

        $this->line('modo='.($apply ? 'aplicar' : 'descrever'));
        $refusal = $result['refusal'] ?? null;

        if ($refusal !== null) {
            $this->line('impedimento='.$refusal);
        }

        foreach ($result['steps'] as $step => $state) {
            $this->line('passo_'.$step.'='.$state);
        }

        foreach ($result['ids'] as $key => $value) {
            $this->line($key.'='.($value ?? '-'));
        }

        if ($refusal !== null) {
            $this->line('RESULTADO=IMPEDIDO');

            return self::FAILURE;
        }

        $this->line($apply ? 'RESULTADO=OK' : 'RESULTADO=DESCRITO (nada alterado)');

        return self::SUCCESS;
    }
}
