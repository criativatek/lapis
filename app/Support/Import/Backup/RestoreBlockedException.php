<?php

namespace App\Support\Import\Backup;

use RuntimeException;

/**
 * Um restauro RECUSADO sem que nada fique gravado: porque o plano traz motivos
 * bloqueantes (números de lição que colidem com aulas que o destino já tem, os
 * limites do plano que já se sabem ultrapassados), recusado antes de escrever;
 * ou porque a confirmação mediu que o restauro passaria os limites, recusado
 * depois de escrever e com tudo desfeito pela transação. Tipo próprio, como `SelfAssessmentReadOnlyException`: não é
 * uma falha do restauro, por isso a importação NÃO é marcada como falhada nem o
 * ficheiro carregado se perde — continua confirmável depois de o professor
 * resolver o que a pré-visualização aponta.
 */
final class RestoreBlockedException extends RuntimeException
{
    /**
     * @param  list<string>  $reasons  as mensagens do plano, só datas, números e rótulos de turma
     */
    public function __construct(public readonly array $reasons, ?string $message = null)
    {
        parent::__construct($message ?? self::summarise($reasons));
    }

    /**
     * A recusa de quando a pré-visualização já não descreve o destino: algo foi
     * eliminado ou alterado depois da análise, ou a seleção de recuperação já não
     * é válida. Nada foi gravado; a importação continua confirmável.
     */
    public static function staleAnalysis(): self
    {
        $message = (string) __('Os dados desta conta mudaram desde a análise do backup. Reveja a pré-visualização e confirme de novo.');

        return new self([$message], $message);
    }

    /**
     * @param  list<string>  $reasons
     */
    private static function summarise(array $reasons): string
    {
        // Up to three reasons are said in full: a refusal measured at confirmation time (the
        // plan's limits) is not in the preview, so «see the preview» would point at nothing.
        $shown = array_slice($reasons, 0, 3);
        $rest = count($reasons) - count($shown);

        return trim((string) __('O restauro não foi feito e nada foi gravado.').' '.implode(' ', $shown)
            .($rest > 0 ? ' '.(string) __('E mais :count ponto(s) a corrigir; a pré-visualização mostra-os todos.', ['count' => (string) $rest]) : ''));
    }
}
