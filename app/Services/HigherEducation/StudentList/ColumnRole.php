<?php

namespace App\Services\HigherEducation\StudentList;

/**
 * Papel de uma coluna da lista colada. O e-mail nunca é um papel: as colunas
 * de e-mail são sempre ignoradas.
 */
enum ColumnRole: string
{
    case Name = 'name';
    case Number = 'number';
    case Ignore = 'ignore';
}
