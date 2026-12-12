<?php

namespace App\Console\Commands;

use App\Services\Classes\ClassSubstitutions;
use Illuminate\Console\Command;

/**
 * Termina as substituições de docentes e as passagens de testemunho cujo fim efetivo já
 * passou, em todas as organizações: apaga a ligação à turma, e com ela o acesso.
 *
 * O último dia de acesso é o fim efetivo, inclusivo, no dia civil da organização da turma.
 * Pode correr as vezes que for: só age sobre o que está fora de prazo.
 */
class EndDueClassSubstitutions extends Command
{
    protected $signature = 'classes:end-due-substitutions';

    protected $description = 'Termina as substituições de docentes cujo fim efetivo já passou';

    public function handle(ClassSubstitutions $substitutions): int
    {
        $ended = $substitutions->expireDue();

        $this->info("{$ended} substituição(ões) terminada(s) por ter chegado o fim efetivo.");

        return self::SUCCESS;
    }
}
