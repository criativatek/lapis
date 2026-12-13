<?php

namespace App\Support\Classes;

use App\Models\ClassGroup;
use App\Models\CorrectionImport;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\Lesson;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\User;
use App\Policies\SchoolClassPolicy;
use App\Services\Classes\ClassOthersWork;
use App\Services\Classes\ClassSubstitutions;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\Request;

/**
 * O que quem está a ver uma turma pode fazer nela, dito ao cliente numa só
 * forma (`classAccess`, partilhado por HandleInertiaRequests) para a interface
 * esconder o que o servidor recusaria. É APRESENTAÇÃO: cada porta continua a
 * perguntar à sua política (`SchoolClassPolicy` é o único sítio onde se diz
 * «quem escreve numa turma»), e aqui só se repete a pergunta, nunca a regra.
 */
final class ClassAccess
{
    /** Parâmetros de rota que levam a uma turma, directa ou através do modelo. */
    private const ROUTE_MODELS = [
        'instrument' => Instrument::class,
        'lesson' => Lesson::class,
        'intervention' => Intervention::class,
        'record' => EvidenceRecord::class,
        'import' => CorrectionImport::class,
        'classGroup' => ClassGroup::class,
        'recurringLessonSlot' => RecurringLessonSlot::class,
    ];

    /**
     * A turma em vista na rota, se houver uma e o utilizador a puder consultar.
     */
    public static function classOf(Request $request): ?SchoolClass
    {
        $bound = $request->route('class');

        if ($bound instanceof SchoolClass) {
            return $bound;
        }

        foreach (self::ROUTE_MODELS as $parameter => $model) {
            $value = $request->route($parameter);

            if ($value instanceof $model && $value->schoolClass instanceof SchoolClass) {
                return $value->schoolClass;
            }
        }

        return null;
    }

    /**
     * @return array{ulid: string, observer: bool, archived: bool, canUpdate: bool, canManageRoster: bool, canAssess: bool, canWriteRecords: bool, canRestore: bool, substitution?: array<string, mixed>, returnNotice?: array<string, mixed>}|null
     */
    public static function for(User $user, SchoolClass $class): ?array
    {
        $abilities = app(SchoolClassPolicy::class)->abilitiesFor($user, $class);

        if ($abilities === null) {
            return null;
        }

        // Só quando a turma tem uma substituição em vigor: as outras não ganham uma chave nova.
        $substitution = app(ClassSubstitutions::class)->noticeFor($user, $class);

        $access = ['ulid' => $class->ulid, ...$abilities];

        if ($substitution !== null) {
            $access['substitution'] = $substitution;
        }

        // E15-5: o titular que volta depois de uma substituição terminar lê uma linha sobre
        // o que foi feito na sua ausência. Também só quando se aplica.
        $organization = app(CurrentOrganization::class);

        if ($substitution === null && $organization->isResolved()) {
            $returning = app(ClassOthersWork::class)->returnNoticeFor($user, $class, $organization->get());

            if ($returning !== null) {
                $access['returnNotice'] = $returning;
            }
        }

        return $access;
    }
}
