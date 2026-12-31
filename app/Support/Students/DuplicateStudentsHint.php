<?php

namespace App\Support\Students;

use App\Models\Student;
use App\Models\User;
use App\Services\Students\FindPossibleDuplicateStudents;
use App\Support\SupportSessions\ReservedAreas;
use App\Support\Tenancy\CurrentOrganization;
use Inertia\DeferProp;
use Inertia\Inertia;

/**
 * A LIGAÇÃO DISCRETA para «Possíveis alunos duplicados», nas páginas «Alunos» e «Alunos
 * acompanhados». Só existe para quem pode unir (StudentPolicy::merge); para os outros, as
 * páginas não recebem nada.
 *
 * A contagem não pesa na abertura da página: vai numa prop DIFERIDA, e quem a calcula já limita
 * o trabalho (FindPossibleDuplicateStudents).
 */
final class DuplicateStudentsHint
{
    private function __construct() {}

    public static function canMerge(User $user): bool
    {
        // Numa sessão de suporte não se oferece: a lista e a revisão são recusadas, e a contagem
        // juntaria alunos que só existem pela Educação Especial e Inclusão.
        return ! ReservedAreas::inSupportSession() && $user->can('merge', Student::class);
    }

    /**
     * @return DeferProp|null null quando o utilizador não pode unir
     */
    public static function count(User $user): ?DeferProp
    {
        if (! self::canMerge($user)) {
            return null;
        }

        return Inertia::defer(function (): array {
            $found = app(FindPossibleDuplicateStudents::class)->find((int) app(CurrentOrganization::class)->id());

            return ['count' => count($found['pairs']), 'truncated' => $found['truncated']];
        });
    }
}
