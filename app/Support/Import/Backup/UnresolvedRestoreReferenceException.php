<?php

namespace App\Support\Import\Backup;

use RuntimeException;

/**
 * Uma referência que o plano garantiu restaurável (inscrição, turma,
 * avaliação intercalar…) não resolve para nenhum registo do destino no momento
 * de escrever. Em vez de gravar o registo sem a ligação — uma estratégia sem
 * aluno, um relatório de aluno sem inscrição — o restauro falha de forma
 * visível e a transação reverte. A mensagem é técnica e nunca leva conteúdo do
 * ficheiro importado.
 */
final class UnresolvedRestoreReferenceException extends RuntimeException
{
    public static function for(string $what): self
    {
        return new self("Referência de restauro por resolver: {$what}.");
    }
}
