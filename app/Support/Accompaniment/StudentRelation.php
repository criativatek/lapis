<?php

namespace App\Support\Accompaniment;

use App\Models\Accompaniment;

/**
 * A resposta a «como se relaciona este utilizador com este aluno?». Duas
 * origens de acesso e nenhuma outra: leciona uma turma do aluno, ou tem um
 * acompanhamento vigente. Pertencer à organização, ou ser o seu responsável,
 * nunca é uma relação com o aluno.
 */
final readonly class StudentRelation
{
    public function __construct(
        public bool $teaches,
        public ?Accompaniment $accompaniment,
    ) {}

    public function accompanies(): bool
    {
        return $this->accompaniment !== null;
    }

    public function none(): bool
    {
        return ! $this->teaches && $this->accompaniment === null;
    }
}
