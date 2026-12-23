<?php

namespace App\Services\HigherEducation\StudentList;

enum RowCategory: string
{
    case New = 'new';
    case HomonymNew = 'homonym_new';
    case AssociationPending = 'association_pending';
    case Conflict = 'conflict';
    case PossibleDuplicate = 'possible_duplicate';
    case AlreadyEnrolled = 'already_enrolled';
    case Repetition = 'repetition';
    case Invalid = 'invalid';
}
