<?php

namespace App\Services\HigherEducation\StudentList;

use RuntimeException;

/**
 * A classificação feita pelo servidor na confirmação já não é a que o docente
 * viu na pré-visualização (outra janela inscreveu alguém, por exemplo). Nada
 * foi gravado; a pré-visualização atual vai junto para ser mostrada outra vez.
 */
final class StudentListImportStale extends RuntimeException
{
    /** @param  array<string, mixed>  $preview */
    public function __construct(public readonly array $preview)
    {
        parent::__construct(__('A situação da unidade curricular mudou desde que viu a pré-visualização. Reveja a lista atualizada e confirme outra vez; nada foi inscrito.'));
    }
}
