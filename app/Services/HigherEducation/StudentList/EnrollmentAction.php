<?php

namespace App\Services\HigherEducation\StudentList;

/** O que acontece à linha ao confirmar, dadas as decisões do docente. */
enum EnrollmentAction: string
{
    /** Criar ficha nova e inscrever. */
    case CreateStudent = 'create_student';
    /** Inscrever a ficha existente indicada em `match`. */
    case AssociateExisting = 'associate_existing';
    /** Nada a fazer (inválida, repetida, já inscrita, conflito ou «é o mesmo»). */
    case None = 'none';
    /** Exige decisão explícita do docente; não conta enquanto não houver. */
    case PendingDecision = 'pending_decision';
}
