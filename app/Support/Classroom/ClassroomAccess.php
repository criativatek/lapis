<?php

namespace App\Support\Classroom;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Quem tem a Sala de Aula. Há duas portas, ambas só no `.env` do servidor:
 *
 *  - `CLASSROOM_ENABLED`: para todos;
 *  - `LAPIS_CLASSROOM_PILOT_USER_IDS`: ensaio individual, uma lista de ids de utilizador.
 *    Não se estende aos colegas da mesma organização, não muda permissões (dentro da Sala
 *    valem as mesmas políticas) e não abre numa sessão de suporte técnico. Desliga-se
 *    tirando o id da lista.
 *
 * O menu, o botão da aula e as rotas fazem todos esta mesma pergunta.
 */
class ClassroomAccess
{
    public static function allows(?Authenticatable $user): bool
    {
        if ((bool) config('lapis.classroom.enabled')) {
            return true;
        }

        if (! $user instanceof User) {
            return false;
        }

        $request = request();

        if ($request->hasSession() && $request->session()->has('impersonator_id')) {
            return false;
        }

        return in_array((int) $user->getKey(), (array) config('lapis.classroom.pilot_user_ids', []), true);
    }

    /**
     * «12, 34» → [12, 34]. Só inteiros positivos; tudo o resto (vazio, texto, zero,
     * negativos, «1.5», «true») é ignorado, para um engano no `.env` nunca abrir a mais.
     *
     * @return list<int>
     */
    public static function parseUserIds(mixed $value): array
    {
        if (! is_string($value) && ! is_int($value)) {
            return [];
        }

        $ids = [];

        foreach (explode(',', (string) $value) as $part) {
            $id = filter_var(trim($part), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($id !== false) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }
}
