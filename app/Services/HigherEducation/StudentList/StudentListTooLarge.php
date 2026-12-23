<?php

namespace App\Services\HigherEducation\StudentList;

use RuntimeException;

/** A lista colada excede o limite; nada foi processado. */
final class StudentListTooLarge extends RuntimeException
{
    public static function forRows(int $limit): self
    {
        return new self(__('A lista tem mais de :limit linhas de dados. Divida-a em listas mais pequenas; nada foi processado.', ['limit' => $limit]));
    }

    public static function forSize(): self
    {
        return new self(__('O texto colado é demasiado grande. Divida a lista em partes mais pequenas; nada foi processado.'));
    }
}
