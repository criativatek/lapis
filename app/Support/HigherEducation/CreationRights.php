<?php

namespace App\Support\HigherEducation;

use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Support\Facades\Gate;

/**
 * Se esta pessoa pode criar anos letivos e unidades curriculares no Ensino Superior da organização em
 * vista: o acesso permite criar (não está só para consulta nem em conclusão) e as políticas deixam.
 * A mesma regra para o «Criar» da área e para o cartão do Painel, que nunca leva a um beco.
 */
final class CreationRights
{
    public static function for(User $user): bool
    {
        return app(Entitlements::class)->accessState('higher_education')->permitsCreate()
            && Gate::forUser($user)->allows('create', AcademicYear::class)
            && Gate::forUser($user)->allows('create', SchoolClass::class);
    }
}
