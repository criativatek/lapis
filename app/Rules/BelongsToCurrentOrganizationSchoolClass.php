<?php

namespace App\Rules;

use App\Models\SchoolClass;

/**
 * O id (ou ulid) de uma turma da ESCOLA, dentro da organização resolvida.
 *
 * É a regra a usar em qualquer operação exclusivamente escolar: reutiliza
 * BelongsToCurrentOrganization com o filtro `inSchool()`, por isso uma unidade curricular do
 * ensino superior falha a validação como se não existisse. A área do superior usa as suas
 * próprias regras. SchoolOnlyGuardArchitectureTest impede a volta ao uso genérico.
 *
 * @extends BelongsToCurrentOrganization<SchoolClass>
 */
class BelongsToCurrentOrganizationSchoolClass extends BelongsToCurrentOrganization
{
    public function __construct(string $column = 'id')
    {
        parent::__construct(SchoolClass::class, $column, fn ($query) => $query->inSchool());
    }
}
