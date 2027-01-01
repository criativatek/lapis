<?php

namespace App\Actions\Accounts;

use App\Support\Accounts\ClosureFileFailure;
use RuntimeException;

/**
 * Um encerramento que não avança nesta passagem porque algum ficheiro da organização pessoal
 * (a fotografia de um aluno ou o ficheiro de uma pauta exportada) não pôde ser removido.
 *
 * Lançada ANTES da transação: nada na base de dados mudou, a conta continua por anonimizar e,
 * por isso, continua devida — `retention:execute` volta a ela na passagem seguinte, e o
 * encerramento fica PENDENTE (`AccountClosureIncident`) até lá. Os ficheiros que já saíram
 * ficam fora (apagar de novo um ficheiro ausente não é falha). Só contagens e referências
 * técnicas (`ClosureFileFailure`): quem lê isto está a tratar uma falha, não a procurar uma pessoa.
 */
class ClosureFilesRemain extends RuntimeException
{
    /**
     * @param  list<ClosureFileFailure>  $failures
     */
    public function __construct(
        public readonly int $studentPhotos,
        public readonly int $evaluationSheetFiles,
        public readonly array $failures = [],
    ) {
        parent::__construct(
            "Ficheiros por remover (fotografias: {$studentPhotos}; pautas exportadas: {$evaluationSheetFiles}). A conta fica para a passagem seguinte.",
        );
    }
}
