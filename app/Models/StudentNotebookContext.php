<?php

namespace App\Models;

/**
 * O contexto em que o autor de um registo da caderneta pedagógica trabalha com o aluno
 * (docs/domain-model.md §10.22): uma turma que leciona, o seu acompanhamento do aluno, ou
 * «geral». Só se escolhe entre os contextos autorizados de quem escreve, no momento em que
 * escreve (StudentNotebookReader::contextsFor); o contexto não abre nem fecha a leitura —
 * isso é o âmbito.
 */
enum StudentNotebookContext: string
{
    case SchoolClass = 'class';
    case Accompaniment = 'accompaniment';
    case General = 'general';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $context): string => $context->value, self::cases());
    }
}
