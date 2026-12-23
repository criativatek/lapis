<?php

namespace App\Rules;

use App\Models\Enrollment;

/**
 * O id de uma inscrição numa turma da ESCOLA, dentro da organização resolvida.
 *
 * A inscrição numa unidade curricular do ensino superior falha a validação como se não existisse.
 * Ver BelongsToCurrentOrganizationSchoolClass.
 *
 * @extends BelongsToCurrentOrganization<Enrollment>
 */
class BelongsToCurrentOrganizationSchoolEnrollment extends BelongsToCurrentOrganization
{
    public function __construct(string $column = 'id')
    {
        parent::__construct(Enrollment::class, $column, fn ($query) => $query->inSchool());
    }
}
